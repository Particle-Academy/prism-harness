<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Context\KeepRecentTurns;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A call the application carries out has no stored result until the
// application records one. A turn sent before that says so and stores
// nothing for the call, and the application's result, whenever it comes, is
// the one every later request carries. Every assertion reads the request
// bytes, the stored rows or the tools that ran. The texts are literals.

const OPEN_CALL_TEXT = 'Tool call has no stored result, it may have run';
const OPEN_CALL_EARLIER_TEXT = 'Tool call was interrupted, it may have run';

dataset('request formats', [
    'OpenAI chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'OpenAI Responses' => ['openai', 'gpt-4o', 'responses'],
    'Anthropic' => ['anthropic', 'claude-sonnet-5-5', 'responses'],
]);

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = 0;
    $this->requests = [];
    // The id of the call the next reply holds, or false for a text reply.
    $this->calls = false;
    $requests = &$this->requests;
    $calls = &$this->calls;
    Http::fake(function (Request $request) use (&$requests, &$calls) {
        $requests[] = json_decode((string) $request->body(), true);
        $path = config('prism-harness.agent.provider') === 'anthropic' ? 'anthropic' : '/'.str_replace('_', '/', (string) config('prism.providers.openai.api_format'));
        str_contains($request->url(), $path) || throw new LogicException('The request went to '.$request->url());
        [$call, $calls] = [$calls, false];
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => $call ? [['type' => 'tool_use', 'id' => $call, 'name' => 'lookup', 'input' => ['q' => 'a']]] : [['type' => 'text', 'text' => 'done']],
                'stop_reason' => $call ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_ends_with($request->url(), '/responses')) {
            return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [$call ? ['id' => str_replace('call', 'fc', $call), 'type' => 'function_call', 'status' => 'completed', 'call_id' => $call, 'name' => 'lookup', 'arguments' => '{"q":"a"}']
                    : ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
        }

        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'choices' => [['index' => 0,
            'message' => $call ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => $call, 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"q":"a"}']]]]
                : ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => $call ? 'tool_calls' : 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
});

function openCallUse(string $provider, string $model, string $format, bool $clientExecuted = false): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism.providers.openai.api_format', $format);
    $test = test();
    $tool = (new Tool)->as('lookup')->for('Look up.')->withStringParameter('q', 'Q');
    app(ToolRegistry::class)->register($clientExecuted ? $tool->clientExecuted() : $tool->using(function (string $q) use ($test): string {
        $test->ran++;

        return 'RAN';
    }));
}

function openCallSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The call's item id: OpenAI's Responses API gives it one beside its call id. */
function openCallId(): string
{
    return config('prism-harness.agent.provider') === 'openai' && config('prism.providers.openai.api_format') === 'responses' ? 'fc_1' : 'call_1';
}

function openCallHostStep(): void
{
    openCallSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall(openCallId(), 'lookup', ['q' => 'a'], 'call_1')])]);
}

