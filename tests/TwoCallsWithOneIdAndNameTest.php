<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\ResolvedApprovals;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// Two stored calls of one tool can have one id, and then only their arguments
// tell which of them a stored result belongs to. In each chat a person was
// asked about the first call, and the second needed no approval and ran.
// Fixtures/one-name-calls/v0.26.11.json holds the rows as that version stored
// them; `payload` is the text of the column.

/** @param array<string, mixed> $arguments @return string one text, whatever the order of the names */
function oneNameArguments(array $arguments): string
{
    ksort($arguments);

    return json_encode($arguments, JSON_THROW_ON_ERROR);
}

it('leaves the result of a call with that call when another one has its id and name', function (string $chat, string $asked, string $ran, bool $reversed = false): void {
    ['provider' => $provider, 'rows' => $rows] = json_decode((string) file_get_contents(__DIR__.'/Fixtures/one-name-calls/v0.26.11.json'), true, flags: JSON_THROW_ON_ERROR)['chats'][$chat];
    Http::preventStrayRequests();
    config()->set("prism.providers.{$provider}.api_key", 'k');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', 'm');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $paid = 0;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who', false)->withStringParameter('note', 'Note', false)->withNumberParameter('amount', 'How much', false)
        ->requiresApproval()
        ->using(function (string $to = '', string $note = '', int|float $amount = 0) use (&$paid): string {
            $paid++;

            return 'PAID';
        }));
    Http::fake(fn (Request $request) => Http::response($provider === 'gemini'
        ? ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'modelVersion' => 'm', 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]
        : ['id' => 'chat_2', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]));
    $session = static fn (): Session => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $thread = $session()->thread()->getKey();
    foreach ($rows as $at => ['type' => $type, 'payload' => $payload]) {
        if ($reversed && $type === 'tool_result') {
            // A database that sorts the names of a stored object.
            $payload = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            $payload->tool_results[0]->args = (object) array_reverse((array) $payload->tool_results[0]->args);
            $payload = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'position' => $at + 1, 'type' => $type, 'payload' => $payload, 'created_at' => now(), 'updated_at' => now()]);
    }

    $session()->send('next');

    $results = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] as $result) {
            $results[] = [oneNameArguments($result['args']), $result['result']];
        }
    }

    expect($paid)->toBe(0)
        ->and(count(array_filter($results, static fn (array $result): bool => $result[0] === $ran)))->toBe($asked === $ran ? 2 : 1, (string) json_encode($results))
        ->and($results)->toBe([[$ran, 'PAID'], [$asked, 'Tool call was not run because another call in this step has the same id']]);
})->with([
    'two numbers written differently' => ['numbers-written-differently', '{"to":"1"}', '{"to":"01"}'],
    'two different numbers' => ['different-numbers', '{"to":"1"}', '{"to":"2"}'],
    'equal arguments' => ['equal-arguments', '{"to":"1"}', '{"to":"1"}'],
    'the names stored in another order' => ['two-names', '{"note":"x","to":"1"}', '{"note":"x","to":"2"}', true],
    'a whole amount stored without its fraction' => ['whole-amount', '{"amount":2.5}', '{"amount":1}'],
]);

// The resolution puts every result of the step into one message. What was
// stored before is left out, and what stays must name the other payment.
it('leaves out the stored result of the call with its arguments when two calls have one id and one text', function (array $stored, array $new): void {
    $result = static fn (array $arguments): ToolResult => new ToolResult('pay', 'pay', $arguments, 'PAID');
    $history = new ToolResultMessage([$result($stored)]);
    foreach ([[$stored, $new], [$new, $stored]] as $order) {
        $merged = new ToolResultMessage(array_map($result, $order));
        $rest = ResolvedApprovals::withoutStored([$merged], [], [$history], [$merged]);

        expect($rest)->toHaveCount(1)
            ->and(array_map(static fn (ToolResult $one): array => [$one->args, $one->result], $rest[0]->toolResults))->toBe([[$new, 'PAID']]);
    }

    // Each of the two stored: nothing is new, in either order.
    $both = new ToolResultMessage([$result($new), $result($stored)]);
    $merged = new ToolResultMessage([$result($stored), $result($new)]);
    expect(ResolvedApprovals::withoutStored([$merged], [], [$both], [$merged]))->toBe([]);
})->with([
    'two numbers' => [['to' => '2'], ['to' => '1']],
    'two numbers written differently' => [['to' => '01'], ['to' => '1']],
    'one of two names differs' => [['note' => 'x', 'to' => '2'], ['note' => 'x', 'to' => '1']],
]);

it('takes a stored result for the same one when only the order of the names or the fraction of a whole number differs', function (): void {
    $history = new ToolResultMessage([new ToolResult('pay', 'pay', ['to' => '1', 'amount' => 1], 'PAID')]);
    $merged = new ToolResultMessage([new ToolResult('pay', 'pay', ['amount' => 1.0, 'to' => '1'], 'PAID')]);

    expect(ResolvedApprovals::withoutStored([$merged], [], [$history], [$merged]))->toBe([]);
});

it('stores two payments under one id once each, with their own arguments, and pays nothing again', function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.groq.api_key', 'k');
    config()->set('prism-harness.agent.provider', 'groq');
    config()->set('prism-harness.agent.model', 'm');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'ask']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['ask']);
    $ran = [];
    foreach (['pay', 'ask'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('Pay.')->withStringParameter('to', 'Who')
            ->using(function (string $to) use (&$ran, $name): string {
                $ran[] = $name.':'.$to;

                return 'PAID';
            }));
    }
    Http::fake(fn () => Http::response(['id' => 'chat_2', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'done']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]));
    $session = static fn (): Session => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $call = static fn (string $id, string $name, string $to): array => ['id' => $id, 'name' => $name, 'arguments' => ['to' => $to], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null];
    $paid = static fn (string $to): array => ['tool_call_id' => 'call_1', 'tool_name' => 'pay', 'args' => ['to' => $to], 'result' => 'PAID', 'tool_call_result_id' => null, 'artifacts' => []];
    foreach ([
        ['user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => '', 'tool_calls' => [$call('call_1', 'pay', '1'), $call('call_1', 'pay', '2'), $call('call_2', 'ask', '3')], 'additional_content' => (object) [],
            'tool_approval_requests' => [['approval_id' => 'apr_ask', 'tool_call_id' => 'call_2', 'arguments_format' => 1]], 'harness_tool_names' => ['pay', 'ask']]],
        ['tool_result', ['tool_results' => [$paid('2'), $paid('1')], 'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2]]],
        ['tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_ask', 'approved' => true, 'reason' => null]]]],
    ] as $at => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session()->thread()->getKey(), 'position' => $at + 1, 'type' => $type, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    $session()->send('');
    $session()->send('next');

    $results = ['pay' => [], 'ask' => []];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] as $result) {
            $results[$result['tool_name']][] = [$result['args'], $result['result']];
        }
    }
    // The step is left out, so its third call is not carried out either. It was
    // approved with no record of its start, so it may have run before.
    expect($ran)->toBe([])
        ->and($results)->toBe([
            'pay' => [[['to' => '2'], 'PAID'], [['to' => '1'], 'PAID']],
            'ask' => [[['to' => '3'], 'Tool call has no stored result, it may have run']],
        ]);
});
