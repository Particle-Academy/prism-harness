<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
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

// A call that is answered by the harness's own text because it could not be
// told what happened ("a later step replaced it", "it may have run") takes the
// application's real result when the application records one later. Storing
// that result runs nothing and asks nobody, and every later request answers
// the call once, with the application's result, directly after its own step.
// Every other outcome keeps the call closed: a run's result, a person's
// decision, a pending approval, and the harness's "not offered" answer, which
// the model has already been sent. Every assertion reads the request bytes,
// the stored rows or the tools that ran. The texts are literals.

dataset('replaced call formats', [
    'OpenAI chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'OpenAI Responses' => ['openai', 'gpt-4o', 'responses'],
    'Anthropic' => ['anthropic', 'claude-sonnet-5-5', 'responses'],
]);

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'other']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->ran = [];
    $this->requests = [];
    // True when the next reply asks for pay.
    $this->asks = false;
    $requests = &$this->requests;
    $asks = &$this->asks;
    Http::fake(function (Request $request) use (&$requests, &$asks) {
        $requests[] = json_decode((string) $request->body(), true);
        [$call, $asks] = [$asks, false];
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => $call ? [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'pay', 'input' => ['of' => 'first']]] : [['type' => 'text', 'text' => 'done']],
                'stop_reason' => $call ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_ends_with($request->url(), '/responses')) {
            return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [$call ? ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"of":"first"}']
                    : ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
        }

        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'choices' => [['index' => 0,
            'message' => $call ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => '{"of":"first"}']]]]
                : ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => $call ? 'tool_calls' : 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
});

function replacedUse(string $provider, string $model, string $format): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism.providers.openai.api_format', $format);
    $test = test();
    foreach (['pay', 'other'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->withStringParameter('of', 'of', required: false)->using(function (string $of = '') use ($test, $name): string {
            // Through the test proxy: an appended element would be lost.
            $test->ran = [...$test->ran, $name];

            return 'RAN';
        }));
    }
}

function replacedSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The id the provider gave the call, and the one its result is keyed by. */
function replacedIds(string $n = '1'): array
{
    return config('prism-harness.agent.provider') === 'openai' && config('prism.providers.openai.api_format') === 'responses' ? ["fc_$n", "call_$n"] : ["call_$n", "call_$n"];
}

/** Leave pay without a result: asked (the harness paused on it) or unasked (the application recorded it). */
function replacedOpen(string $call): ?string
{
    if ($call === 'unasked') {
        [$id, $key] = replacedIds();
        replacedSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall($id, 'pay', ['of' => 'first'], $key)])]);

        return null;
    }
    test()->asks = true;
    $pending = replacedSession()->send('go')->pendingApprovals();
    expect($pending)->toHaveCount(1);

    return $pending[0]->approvalId;
}

function replacedBy(string $by): void
{
    if ($by === 'a message') {
        replacedSession()->thread()->record([new UserMessage('never mind')]);
    } else {
        [$id, $key] = replacedIds('2');
        replacedSession()->thread()->record([new AssistantMessage('', [new ToolCall($id, 'other', [], $key)]), new ToolResultMessage([new ToolResult($id, 'other', [], 'OTHER', $key)])]);
    }
    replacedSession()->send('next');
}