/** Record the application's result; the refusal's code, or null when it was stored. */
function openCallRecordResult(string $content): ?string
{
    try {
        openCallSession()->thread()->record([new ToolResultMessage([new ToolResult(openCallId(), 'lookup', ['q' => 'a'], $content, 'call_1')])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** @return list<list<string>> every user text, assistant text, call and result of a request, in order */
function openCallWire(array $body): array
{
    $wire = [];
    $text = fn (mixed $content): string => is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
    foreach ($body['input'] ?? $body['messages'] ?? [] as $item) {
        $type = $item['type'] ?? null;
        if ($type === 'function_call') {
            $wire[] = ['call', $item['call_id']];
        } elseif ($type === 'function_call_output') {
            $wire[] = ['result', $item['call_id'], $text($item['output'])];
        } elseif (($item['role'] ?? null) === 'tool') {
            $wire[] = ['result', $item['tool_call_id'], $text($item['content'])];
        } elseif (in_array($item['role'] ?? null, ['user', 'assistant'], true)) {
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [['type' => 'text', 'text' => (string) ($item['content'] ?? '')]] as $block) {
                if ($block['type'] === 'tool_use') {
                    $wire[] = ['call', $block['id']];
                } elseif ($block['type'] === 'tool_result') {
                    $wire[] = ['result', $block['tool_use_id'], $text($block['content'])];
                } elseif (($block['text'] ?? '') !== '') {
                    $wire[] = [$item['role'], $block['text']];
                }
            }
            foreach ($item['tool_calls'] ?? [] as $call) {
                $wire[] = ['call', $call['id']];
            }
        }
    }

    return $wire;
}

/** @return list<array<string, mixed>> */
function openCallRows(?string $type = null): array
{
    return DB::table('harness_thread_messages')->when($type !== null, fn ($query) => $query->where('type', $type))
        ->orderBy('position')->get(['position', 'type', 'run_id', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

it('takes the application\'s result after a turn was sent in between, and sends it once directly after its step', function (string $provider, string $model, string $format, bool $clientExecuted): void {
    openCallUse($provider, $model, $format, $clientExecuted);
    if ($clientExecuted) {
        $this->calls = 'call_1';
        openCallSession()->send('go');
    } else {
        openCallHostStep();
    }

    openCallSession()->send('hi');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', OPEN_CALL_TEXT], ['user', 'hi']])
        ->and(openCallRows('tool_result'))->toBe([])
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', 'FROM-THE-APPLICATION'],
        ['user', 'hi'], ['assistant', 'done'], ['user', 'next']])
        ->and(openCallRecordResult('AGAIN'))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(0);
})->with('request formats')->with(['a step the application recorded' => [false], 'a step the provider sent, for a client-executed tool' => [true]]);

it('says on every turn that a call has no stored result, stores nothing for it and never runs it', function (string $provider, string $model, string $format): void {
    openCallUse($provider, $model, $format);
    openCallHostStep();

    $before = [['user', 'go'], ['call', 'call_1'], ['result', 'call_1', OPEN_CALL_TEXT]];
    foreach (['one', 'two', 'three'] as $prompt) {
        openCallSession()->send($prompt);
        $before[] = ['user', $prompt];
        expect(openCallWire(end($this->requests)))->toBe($before);
        $before[] = ['assistant', 'done'];
    }

    expect(openCallRows('tool_result'))->toBe([])
        ->and($this->ran)->toBe(0);
})->with('request formats');

/**
 * The conversation 0.26.11 stored: the application's step, then a turn sent before its result.
 * In `later-step-` that turn's reply calls a tool; in `approval-` the step's other call is approved instead.
 *
 * @return list<array<string, mixed>>
 */
function openCallEarlierConversation(string $provider, string $format, string $scenario = ''): array
{
    $rows = json_decode((string) file_get_contents(__DIR__.'/Fixtures/open-calls/'.$scenario.($provider === 'openai' ? 'openai-'.$format : $provider).'.json'), true, flags: JSON_THROW_ON_ERROR);
    $thread = openCallSession()->thread();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }

    return $rows;
}

it('takes the application\'s result over the outcome 0.26.11 stored for its call, and leaves that row as it was', function (string $provider, string $model, string $format): void {
    openCallUse($provider, $model, $format);
    $rows = openCallEarlierConversation($provider, $format);
    $earlier = array_values(array_filter($rows, fn (array $row): bool => $row['type'] === 'tool_result'));
    expect(array_column(json_decode((string) $earlier[0]['payload'], true)['tool_results'], 'result'))->toBe([OPEN_CALL_EARLIER_TEXT])
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', 'FROM-THE-APPLICATION'],
        ['user', 'hi'], ['assistant', 'done'], ['user', 'next']])
        ->and(array_slice(openCallRows(), 0, count($rows)))->toBe($rows)
        ->and(openCallRecordResult('AGAIN'))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(0);
})->with('request formats');

it('takes the application\'s result over the outcome 0.26.11 stored, with its own step, when a later step or an approval followed', function (string $provider, string $model, string $format, string $scenario): void {
    openCallUse($provider, $model, $format);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $paid = 0;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->using(function () use (&$paid): string {
        $paid++;

        return 'PAID AGAIN';
    }));
    $rows = openCallEarlierConversation($provider, $format, $scenario);
    expect(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    $after = $scenario === 'later-step-'
        ? [['result', 'call_1', 'FROM-THE-APPLICATION'], ['user', 'hi'], ['call', 'call_2'], ['result', 'call_2', 'RAN']]
        : [['call', 'call_2'], ['result', 'call_2', 'PAID'], ['result', 'call_1', 'FROM-THE-APPLICATION']];
    expect(openCallWire(end($this->requests)))->toEqualCanonicalizing([['user', 'go'], ['call', 'call_1'], ...$after, ['assistant', 'done'], ['user', 'next']])
        ->and(array_slice(openCallRows(), 0, count($rows)))->toBe($rows)
        ->and(openCallRecordResult('AGAIN'))->toBe('duplicate_tool_call_id')
        ->and([$paid, $this->ran])->toBe([0, 0]);
})->with('request formats')->with(['later-step-', 'approval-']);

it('keeps an outcome that is not the one 0.26.11 stored for an open call', function (string $kept): void {
    openCallUse('openai', 'gpt-4o', 'responses');
    openCallEarlierConversation('openai', 'responses');
    $row = openCallRows('tool_result')[0];
    $payload = json_decode((string) $row['payload'], true);
    if ($kept === 'the same text, recorded by the application') {
        // Without the harness's mark, as record() stores the application's rows.
        unset($payload['harness_answers_step'], $payload['harness_new_outcomes']);
    } elseif ($kept === 'the same text, on a row that names no step') {
        unset($payload['harness_answers_step']);
    } elseif ($kept === 'the same text, on a row that is not of new outcomes') {
        unset($payload['harness_new_outcomes']);
    } else {
        $payload['tool_results'][0]['result'] = 'another outcome';
    }
    DB::table('harness_thread_messages')->where('position', $row['position'])->update(['payload' => json_encode($payload)]);
    $stored = openCallRows();

    expect(openCallRecordResult('FROM-THE-APPLICATION'))->toBe('duplicate_tool_call_id')
        ->and(openCallRows())->toBe($stored);
})->with(['the same text, recorded by the application', 'the same text, on a row that names no step',
    'the same text, on a row that is not of new outcomes', 'another text, stored by the harness']);

it('stores no mark of its own on a result the application records, whatever the result holds', function (string $from): void {
    openCallUse('openai', 'gpt-4o', 'responses');
    openCallHostStep();
    $mark = ['harness_answers_step' => ['position' => 2], 'harness_new_outcomes' => true];
    $result = new ToolResultMessage([new ToolResult('fc_1', 'lookup', ['q' => 'a', ...$mark], ['text' => OPEN_CALL_EARLIER_TEXT, ...$mark], 'call_1')]);
    match ($from) {
        'record()' => openCallSession()->thread()->record([$result]),
        'record() with a run id' => openCallSession()->thread()->record([$result], 'a-run'),
        'recordForRun() from outside the run' => openCallSession()->thread()->recordForRun([$result], 'a-run'),
    };
    $payload = json_decode((string) openCallRows('tool_result')[0]['payload'], true);

    expect(array_keys($payload))->toBe(['tool_results', 'tool_approval_responses'])
        ->and(openCallRecordResult('AGAIN'))->toBe('duplicate_tool_call_id');
})->with(['record()', 'record() with a run id', 'recordForRun() from outside the run']);

it('sends the application\'s result with its own step when a later step was stored before it', function (string $provider, string $model, string $format): void {
    openCallUse($provider, $model, $format);
    openCallHostStep();
    $this->calls = 'call_2';
    openCallSession()->send('hi');

    $later = [['user', 'hi'], ['call', 'call_2'], ['result', 'call_2', 'RAN']];
    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', OPEN_CALL_TEXT], ...$later])
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', 'FROM-THE-APPLICATION'], ...$later,
        ['assistant', 'done'], ['user', 'next']])
        ->and($this->ran)->toBe(1);
})->with('request formats');

