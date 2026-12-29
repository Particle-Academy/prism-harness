<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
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