/** Record the application's result for pay; the refusal's code, or null when it was stored. */
function replacedRecordReal(string $content = 'REAL'): ?string
{
    [$id, $key] = replacedIds();
    try {
        replacedSession()->thread()->record([new ToolResultMessage([new ToolResult($id, 'pay', ['of' => 'first'], $content, $key)])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** @return list<list<string>> every call and result of a request, in order, by the call's key */
function replacedWire(array $body): array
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
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $wire[] = ['call', $block['id']];
                } elseif (($block['type'] ?? null) === 'tool_result') {
                    $wire[] = ['result', $block['tool_use_id'], $text($block['content'])];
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
function replacedRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get(['position', 'type', 'run_id', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

/** Every approval request stored in the thread. */
function replacedRequests(): array
{
    return array_merge(...array_map(fn (array $row): array => json_decode((string) $row['payload'], true)['tool_approval_requests'] ?? [], replacedRows()));
}

it('stores the application\'s result for a call the harness answered as replaced or as possibly run, runs nothing, asks nobody, and sends that result once with its own step', function (string $provider, string $model, string $format, string $call, string $by): void {
    replacedUse($provider, $model, $format);
    replacedOpen($call);
    replacedBy($by);
    $stored = replacedRows();
    $asked = replacedRequests();

    expect(replacedRecordReal())->toBeNull();

    replacedSession()->send('again');
    replacedSession()->send('later');

    $after = $by === 'a later step' ? [['call', 'call_1'], ['result', 'call_1', 'REAL'], ['call', 'call_2'], ['result', 'call_2', 'OTHER']] : [['call', 'call_1'], ['result', 'call_1', 'REAL']];
    expect(array_map(replacedWire(...), array_slice($this->requests, -2)))->toBe([$after, $after])
        ->and(array_slice(replacedRows(), 0, count($stored)))->toBe($stored)
        ->and(replacedRequests())->toBe($asked)
        ->and($this->ran)->toBe([])
        ->and(replacedRecordReal('AGAIN'))->toBe('duplicate_tool_call_id');
})->with('replaced call formats')->with(['asked', 'unasked'])->with(['a later step', 'a message']);

it('takes the application\'s result for a call only where nothing has settled it otherwise', function (string $provider, string $model, string $format, string $outcome, ?string $code): void {
    replacedUse($provider, $model, $format);
    $approval = replacedOpen('asked');
    match ($outcome) {
        'pending' => null,
        'ran after a yes' => replacedSession()->approve($approval),
        'a yes not yet acted on' => replacedSession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse($approval, true)])),
        'a no' => replacedSession()->deny($approval),
        'a no with a reason' => replacedSession()->deny($approval, 'not today'),
        'a no not yet acted on' => replacedSession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse($approval, false, 'not today')])),
        'not offered' => replacedSession()->send('next', ['other']),
    };
    $stored = replacedRows();
    $sent = count($this->requests);

    expect(replacedRecordReal())->toBe($code)
        ->and(count(replacedRows()))->toBe(count($stored) + ($code === null ? 1 : 0))
        ->and(array_slice(replacedRows(), 0, count($stored)))->toBe($stored)
        ->and(count($this->requests))->toBe($sent)
        ->and($this->ran)->toBe($outcome === 'ran after a yes' ? ['pay'] : []);
})->with('replaced call formats')->with([
    'pending' => ['pending', 'approval_pending'],
    'ran after a yes' => ['ran after a yes', 'duplicate_tool_call_id'],
    'a yes not yet acted on' => ['a yes not yet acted on', null],
    'a no' => ['a no', 'duplicate_tool_call_id'],
    'a no with a reason' => ['a no with a reason', 'duplicate_tool_call_id'],
    'a no not yet acted on' => ['a no not yet acted on', 'approval_pending'],
    'not offered' => ['not offered', 'duplicate_tool_call_id'],
]);

/**
 * The rows 0.26.11 stored, through its public paths, for a call left without a
 * result (asked: the harness paused on it; unasked: the application recorded
 * it), replaced by a later step or a message, a turn, and then the
 * application's real result, which 0.26.11 stored.
 *
 * @return list<array<string, mixed>>
 */
function replacedEarlierConversation(string $provider, string $format, string $scenario): array
{
    $rows = json_decode((string) file_get_contents(__DIR__.'/Fixtures/replaced-then-real/'.$scenario.'-'.($provider === 'openai' ? 'openai-'.$format : $provider).'.json'), true, flags: JSON_THROW_ON_ERROR);
    $thread = replacedSession()->thread();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }

    return $rows;
}