it('answers every call of a step the application recorded some results of', function (string $provider, string $model, string $format, bool $later): void {
    openCallUse($provider, $model, $format);
    $item = $format === 'responses' && $provider === 'openai';
    $call = fn (int $number): ToolCall => new ToolCall(($item ? 'fc_' : 'call_').$number, 'lookup', ['q' => 'a'], 'call_'.$number);
    $result = fn (int $number): ToolResult => new ToolResult(($item ? 'fc_' : 'call_').$number, 'lookup', ['q' => 'a'], 'RESULT-'.$number, 'call_'.$number);
    openCallSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [$call(1), $call(2)]), new ToolResultMessage([$result(1)]),
        ...($later ? [new AssistantMessage('', [$call(3)]), new ToolResultMessage([$result(3)])] : [])]);

    openCallSession()->send('hi');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['call', 'call_2'], ['result', 'call_1', 'RESULT-1'], ['result', 'call_2', OPEN_CALL_TEXT],
        ...($later ? [['call', 'call_3'], ['result', 'call_3', 'RESULT-3']] : []), ['user', 'hi']])
        ->and(json_encode(openCallRows()))->not->toContain(OPEN_CALL_TEXT);
})->with('request formats')->with(['the last step' => [false], 'an earlier step' => [true]]);

it('resolves an approval beside a call with no stored result, and stores nothing for that call', function (string $provider, string $model, string $format, bool $stream): void {
    openCallUse($provider, $model, $format);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $paid = 0;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->using(function () use (&$paid): string {
        $paid++;

        return 'PAID';
    }));
    openCallSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall(openCallId(), 'lookup', ['q' => 'a'], 'call_1'),
        new ToolCall('fc_2', 'pay', [], $format === 'responses' && $provider === 'openai' ? 'call_2' : null)], [], [new ToolApprovalRequest('apr_1', 'fc_2')])]);
    $pay = $format === 'responses' && $provider === 'openai' ? 'call_2' : 'fc_2';

    $decision = [new ToolApprovalResponse('apr_1', true)];
    $stream ? iterator_to_array(openCallSession()->streamDecision($decision), false) : openCallSession()->decide($decision);

    $results = fn (): array => array_column(array_filter(openCallWire(end($this->requests)), fn (array $entry): bool => $entry[0] === 'result'), 2, 1);
    expect($results())->toEqual(['call_1' => OPEN_CALL_TEXT, $pay => 'PAID'])
        ->and(json_encode(openCallRows()))->not->toContain(OPEN_CALL_TEXT)
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect($results())->toEqual(['call_1' => 'FROM-THE-APPLICATION', $pay => 'PAID'])
        ->and([$paid, $this->ran])->toBe([1, 0]);
})->with('request formats')->with(['decide()' => [false], 'streamDecision()' => [true]]);

/** A step with a call no approval names and one an approval does; returns the call id the second has on the wire. */
function openCallStepWithApproval(int &$paid): string
{
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->using(function () use (&$paid): string {
        $paid++;

        return 'PAID';
    }));
    openCallSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall(openCallId(), 'lookup', ['q' => 'a'], 'call_1'),
        new ToolCall('fc_2', 'pay', [], openCallId() === 'fc_1' ? 'call_2' : null)], [], [new ToolApprovalRequest('apr_1', 'fc_2')])]);

    return openCallId() === 'fc_1' ? 'call_2' : 'fc_2';
}

/** Another row outside a run, which replaces the step before it. */
function openCallReplaceStep(string $by): void
{
    openCallSession()->thread()->record($by === 'a message' ? [new UserMessage('never mind')]
        : [new AssistantMessage('', [new ToolCall('fc_3', 'lookup', ['q' => 'b'], 'call_3')]), new ToolResultMessage([new ToolResult('fc_3', 'lookup', ['q' => 'b'], 'THREE', 'call_3')])]);
}

/** @return array<string, string> the results of the last request, by the call id they pair by */
function openCallResults(array $body): array
{
    return array_column(array_filter(openCallWire($body), fn (array $entry): bool => $entry[0] === 'result'), 2, 1);
}

it('stores no outcome for a call no approval names when its step is replaced', function (string $provider, string $model, string $format, string $by): void {
    openCallUse($provider, $model, $format);
    $paid = 0;
    $pay = openCallStepWithApproval($paid);
    openCallReplaceStep($by);

    $stored = array_merge(...array_map(fn (array $row): array => json_decode((string) $row['payload'], true)['tool_results'], openCallRows('tool_result')));
    expect(array_column($stored, 'result', 'tool_name'))->toBe(['pay' => 'Tool call was not run because a later step replaced it', ...($by === 'a message' ? [] : ['lookup' => 'THREE'])]);

    openCallSession()->send('hi');

    $others = [$pay => 'Tool call was not run because a later step replaced it', ...($by === 'a message' ? [] : [$provider === 'openai' && $format === 'responses' ? 'call_3' : 'fc_3' => 'THREE'])];
    expect(openCallResults(end($this->requests)))->toEqual(['call_1' => OPEN_CALL_TEXT, ...$others])
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect(openCallResults(end($this->requests)))->toEqual(['call_1' => 'FROM-THE-APPLICATION', ...$others])
        ->and([$paid, $this->ran])->toBe([0, 0]);
})->with('request formats')->with(['a message', 'a later step']);