it('sends the application\'s result once, with its own step, from a conversation 0.26.11 stored, and leaves those rows as they were', function (string $provider, string $model, string $format, string $call, string $by): void {
    replacedUse($provider, $model, $format);
    $rows = replacedEarlierConversation($provider, $format, "$call-$by");

    replacedSession()->send('again');

    $after = $by === 'step' ? [['call', 'call_1'], ['result', 'call_1', 'REAL'], ['call', 'call_2'], ['result', 'call_2', 'OTHER']] : [['call', 'call_1'], ['result', 'call_1', 'REAL']];
    expect(replacedWire(end($this->requests)))->toBe($after)
        ->and(array_slice(replacedRows(), 0, count($rows)))->toBe(array_map(fn (array $row): array => ['position' => $row['position'], 'type' => $row['type'], 'run_id' => $row['run_id'], 'payload' => $row['payload']], $rows))
        ->and($this->ran)->toBe([]);
})->with('replaced call formats')->with(['asked', 'unasked'])->with(['step', 'message']);

it('says why it refuses a result for a call whose approval is not settled, decided or not', function (string $state): void {
    replacedUse('openai', 'gpt-4o', 'responses');
    $approval = replacedOpen('asked');
    if ($state !== 'no decision yet') {
        replacedSession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse($approval, $state === 'a yes no run acted on')]));
    }
    [$id, $key] = replacedIds();

    expect(fn () => replacedSession()->thread()->record([new ToolResultMessage([new ToolResult($id, 'pay', ['of' => 'first'], 'REAL', $key)])]))
        ->toThrow(ApprovalPending::class, 'A tool result names the call to pay, whose approval is not settled yet, decided or not, so nothing was recorded. Resume or decide the approval instead.');
})->with(['no decision yet', 'a no no run acted on']);

/**
 * A copy of the paused step, recorded by the application under the same call
 * id with the same approval request, as a release that accepted it stored it.
 * With $result, the application's own result for the copy's call is stored
 * after it.
 */
function replacedStoredCopy(string $approval, ?string $result): int
{
    [$id, $key] = replacedIds();
    $thread = replacedSession()->thread();
    $position = (int) $thread->storedMessages()->max('position');
    $copy = new AssistantMessage('', [new ToolCall($id, 'pay', ['of' => 'first'], $key)], [Thread::HOST_ROW => true], [new ToolApprovalRequest($approval, $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $rows = [[MessageMapper::TYPE_ASSISTANT, MessageMapper::toArray($copy)]];
    if ($result !== null) {
        $rows[] = [MessageMapper::TYPE_TOOL_RESULT, MessageMapper::toArray(new ToolResultMessage([new ToolResult($id, 'pay', ['of' => 'first'], $result, $key)]))];
    }
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $position + 1 + $i, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    return $position + 1;
}

it('never tells the model, nor stores, that the application\'s copied call was not run when the application recorded its result', function (string $provider, string $model, string $format): void {
    replacedUse($provider, $model, $format);
    $approval = replacedOpen('asked');
    $copy = replacedStoredCopy($approval, 'APP-RAN');
    $stored = count(replacedRows());

    replacedSession()->send('again');

    $said = [];
    foreach (array_slice(replacedRows(), $stored) as $row) {
        $payload = json_decode((string) $row['payload'], true);
        foreach ($payload['tool_results'] ?? [] as $result) {
            $said[] = [$payload['harness_answers_step']['position'] ?? null, $result['result']];
        }
    }
    $sent = array_values(array_filter(replacedWire(end($this->requests)), fn (array $item): bool => $item[0] === 'result'));

    expect(array_filter($said, fn (array $outcome): bool => $outcome[0] === $copy))->toBe([])
        ->and(array_filter($sent, fn (array $item): bool => $item[2] !== 'APP-RAN' && str_contains($item[2], 'not run') && ! str_contains($item[2], 'a later step replaced it')))->toBe([])
        ->and($this->ran)->toBe([]);
})->with('replaced call formats');