it('never says a call that was started was not run when its step is replaced', function (string $by): void {
    openCallUse('openai', 'gpt-4o', 'responses');
    $paid = 0;
    openCallStepWithApproval($paid);
    DB::table('harness_thread_messages')->insert(['thread_id' => openCallSession()->thread()->getKey(), 'position' => 3, 'type' => 'tool_result', 'run_id' => 'run_lost',
        'payload' => '{"tool_results":[],"tool_approval_responses":[],"harness_started":{"tool_call_id":"fc_2","tool_name":"pay","approval_id":"apr_1"},"harness_answers_step":{"position":2}}',
        'created_at' => now(), 'updated_at' => now()]);
    openCallReplaceStep($by);
    openCallSession()->send('hi');

    expect(openCallResults(end($this->requests)))->toEqual(['call_1' => OPEN_CALL_TEXT, 'call_2' => OPEN_CALL_TEXT, ...($by === 'a message' ? [] : ['call_3' => 'THREE'])])
        ->and(json_encode(openCallRows()))->not->toContain('was not run')
        ->and([$paid, $this->ran])->toBe([0, 0]);
})->with(['a message', 'a later step']);

it('stores no outcome for a call no approval names when recovery ends its step', function (): void {
    openCallUse('openai', 'gpt-4o', 'responses');
    $paid = 0;
    openCallStepWithApproval($paid);
    $call = ['id' => 'fc_9', 'name' => 'lookup', 'arguments' => '{"q":"a"}', 'result_id' => 'call_9', 'reasoning_id' => null, 'reasoning_summary' => null];
    DB::table('harness_thread_messages')->insert(['thread_id' => openCallSession()->thread()->getKey(), 'position' => 3, 'type' => 'assistant', 'run_id' => 'run_lost',
        'payload' => json_encode(['content' => '', 'tool_calls' => [$call, $call], 'additional_content' => [], 'tool_approval_requests' => []]), 'created_at' => now(), 'updated_at' => now()]);

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps(openCallSession()->thread()), 'position'))->toBe([3]);
    openCallSession()->send('hi');

    expect(openCallResults(end($this->requests)))->toEqual(['call_1' => OPEN_CALL_TEXT, 'call_2' => 'Tool call was not run because a later step replaced it'])
        ->and(openCallRecordResult('FROM-THE-APPLICATION'))->toBeNull();

    openCallSession()->send('next');

    expect(openCallResults(end($this->requests))['call_1'])->toBe('FROM-THE-APPLICATION')
        ->and([$paid, $this->ran])->toBe([0, 0]);
});

it('answers a call with no stored result when the conversation is shortened', function (string $provider, string $model, string $format): void {
    openCallUse($provider, $model, $format);
    openCallSession()->thread()->record([new UserMessage('old'), new AssistantMessage('older')]);
    openCallHostStep();
    app()->bind(CompactionStrategy::class, fn (): KeepRecentTurns => new KeepRecentTurns(3));

    openCallSession()->send('hi');

    expect(openCallWire(end($this->requests)))->toBe([['user', 'go'], ['call', 'call_1'], ['result', 'call_1', OPEN_CALL_TEXT], ['user', 'hi']])
        ->and(openCallRows('tool_result'))->toBe([]);
})->with('request formats');

dataset('formats that pair results by name', ['gemini', 'vertex', 'ollama']);

/** The application's step under the id both steps have, and its result; the refusal's code, or null. */
function openCallReusedId(string $argument, ?string $result): ?string
{
    try {
        openCallSession()->thread()->record([$result === null
            ? new AssistantMessage('', [new ToolCall('x1', 'lookup', ['q' => $argument])])
            : new ToolResultMessage([new ToolResult('x1', 'lookup', ['q' => $argument], $result)])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

it('takes the application\'s result for a later step whose call has an earlier call\'s id, on a format that pairs by name', function (string $provider): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', ['project_id' => 'p', 'region' => 'us-central1', 'access_token' => 'sk-test']);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    openCallUse($provider, 'm', 'responses');
    $bodies = [];
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use (&$bodies, $provider) {
        $bodies[] = json_decode((string) $request->body(), true);

        return Http::response($provider === 'ollama'
            ? ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
    openCallSession()->thread()->record([new UserMessage('go')]);

    expect(openCallReusedId('a', null))->toBeNull()
        ->and(openCallReusedId('a', 'ONE'))->toBeNull()
        // The first step's call has its result.
        ->and(openCallReusedId('a', 'ONE-AGAIN'))->toBe('duplicate_tool_call_id')
        ->and(openCallReusedId('b', null))->toBeNull()
        ->and(openCallReusedId('b', 'TWO'))->toBeNull()
        // And so has the second's.
        ->and(openCallReusedId('b', 'TWO-AGAIN'))->toBe('duplicate_tool_call_id');

    openCallSession()->send('next');

    preg_match_all('/ONE(?:-AGAIN)?|TWO(?:-AGAIN)?/', (string) json_encode(end($bodies)), $sent);
    expect($sent[0])->toBe(['ONE', 'TWO'])
        ->and($this->ran)->toBe(0);
})->with('formats that pair results by name');

/** A later step asks a person about a call that has the id of an earlier call without a result. */
function openCallLaterQuestion(string $provider): void
{
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.vertex', ['project_id' => 'p', 'region' => 'us-central1', 'access_token' => 'sk-test']);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['lookup']);
    openCallUse($provider, 'm', 'responses');
    $test = test();
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test, $provider) {
        $test->requests = [...$test->requests, json_decode((string) $request->body(), true)];

        return Http::response($provider === 'ollama'
            ? ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
    openCallSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('x1', 'lookup', ['q' => 'a'])])]);
    openCallSession()->thread()->record([new AssistantMessage('', [new ToolCall('x1', 'lookup', ['q' => 'b'])], [], [new ToolApprovalRequest('apr_1', 'x1')])]);
}

it('takes a result recorded for an earlier call after an approval of a later one with its id for the later one, and does not run it', function (string $provider, bool $late): void {
    openCallLaterQuestion($provider);
    openCallSession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]));
    // Accepted without an error: the ids do not say which call is meant.
    expect($late ? openCallReusedId('a', 'ONE') : null)->toBeNull();

    openCallSession()->send('next');

    preg_match_all('/'.OPEN_CALL_TEXT.'|ONE|RAN/', (string) json_encode(end($this->requests)), $sent);
    expect($this->ran)->toBe($late ? 0 : 1)
        ->and($sent[0])->toBe([OPEN_CALL_TEXT, $late ? 'ONE' : 'RAN']);
    openCallSession()->send('again');
    expect($this->ran)->toBe($late ? 0 : 1);
})->with('formats that pair results by name')->with(['the result comes late' => [true], 'no result comes' => [false]]);

it('refuses a result for an earlier call while a later one with its id waits for a person', function (string $provider): void {
    openCallLaterQuestion($provider);

    expect(openCallReusedId('a', 'ONE'))->toBe('approval_pending')
        ->and($this->ran)->toBe(0);
})->with('formats that pair results by name');

it('keeps the outcome 0.26.11 stored for a call when a later step with its id gets a result, on a format that pairs by name', function (): void {
    config()->set('prism.providers.gemini.api_key', 'k');
    openCallUse('gemini', 'm', 'responses');
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    $body = null;
    Http::fake(function (Request $request) use (&$body) {
        $body = (string) $request->body();

        return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
    openCallEarlierConversation('openai', 'chat_completions');
    openCallSession()->thread()->record([new AssistantMessage('', [new ToolCall('call_1', 'lookup', ['q' => 'b'])])]);
    openCallSession()->thread()->record([new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'b'], 'TWO')])]);

    openCallSession()->send('next');

    preg_match_all('/'.OPEN_CALL_EARLIER_TEXT.'|TWO/', (string) $body, $sent);
    expect($sent[0])->toBe([OPEN_CALL_EARLIER_TEXT, 'TWO']);
});

it('still refuses a later step that has an earlier call\'s id where results pair by id', function (string $provider, string $model, string $format): void {
    openCallUse($provider, $model, $format);
    openCallSession()->thread()->record([new UserMessage('go')]);

    expect(openCallReusedId('a', null))->toBeNull();
    openCallSession()->thread()->record([new ToolResultMessage([new ToolResult('x1', 'lookup', ['q' => 'a'], 'ONE', 'x1')])]);
    expect(openCallReusedId('b', null))->toBe('duplicate_tool_call_id');
})->with('request formats');
