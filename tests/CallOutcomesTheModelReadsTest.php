<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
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

// What the model reads for each call of a conversation, in the words of the
// row's name, part by part: a story in this version, or one 0.26.11 stored
// (Fixtures/call-outcomes/v0.26.11.json holds its rows as that version wrote
// them; the parts "started" and "the text for a replaced step" were put in
// beside it), and then two messages. Read are who was paid, what record() said to
// the application's result, and every call and every answer of both requests.

beforeEach(function (): void {
    Http::preventStrayRequests();
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.$name.api_key", 'sk-test');
    }
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->ran = [];
    $this->requests = [];
    $this->names = [];
    $this->during = null;
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->withStringParameter('of', 'What', required: false)->using(fn (string $of = ''): string => 'LOOK RAN'));
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->ran = [...$test->ran, $to];
        [$during, $test->during] = [$test->during, null];
        $during === null || $during();

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test) {
        $test->requests = [...$test->requests, json_decode((string) $request->body(), true)];
        [$names, $test->names] = [$test->names, []];
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => $names === [] ? [['type' => 'text', 'text' => 'done']] : array_map(fn (int $i): array => ['type' => 'tool_use', 'id' => 'call_'.($i + 1), 'name' => 'pay', 'input' => ['to' => $names[$i]]], array_keys($names)),
                'stop_reason' => $names === [] ? 'end_turn' : 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_contains($request->url(), 'ollama')) {
            return Http::response(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $names === [] ? 'done' : '', ...($names === [] ? [] : ['tool_calls' => array_map(fn (string $name): array => ['function' => ['name' => 'pay', 'arguments' => ['to' => $name]]], $names)])],
                'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1]);
        }
        if (str_contains($request->url(), 'generateContent')) {
            return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => $names === [] ? [['text' => 'done']] : array_map(fn (string $name): array => ['functionCall' => ['name' => 'pay', 'args' => ['to' => $name]]], $names)],
                'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
        }

        return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => $names === [] ? [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]]
                : array_map(fn (int $i): array => ['id' => 'fc_'.($i + 1), 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_'.($i + 1), 'name' => 'pay', 'arguments' => json_encode(['to' => $names[$i]])], array_keys($names)),
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

/** A session of its own for every use, as another request would have. */
function settledSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<array<string, mixed>> */
function settledRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get(['position', 'type', 'run_id', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

/** The model asks for pay once per name. @return list<string> the approval ids */
function settledAsk(string ...$names): array
{
    test()->names = $names;
    $asked = array_map(fn (object $request): string => $request->approvalId, settledSession()->send('go')->pendingApprovals());
    expect($asked)->toHaveCount(count($names));

    return $asked;
}

/** Store an answer that no run acts on. */
function settledAnswer(string $approval, bool $yes, ?string $reason = 'Not today.'): void
{
    $row = new ToolResultMessage([], [new ToolApprovalResponse($approval, $yes, $yes ? null : $reason)]);
    settledSession()->thread()->recordDecisions($row);
}

/** The step the first question is of: its position, and the ids of its first call. @return array{int, string, ?string} */
function settledCall(): array
{
    foreach (settledRows() as $row) {
        $call = json_decode((string) $row['payload'], true)['tool_calls'][0] ?? null;
        if ($call !== null) {
            return [(int) $row['position'], $call['id'], $call['result_id'] ?? null];
        }
    }
    throw new LogicException('No step is stored.');
}

/** Put a row in the table, past every check. */
function settledRow(array $payload, ?string $run): void
{
    DB::table('harness_thread_messages')->insert(['thread_id' => settledSession()->thread()->getKey(), 'position' => (int) DB::table('harness_thread_messages')->max('position') + 1,
        'type' => MessageMapper::TYPE_TOOL_RESULT, 'run_id' => $run, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
}

/** The start entry a run writes before it runs the first call. */
function settledStart(string $approval): void
{
    [$position, $id] = settledCall();
    settledRow(Thread::startedPayload($id, 'pay', $approval, $position), 'run-earlier');
}

/** The application records a later step of its own, with its result. */
function settledLaterStep(): void
{
    $id = config('prism-harness.agent.provider') === 'openai' ? 'fc_9' : 'call_9';
    settledSession()->thread()->record([new AssistantMessage('', [new ToolCall($id, 'look', ['of' => 'x'], 'call_9')]), new ToolResultMessage([new ToolResult($id, 'look', ['of' => 'x'], 'LOOKED', 'call_9')])]);
}

/** The application records its result for the first call. @return string 'stored', or the code of the refusal */
function settledResult(string $to, ?string $under = null): string
{
    [, $id, $key] = settledCall();
    try {
        settledSession()->thread()->record([new ToolResultMessage([new ToolResult($under ?? $id, 'pay', ['to' => $to], 'FROM THE APP', $key)])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return 'stored';
}

/** Every call and every answer of a request, in order; the answers of one step sorted. */
function settledWire(array $body): string
{
    $wire = $answers = [];
    $text = fn (mixed $content): string => is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
    $add = function (?string $call, ?string $answer = null) use (&$wire, &$answers): void {
        if ($answer !== null) {
            $answers[] = $answer;

            return;
        }
        sort($answers);
        array_push($wire, ...$answers);
        $answers = [];
        $call === null || $wire[] = $call;
    };
    $said = fn (array $arguments): string => implode(',', $arguments);
    foreach ($body['input'] ?? $body['messages'] ?? $body['contents'] ?? [] as $item) {
        match ($item['type'] ?? null) {
            'function_call' => $add("{$item['call_id']} {$item['name']} ".$said(json_decode($item['arguments'], true))),
            'function_call_output' => $add(null, "{$item['call_id']}: ".$text($item['output'])),
            default => null,
        };
        foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $block) {
            match ($block['type'] ?? null) {
                'tool_use' => $add("{$block['id']} {$block['name']} ".$said((array) $block['input'])),
                'tool_result' => $add(null, "{$block['tool_use_id']}: ".$text($block['content'])),
                default => null,
            };
        }
        foreach ($item['tool_calls'] ?? [] as $call) {
            $add("{$call['function']['name']} ".$said((array) $call['function']['arguments']));
        }
        if (($item['role'] ?? null) === 'tool') {
            $add(null, "{$item['tool_name']}: {$item['content']}");
        }
        foreach ($item['parts'] ?? [] as $part) {
            if (isset($part['functionCall'])) {
                $add("{$part['functionCall']['name']} ".$said((array) ($part['functionCall']['args'] ?? [])));
            } elseif (isset($part['functionResponse'])) {
                $add(null, "{$part['functionResponse']['name']}: ".json_decode((string) $part['functionResponse']['response']['content']));
            }
        }
    }
    $add(null);

    return implode(' | ', $wire);
}

/** The approval ids of the first step that asked. @return list<string> */
function settledAsked(): array
{
    foreach (settledRows() as $row) {
        $asked = json_decode((string) $row['payload'], true)['tool_approval_requests'] ?? [];
        if ($asked !== []) {
            return array_column($asked, 'approval_id');
        }
    }

    return [];
}

/** A step of the application with two calls of one tool that have ids of their own, both approved. */
function settledTwoCalls(): void
{
    settledSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('x1', 'pay', ['to' => 'ALICE']), new ToolCall('x2', 'pay', ['to' => 'BOB'])], [],
        [new ToolApprovalRequest('apr_1', 'x1', ToolApprovalRequest::ARGUMENTS_AS_SENT), new ToolApprovalRequest('apr_2', 'x2', ToolApprovalRequest::ARGUMENTS_AS_SENT)])]);
    settledAnswer('apr_1', true);
    settledAnswer('apr_2', true);
}

/** A step of the application that no approval was asked for. */
function settledHostStep(): void
{
    [$id, $key] = config('prism-harness.agent.provider') === 'openai' ? ['fc_1', 'call_1'] : ['call_1', 'call_1'];
    settledSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall($id, 'pay', ['to' => 'ALICE'], $key)])]);
}

/** @param list<ToolApprovalResponse> $answers */
function settledDecide(array $answers): void
{
    try {
        settledSession()->decide($answers);
    } catch (HasErrorCode) {
        // An answer may be refused. Who was paid and what is sent tell the rest.
    }
}

/** Damage the newest row. */
function settledDamage(string $form): void
{
    $newest = DB::table('harness_thread_messages')->where('position', DB::table('harness_thread_messages')->max('position'));
    if ($form === 'of an unknown type') {
        $newest->update(['type' => 'tool_outcome']);

        return;
    }
    $payload = json_decode((string) $newest->value('payload'), true);
    match ($form) {
        'with a text for its entry' => $payload['harness_started'] = 'pay',
        'without its position' => $payload['harness_answers_step'] = [],
        'with a text for its position' => $payload['harness_answers_step']['position'] = (string) $payload['harness_answers_step']['position'],
        'with another call id' => $payload['harness_started']['tool_call_id'] = 'fc_other',
        'without its list of results' => $payload['tool_results'] = null,
        'with a text for the list' => $payload['tool_results'] = 'FROM THE APP',
        'without its ids' => $payload['tool_results'] = [array_diff_key($payload['tool_results'][0], ['tool_call_id' => 0, 'tool_call_result_id' => 0])],
        'without its tool name' => $payload['tool_results'] = [array_diff_key($payload['tool_results'][0], ['tool_name' => 0])],
    };
    DB::table('harness_thread_messages')->where('position', DB::table('harness_thread_messages')->max('position'))->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
}

/** An earlier turn: a step of the application with one call, asked about under `$approval`. */
function settledFirstTurn(string $approval, bool $answered): void
{
    settledSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'ALICE'])], [], [new ToolApprovalRequest($approval, 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])]);
    if ($answered) {
        settledAnswer($approval, true);
        settledResult('ALICE');
    }
}

/** The next turn, whose last call has the id of the earlier turn's call. */
function settledNextTurn(string ...$before): void
{
    $calls = $requests = [];
    foreach ([...$before, 'BOB'] as $at => $name) {
        $id = $name === 'BOB' ? 'c1' : "x$at";
        $calls[] = new ToolCall($id, 'pay', ['to' => $name]);
        $requests[] = new ToolApprovalRequest("apr_$name", $id, ToolApprovalRequest::ARGUMENTS_AS_SENT);
    }
    settledSession()->thread()->record([new UserMessage('go on'), new AssistantMessage('', $calls, [], $requests)]);
}

/** A no stored under the id of a call, past every check, also from inside a run. */
function settledNoForTheCallId(): void
{
    DB::table('harness_thread_messages')->insert(['thread_id' => DB::table('harness_thread_messages')->value('thread_id'), 'position' => (int) DB::table('harness_thread_messages')->max('position') + 1, 'type' => MessageMapper::TYPE_TOOL_RESULT, 'run_id' => null,
        'payload' => json_encode(['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'c1', 'approved' => false, 'reason' => 'Not today.']]], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * A stored row with a result that cannot be read: `$readable` before it, and `$answers` in the same row.
 *
 * @param  list<string>  $without  the keys the damaged entry lost; empty for a text in its place
 */
function settledDamagedRow(bool $harness, ?string $readable, string $damaged, array $without, ?bool $answers = null): void
{
    $position = settledCall()[0];
    $calls = [];
    foreach (json_decode((string) DB::table('harness_thread_messages')->where('position', $position)->value('payload'), true)['tool_calls'] as $call) {
        $calls[is_array($call['arguments']) ? $call['arguments']['to'] : json_decode($call['arguments'], true)['to']] = $call;
    }
    $entry = fn (string $to): array => MessageMapper::toArray(new ToolResultMessage([new ToolResult($calls[$to]['id'], 'pay', ['to' => $to], 'FROM THE APP', $calls[$to]['result_id'] ?? null)]))['tool_results'][0];
    settledRow([
        'tool_results' => [...($readable === null ? [] : [$entry($readable)]), $without === [] ? 'FROM THE APP' : array_diff_key($entry($damaged), array_flip($without))],
        'tool_approval_responses' => $answers === null ? [] : array_map(fn (string $id): array => ['approval_id' => $id, 'approved' => $answers, 'reason' => $answers ? null : 'Not today.'], settledAsked()),
        ...($harness ? [Thread::ANSWERS_STEP => ['position' => $position]] : []),
    ], $harness ? 'run-earlier' : null);
}

/** Two results in one record(), each under the id it is given; null is the call's own id. */
function settledTwoResults(?string $first, string $second, string $to, bool $note = false): string
{
    [, $id, $key] = settledCall();
    try {
        settledSession()->thread()->record([new ToolResultMessage([new ToolResult($first ?? $id, 'pay', ['to' => 'ALICE'], 'FROM THE APP', $key), new ToolResult($second, 'pay', ['to' => $to], 'SECOND', $key)]), ...($note ? [new UserMessage('a note')] : [])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return 'stored';
}

/** What is stored as results of pay, in order, and the application's note. */
function settledStored(): string
{
    $ids = $stored = [];
    foreach (settledRows() as $row) {
        $payload = json_decode((string) $row['payload'], true);
        array_push($ids, ...array_column($payload['tool_calls'] ?? [], 'id'));
        foreach ($payload['tool_results'] ?? [] as $result) {
            $stored[] = $result['result'].(in_array($result['tool_call_id'], $ids, true) ? '' : ' under another id');
        }
        ($payload['content'] ?? null) === 'a note' && $stored[] = 'a note';
    }

    return $stored === [] ? 'nothing' : implode(' + ', $stored);
}

/** The results of pay in the conversation the harness gives to the core. */
function settledHandedOn(): string
{
    $thread = settledSession()->thread();
    $results = [];
    foreach (method_exists($thread, 'historyToSend') ? $thread->historyToSend() : $thread->messages() as $message) {
        foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
            $result->toolName === 'pay' && $results[] = $result->result;
        }
    }

    return $results === [] ? 'nothing' : implode(' + ', $results);
}

/** A no of the application, by record(). */
function settledNo(string $approval): void
{
    settledSession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($approval, false, 'Not today.')])]);
}

/** A no put in the table, also from inside a run. */
function settledNoStored(string $approval): void
{
    DB::table('harness_thread_messages')->insert(['thread_id' => DB::table('harness_thread_messages')->value('thread_id'), 'position' => (int) DB::table('harness_thread_messages')->max('position') + 1, 'type' => MessageMapper::TYPE_TOOL_RESULT, 'run_id' => null,
        'payload' => json_encode(['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $approval, 'approved' => false, 'reason' => 'Not today.']]], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
}

/** The application deletes its first step and that step's result; the answer to it stays. */
function settledCut(): void
{
    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    $gone = $rows->filter(static fn (object $row): bool => $row->type === MessageMapper::TYPE_ASSISTANT || (json_decode((string) $row->payload, true)['tool_results'] ?? []) !== []);
    expect($gone)->toHaveCount(2)->and($rows)->toHaveCount(4);
    DB::table('harness_thread_messages')->whereIn('id', $gone->pluck('id')->all())->delete();
}

/** The stored step holds a second question, about a call id no call has. */
function settledStrayQuestion(): void
{
    $row = DB::table('harness_thread_messages')->where('position', settledCall()[0]);
    $payload = json_decode((string) $row->value('payload'), true);
    $payload['tool_approval_requests'][] = [...$payload['tool_approval_requests'][0], 'approval_id' => 'apr_stray', 'tool_call_id' => 'call_nobody_made'];
    $row->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
}

/** A row of this type with more fields. */
function settledField(array $fields, string $type): void
{
    settledRow([...($type === MessageMapper::TYPE_SYSTEM ? ['content' => 'note'] : ['tool_results' => [], 'tool_approval_responses' => []]), ...$fields], null);
    DB::table('harness_thread_messages')->where('position', DB::table('harness_thread_messages')->max('position'))->update(['type' => $type]);
}

/** What record() says to a no, with a yes to another question beside it. */
function settledBoth(?string $yes, string $no): string
{
    try {
        settledSession()->thread()->record([new ToolResultMessage([], [...($yes === null ? [] : [new ToolApprovalResponse($yes, true)]), new ToolApprovalResponse($no, false, 'Not today.')])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return 'stored';
}

/** The stored step holds a second question about its call, in a list of its own. */
function settledDeepQuestion(): void
{
    $row = DB::table('harness_thread_messages')->where('position', settledCall()[0]);
    $payload = json_decode((string) $row->value('payload'), true);
    $payload['tool_approval_requests'][] = [[...$payload['tool_approval_requests'][0], 'approval_id' => 'apr_deep']];
    $row->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
}

/** One part of a story, in the words of the row's name. @return ?string what record() said, when the part is the application's result */
function settledPart(string $part): ?string
{
    $asked = settledAsked();
    $no = ['approval_id' => $asked[0] ?? '', 'approved' => false, 'reason' => 'Not today.'];
    if (str_starts_with($part, 'a start ')) {
        settledStart($asked[0]);
        settledDamage(substr($part, 8));

        return null;
    }
    if (str_starts_with($part, 'a stored result ')) {
        [, $id, $key] = settledCall();
        settledRow(MessageMapper::toArray(new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'ALICE'], 'FROM THE APP', $key)])), null);
        settledDamage(substr($part, 16));

        return null;
    }
    $results = [
        'result' => ['ALICE'],
        'result with other arguments' => ['CAROL'],
        'result under another id' => ['ALICE', 'elsewhere_1'],
        'result under a second other id' => ['CAROL', 'elsewhere_2', 'SECOND'],
        'result under an empty id' => ['ALICE', ''],
        'result under the id of the other call' => ['ALICE', 'x2'],
    ];
    if (isset($results[$part])) {
        return settledResult(...$results[$part]);
    }
    $said = match ($part) {
        'a yes and a no under an unknown id by record' => settledBoth($asked[0], 'apr_nobody'),
        'a list with a no for another thread and a yes by record' => settledBoth($asked[0], 'apr_other_agent'),
        'no to turn 2 by record' => settledBoth(null, 'apr_BOB'),
        'two results under other ids at a time' => settledTwoResults('elsewhere_1', 'elsewhere_2', 'CAROL'),
        'two results with the same arguments under other ids at a time' => settledTwoResults('elsewhere_1', 'elsewhere_2', 'ALICE'),
        'two results under other ids at a time and a note' => settledTwoResults('elsewhere_1', 'elsewhere_2', 'CAROL', true),
        'its own result and one under another id at a time' => settledTwoResults(null, 'elsewhere_2', 'CAROL'),
        'what is stored' => '+, stored: '.settledStored(),
        'what is handed on' => '+, handed on: '.settledHandedOn(),
        default => null,
    };
    if ($said !== null) {
        return $said;
    }
    $answers = fn (array $answer): array => ['tool_results' => [], 'tool_approval_responses' => [$answer]];
    match ($part) {
        'asked' => settledAsk('ALICE'),
        'asked for two' => settledAsk('ALICE', 'BOB'),
        'nobody was asked' => settledHostStep(),
        'two calls approved' => settledTwoCalls(),
        'yes' => settledAnswer($asked[0], true),
        'yes to both' => [settledAnswer($asked[0], true), settledAnswer($asked[1], true)],
        'turn 1 with the call id' => settledFirstTurn('c1', true),
        'turn 1 with the call id unanswered' => settledFirstTurn('c1', false),
        'turn 1 with its own id' => settledFirstTurn('apr_ALICE', true),
        'turn 1 with its own id unanswered' => settledFirstTurn('apr_ALICE', false),
        'no to turn 1' => settledNo('apr_ALICE'),
        'no to turn 2 before its question' => settledNoStored('apr_BOB'),
        'turn 2 approved and ran' => settledSession()->approve('apr_BOB'),
        'no with a space after its id' => settledNoStored($asked[0].' '),
        'no under an unknown id' => settledNoStored('apr_nobody'),
        'no with its id in other case' => settledNoStored(strtoupper($asked[0]) === $asked[0] ? strtolower($asked[0]) : strtoupper($asked[0])),
        'no with an invisible character after its id' => settledNoStored($asked[0].mb_chr(0x200B)),
        'no with a cut-off id' => settledNoStored(substr($asked[0], 0, -3)),
        'a list with a no for another thread and a yes' => settledRow(['tool_results' => [], 'tool_approval_responses' => [[...$no, 'approval_id' => 'apr_other_agent'], ['approval_id' => $asked[0], 'approved' => true, 'reason' => null]]], null),
        'turn 2 with a no before its question' => settledSession()->thread()->record([new UserMessage('go on'), new ToolResultMessage([], [new ToolApprovalResponse('apr_BOB', false, 'Not today.')]), new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'BOB'])], [], [new ToolApprovalRequest('apr_BOB', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])]),
        'the application cuts turn 1 but for its answer' => settledCut(),
        'no with a space for the second while the first runs' => test()->during = function () use ($asked): void {
            settledNoStored($asked[1].' ');
        },
        'an answer row with a yes and a no one list too deep' => settledRow(['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $asked[0], 'approved' => true, 'reason' => null], [$no]]], null),
        'a second question one list too deep' => settledDeepQuestion(),
        'a second question about a call nobody made' => settledStrayQuestion(),
        'no to the second question' => settledNo('apr_stray'),
        'an answer row with a yes and a no to the second question' => settledRow(['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $asked[0], 'approved' => true, 'reason' => null], [...$no, 'approval_id' => 'apr_deep']]], null),
        'turn 2' => settledNextTurn(),
        'turn 2 with two calls' => settledNextTurn('CAROL'),
        'yes to turn 2' => settledAnswer('apr_BOB', true),
        'yes to both calls of turn 2' => [settledAnswer('apr_CAROL', true), settledAnswer('apr_BOB', true)],
        'no for the call id' => settledNoForTheCallId(),
        'no for the call id by record' => settledSession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse('c1', false, 'Not today.')])]),
        'no for the call id while the first call runs' => test()->during = settledNoForTheCallId(...),
        'a result beside one without its ids' => settledDamagedRow(false, 'ALICE', 'BOB', ['tool_call_id', 'tool_call_result_id']),
        'a result of the harness beside one without its ids' => settledDamagedRow(true, 'ALICE', 'BOB', ['tool_call_id', 'tool_call_result_id']),
        'a result beside one without its tool name' => settledDamagedRow(false, 'ALICE', 'BOB', ['tool_name']),
        'a result beside a second one for its call without its tool name' => settledDamagedRow(false, 'ALICE', 'ALICE', ['tool_name']),
        'a result beside a text' => settledDamagedRow(false, 'ALICE', 'BOB', []),
        'a result without its ids and a yes' => settledDamagedRow(false, null, 'ALICE', ['tool_call_id', 'tool_call_result_id'], true),
        'a result of the harness without its ids and a yes' => settledDamagedRow(true, null, 'ALICE', ['tool_call_id', 'tool_call_result_id'], true),
        'a result without its ids and a no' => settledDamagedRow(false, null, 'ALICE', ['tool_call_id', 'tool_call_result_id'], false),
        'a result beside one without its ids and a yes to both' => settledDamagedRow(false, 'ALICE', 'BOB', ['tool_call_id', 'tool_call_result_id'], true),
        'no' => settledAnswer($asked[0], false),
        'no without a reason' => settledAnswer($asked[0], false, null),
        'approved and ran' => settledSession()->approve($asked[0]),
        'yes by decide' => settledDecide([new ToolApprovalResponse($asked[0], true)]),
        'yes to both by decide' => settledDecide([new ToolApprovalResponse($asked[0], true), new ToolApprovalResponse($asked[1], true)]),
        'no by decide' => settledDecide([new ToolApprovalResponse($asked[0], false, 'Not today.')]),
        'no by record' => settledSession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($asked[0], false, 'Not today.')])]),
        'the text for a replaced step' => settledRow($answers([...$no, 'reason' => 'Tool call was not run because a later step replaced it']), 'run-earlier'),
        'started' => settledStart($asked[0]),
        'message' => settledSession()->thread()->record([new UserMessage('never mind')]),
        'a turn' => settledSession()->send('go on'),
        'later step' => settledLaterStep(),
        'a field approved without an id on a result row' => settledField(['approved' => false], MessageMapper::TYPE_TOOL_RESULT),
        'a field approved without an id on a system row' => settledField(['approved' => false], MessageMapper::TYPE_SYSTEM),
        'a no without a value for its id on a result row' => settledField([...$no, 'approval_id' => null], MessageMapper::TYPE_TOOL_RESULT),
        'a no without a value for its id on a system row' => settledField([...$no, 'approval_id' => null], MessageMapper::TYPE_SYSTEM),
        'a no on a result row' => settledRow(['tool_results' => [], 'tool_approval_responses' => [], ...$no], null),
        'a no on a system row' => [settledRow(['content' => 'note', ...$answers($no)], null),
            DB::table('harness_thread_messages')->where('position', DB::table('harness_thread_messages')->max('position'))->update(['type' => MessageMapper::TYPE_SYSTEM])],
        'a no under the id of the call' => settledRow($answers([...$no, 'approval_id' => settledCall()[1]]), null),
    };

    return null;
}

/** Store the rows 0.26.11 wrote for a conversation. */
function settledEarlier(string $conversation): void
{
    $chats = json_decode((string) file_get_contents(__DIR__.'/Fixtures/call-outcomes/v0.26.11.json'), true, flags: JSON_THROW_ON_ERROR);
    $thread = settledSession()->thread()->getKey();
    foreach ($chats[$conversation] as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }
}

function settledUse(string $provider): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', ['openai' => 'gpt-4o', 'anthropic' => 'claude-sonnet-5-5', 'gemini' => 'gemini-3-pro', 'ollama' => 'm'][$provider]);
}

it('sends one answer for each call, and changes no stored row', function (string $provider, ?string $earlier, array $parts, array $paid, ?string $said, string $wire): void {
    settledUse($provider);
    $earlier === null || settledEarlier("{$provider}, {$earlier}");
    $recorded = null;
    foreach ($parts as $part) {
        $answer = settledPart($part) ?? $recorded;
        $recorded = str_starts_with((string) $answer, '+') ? $recorded.substr((string) $answer, 1) : $answer;
    }
    $before = settledRows();
    $sent = [];
    foreach (['next', 'again'] as $prompt) {
        $count = count($this->requests);
        try {
            settledSession()->send($prompt);
            $sent[] = settledWire($this->requests[$count]);
        } catch (Throwable $failure) {
            $sent[] = 'not sent: '.($failure instanceof HasErrorCode ? $failure->code() : $failure::class);
        }
    }

    expect($sent)->toBe([$wire, $wire])
        ->and($this->ran)->toBe($paid)
        ->and($recorded)->toBe($said)
        ->and(array_slice(settledRows(), 0, count($before)))->toBe($before);
})->with([
    // A call a person refused, and a result the application stored after it.
    'openai, asked, no' => ['openai', null, ['asked', 'no'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, no without a reason' => ['openai', null, ['asked', 'no without a reason'], [], null,
        'call_1 pay ALICE | call_1: User denied tool execution'],
    'openai, asked, no, message' => ['openai', null, ['asked', 'no', 'message'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, no without a reason, message' => ['openai', null, ['asked', 'no without a reason', 'message'], [], null,
        'call_1 pay ALICE | call_1: User denied tool execution'],
    'openai, asked, no, message, result' => ['openai', null, ['asked', 'no', 'message', 'result'], [], 'stored',
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, no' => ['openai', null, ['asked', 'yes', 'no'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, no, message' => ['openai', null, ['asked', 'yes', 'no', 'message'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, no, message, result' => ['openai', null, ['asked', 'yes', 'no', 'message', 'result'], [], 'stored',
        'call_1 pay ALICE | call_1: Not today.'],
    'stored by 0.26.11: openai, asked, then yes, no, message' => ['openai', 'asked', ['yes', 'no', 'message'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'stored by 0.26.11: openai, asked, then yes, no, message, result' => ['openai', 'asked', ['yes', 'no', 'message', 'result'], [], 'stored',
        'call_1 pay ALICE | call_1: Not today.'],
    'stored by 0.26.11: openai, asked, no, later step' => ['openai', 'asked, no, later step', [], [], null,
        'call_1 pay ALICE | call_1: Not today. | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, no, later step, the text for a replaced step, result' => ['openai', 'asked, no, later step, the text for a replaced step, result', [], [], null,
        'call_1 pay ALICE | call_1: Not today. | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, later step, no by decide, no by record, result' => ['openai', 'asked, later step, no by decide, no by record, result', [], [], null,
        'call_1 pay ALICE | call_1: Not today. | call_9 look x | call_9: LOOKED'],
    // The refusal of 0.26.11 itself is no person's.
    'stored by 0.26.11: openai, asked, later step, no by decide' => ['openai', 'asked, later step, no by decide', [], [], null,
        'call_1 pay ALICE | call_1: Tool call was not run because a later step replaced it | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, later step, no by decide, result' => ['openai', 'asked, later step, no by decide, result', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    // An approval of 0.26.11, then a refusal: nothing shows whether the call started.
    'stored by 0.26.11: openai, asked, yes, no, later step' => ['openai', 'asked, yes, no, later step', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run. Not today. | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, yes, no, later step, result' => ['openai', 'asked, yes, no, later step, result', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, yes, no, message' => ['openai', 'asked, yes, no, message', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run. Not today.'],
    'stored by 0.26.11: openai, asked, yes, no, message, result' => ['openai', 'asked, yes, no, message, result', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP'],
    'stored by 0.26.11: openai, asked, yes, no' => ['openai', 'asked, yes, no', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run. Not today.'],
    'stored by 0.26.11: openai, asked, yes, no without a reason' => ['openai', 'asked, yes, no without a reason', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'stored by 0.26.11: openai, asked, yes, no, result' => ['openai', 'asked, yes, no, result', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP'],
    'stored by 0.26.11: openai, asked, yes, then no by decide' => ['openai', 'asked, yes', ['no by decide'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run. Not today.'],
    // A call that ran, and a result the application stored later.
    'stored by 0.26.11: openai, asked, approved and ran, result' => ['openai', 'asked, approved and ran, result', [], [], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'stored by 0.26.11: openai, asked, approved and ran, result with other arguments' => ['openai', 'asked, approved and ran, result with other arguments', [], [], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'stored by 0.26.11: anthropic, asked, approved and ran, result' => ['anthropic', 'asked, approved and ran, result', [], [], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'stored by 0.26.11: anthropic, asked, approved and ran, result with other arguments' => ['anthropic', 'asked, approved and ran, result with other arguments', [], [], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'stored by 0.26.11: gemini, asked, approved and ran, result' => ['gemini', 'asked, approved and ran, result', [], [], null,
        'pay ALICE | pay: PAID ALICE'],
    'stored by 0.26.11: gemini, asked, approved and ran, result with other arguments' => ['gemini', 'asked, approved and ran, result with other arguments', [], [], null,
        'pay ALICE | pay: PAID ALICE'],
    'stored by 0.26.11: openai, asked, approved and ran, later step, result with other arguments' => ['openai', 'asked, approved and ran, later step, result with other arguments', [], [], null,
        'call_1 pay ALICE | call_1: PAID ALICE | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: gemini, asked, approved and ran, later step, result' => ['gemini', 'asked, approved and ran, later step, result', [], [], null,
        'pay ALICE | pay: PAID ALICE | look x | look: LOOKED'],
    'stored by 0.26.11: gemini, asked, approved and ran, later step, result with other arguments' => ['gemini', 'asked, approved and ran, later step, result with other arguments', [], [], null,
        'pay ALICE | pay: PAID ALICE | look x | look: LOOKED'],
    'openai, asked, approved and ran, result' => ['openai', null, ['asked', 'approved and ran', 'result'], ['ALICE'], 'duplicate_tool_call_id',
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'gemini, asked, approved and ran, result' => ['gemini', null, ['asked', 'approved and ran', 'result'], ['ALICE'], 'duplicate_tool_call_id',
        'pay ALICE | pay: PAID ALICE'],
    // A call that started, a later step, and the application's result.
    'openai, asked, yes, started, later step, result with other arguments' => ['openai', null, ['asked', 'yes', 'started', 'later step', 'result with other arguments'], [], 'stored',
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, yes, started, later step, result with other arguments' => ['openai', 'asked, yes, started, later step, result with other arguments', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'gemini, asked, yes, started, later step, result with other arguments' => ['gemini', null, ['asked', 'yes', 'started', 'later step', 'result with other arguments'], [], 'stored',
        'pay ALICE | pay: FROM THE APP | look x | look: LOOKED'],
    'stored by 0.26.11: gemini, asked, yes, started, later step, result with other arguments' => ['gemini', 'asked, yes, started, later step, result with other arguments', [], [], null,
        'pay ALICE | pay: FROM THE APP | look x | look: LOOKED'],
    'stored by 0.26.11: openai, nobody was asked, a turn, later step, result' => ['openai', 'nobody was asked, a turn, later step, result', [], [], null,
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    // A result under an id no call has, on a format that pairs results by tool name.
    'gemini, asked, yes, result' => ['gemini', null, ['asked', 'yes', 'result'], [], 'stored',
        'pay ALICE | pay: FROM THE APP'],
    'gemini, asked, yes, result under another id' => ['gemini', null, ['asked', 'yes', 'result under another id'], [], 'stored',
        'pay ALICE | pay: FROM THE APP'],
    'gemini, asked, yes, result under an empty id' => ['gemini', null, ['asked', 'yes', 'result under an empty id'], [], 'stored',
        'pay ALICE | pay: FROM THE APP'],
    'gemini, asked, yes, result under another id, result under a second other id' => ['gemini', null, ['asked', 'yes', 'result under another id', 'result under a second other id'], [], 'unresolved_tool_result',
        'pay ALICE | pay: FROM THE APP'],
    'gemini, asked, yes, two results under other ids at a time, what is stored' => ['gemini', null, ['asked', 'yes', 'two results under other ids at a time', 'what is stored'], ['ALICE'], 'unresolved_tool_result, stored: nothing',
        'pay ALICE | pay: PAID ALICE'],
    'gemini, asked, yes, two results with the same arguments under other ids at a time, what is stored' => ['gemini', null, ['asked', 'yes', 'two results with the same arguments under other ids at a time', 'what is stored'], ['ALICE'], 'unresolved_tool_result, stored: nothing',
        'pay ALICE | pay: PAID ALICE'],
    'gemini, asked, yes, its own result and one under another id at a time, what is stored' => ['gemini', null, ['asked', 'yes', 'its own result and one under another id at a time', 'what is stored'], ['ALICE'], 'unresolved_tool_result, stored: nothing',
        'pay ALICE | pay: PAID ALICE'],
    'gemini, asked, yes, two results under other ids at a time and a note, what is stored' => ['gemini', null, ['asked', 'yes', 'two results under other ids at a time and a note', 'what is stored'], ['ALICE'], 'unresolved_tool_result, stored: nothing',
        'pay ALICE | pay: PAID ALICE'],
    'gemini, two calls approved, two results under other ids at a time, what is stored' => ['gemini', null, ['two calls approved', 'two results under other ids at a time', 'what is stored'], ['ALICE', 'BOB'], 'unresolved_tool_result, stored: nothing',
        'pay ALICE | pay BOB | pay: PAID ALICE | pay: PAID BOB'],
    'gemini, asked, result under another id' => ['gemini', null, ['asked', 'result under another id'], [], 'approval_pending',
        'pay ALICE | pay: No approval response provided'],
    'gemini, asked, no, result under another id' => ['gemini', null, ['asked', 'no', 'result under another id'], [], 'unresolved_tool_result',
        'pay ALICE | pay: Not today.'],
    'gemini, asked, no, message, result under another id' => ['gemini', null, ['asked', 'no', 'message', 'result under another id'], [], 'unresolved_tool_result',
        'pay ALICE | pay: Not today.'],
    'gemini, two calls approved, result under another id' => ['gemini', null, ['two calls approved', 'result under another id'], ['ALICE', 'BOB'], 'unresolved_tool_result',
        'pay ALICE | pay BOB | pay: PAID ALICE | pay: PAID BOB'],
    'gemini, two calls approved, result under the id of the other call' => ['gemini', null, ['two calls approved', 'result under the id of the other call'], ['ALICE'], 'stored',
        'pay ALICE | pay BOB | pay: FROM THE APP | pay: PAID ALICE'],
    'stored by 0.26.11: gemini, asked, yes, result under another id' => ['gemini', 'asked, yes, result under another id', [], [], null,
        'pay ALICE | pay: Tool call has no stored result, it may have run'],
    'stored by 0.26.11: ollama, asked, yes, result' => ['ollama', 'asked, yes, result', [], [], null,
        'pay ALICE | pay: FROM THE APP'],
    'stored by 0.26.11: ollama, asked, result, then yes by decide' => ['ollama', 'asked, result', ['yes by decide'], [], null,
        'pay ALICE | pay: FROM THE APP'],
    'stored by 0.26.11: gemini, asked for two, yes to both by decide, result' => ['gemini', 'asked for two, yes to both by decide, result', [], [], null,
        'pay ALICE | pay BOB | pay: FROM THE APP | pay: Tool call was not run because another call in this step has the same id'],
    // A row for the call that is there and cannot be read.
    'openai, asked, yes, a start with a text for its entry' => ['openai', null, ['asked', 'yes', 'a start with a text for its entry'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a start without its position' => ['openai', null, ['asked', 'yes', 'a start without its position'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a start with a text for its position' => ['openai', null, ['asked', 'yes', 'a start with a text for its position'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a start with another call id' => ['openai', null, ['asked', 'yes', 'a start with another call id'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a start without its list of results' => ['openai', null, ['asked', 'yes', 'a start without its list of results'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a no on a result row' => ['openai', null, ['asked', 'yes', 'a no on a result row'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, a no on a system row' => ['openai', null, ['asked', 'yes', 'a no on a system row'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, a no under the id of the call' => ['openai', null, ['asked', 'yes', 'a no under the id of the call'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, a stored result with a text for the list' => ['openai', null, ['asked', 'yes', 'a stored result with a text for the list'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a stored result without its ids' => ['openai', null, ['asked', 'yes', 'a stored result without its ids'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, yes, a stored result without its tool name' => ['openai', null, ['asked', 'yes', 'a stored result without its tool name'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    // "Anything that cannot be stored or rebuilt faithfully throws
    // `UnmappableContent`". It has no code, so its class is named here.
    'openai, asked, yes, a start of an unknown type' => ['openai', null, ['asked', 'yes', 'a start of an unknown type'], [], null,
        'not sent: Prism\Harness\Exceptions\UnmappableContent'],
    'openai, asked, yes, a stored result of an unknown type' => ['openai', null, ['asked', 'yes', 'a stored result of an unknown type'], [], null,
        'not sent: Prism\Harness\Exceptions\UnmappableContent'],
    'openai, asked for two, yes to both, a result beside one without its ids' => ['openai', null, ['asked for two', 'yes to both', 'a result beside one without its ids'], [], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: FROM THE APP | call_2: Tool call has no stored result, it may have run'],
    'openai, asked for two, yes to both, a result of the harness beside one without its ids' => ['openai', null, ['asked for two', 'yes to both', 'a result of the harness beside one without its ids'], [], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: FROM THE APP | call_2: Tool call has no stored result, it may have run'],
    'openai, asked for two, yes to both, a result beside one without its tool name' => ['openai', null, ['asked for two', 'yes to both', 'a result beside one without its tool name'], [], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: FROM THE APP | call_2: Tool call has no stored result, it may have run'],
    'openai, asked for two, a result beside one without its ids and a yes to both' => ['openai', null, ['asked for two', 'a result beside one without its ids and a yes to both'], [], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: FROM THE APP | call_2: Tool call has no stored result, it may have run'],
    'openai, asked, a result without its ids and a yes' => ['openai', null, ['asked', 'a result without its ids and a yes'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked, a result of the harness without its ids and a yes' => ['openai', null, ['asked', 'a result of the harness without its ids and a yes'], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run'],
    'openai, asked for two, yes to both, a result beside a second one for its call without its tool name' => ['openai', null, ['asked for two', 'yes to both', 'a result beside a second one for its call without its tool name'], ['BOB'], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: FROM THE APP | call_2: PAID BOB'],
    'openai, asked for two, yes to both, a stored result without its tool name' => ['openai', null, ['asked for two', 'yes to both', 'a stored result without its tool name'], ['BOB'], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: Tool call has no stored result, it may have run | call_2: PAID BOB'],
    'openai, asked, a result without its ids and a no' => ['openai', null, ['asked', 'a result without its ids and a no'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    // A no under the id of a call: it stops the call, unless an earlier step asked under that id.
    'gemini, turn 1 with the call id, turn 2, yes to turn 2, no for the call id' => ['gemini', null, ['turn 1 with the call id', 'turn 2', 'yes to turn 2', 'no for the call id'], ['BOB'], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with the call id, turn 2, no for the call id, yes to turn 2' => ['gemini', null, ['turn 1 with the call id', 'turn 2', 'no for the call id', 'yes to turn 2'], ['BOB'], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with the call id, turn 2, yes to turn 2, no for the call id by record' => ['gemini', null, ['turn 1 with the call id', 'turn 2', 'yes to turn 2', 'no for the call id by record'], ['BOB'], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with the call id unanswered, turn 2, yes to turn 2, no for the call id' => ['gemini', null, ['turn 1 with the call id unanswered', 'turn 2', 'yes to turn 2', 'no for the call id'], ['BOB'], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with the call id, turn 2 with two calls, yes to both calls of turn 2, no for the call id while the first call runs' => ['gemini', null, ['turn 1 with the call id', 'turn 2 with two calls', 'yes to both calls of turn 2', 'no for the call id while the first call runs'], ['CAROL', 'BOB'], null,
        'pay ALICE | pay: FROM THE APP | pay CAROL | pay BOB | pay: PAID BOB | pay: PAID CAROL'],
    'gemini, turn 1 with its own id, turn 2, yes to turn 2, no for the call id' => ['gemini', null, ['turn 1 with its own id', 'turn 2', 'yes to turn 2', 'no for the call id'], [], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: Not today.'],
    'gemini, turn 1 with its own id, turn 2 with two calls, yes to both calls of turn 2, no for the call id while the first call runs' => ['gemini', null, ['turn 1 with its own id', 'turn 2 with two calls', 'yes to both calls of turn 2', 'no for the call id while the first call runs'], ['CAROL'], null,
        'pay ALICE | pay: FROM THE APP | pay CAROL | pay BOB | pay: Not today. | pay: PAID CAROL'],
    'stored by 0.26.11: gemini, turn 1 with the call id, turn 2, yes to turn 2, no for the call id' => ['gemini', 'turn 1 with the call id, turn 2, yes to turn 2, no for the call id', [], [], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: Tool call has no stored result, it may have run'],
    // The harness hands on one text for such a call, and core sends it.
    'openai, asked, no, later step, result, what is handed on' => ['openai', null, ['asked', 'no', 'later step', 'result', 'what is handed on'], [], 'stored, handed on: Not today.',
        'call_1 pay ALICE | call_1: Not today. | call_9 look x | call_9: LOOKED'],
    'anthropic, asked, no, later step, result, what is handed on' => ['anthropic', null, ['asked', 'no', 'later step', 'result', 'what is handed on'], [], 'stored, handed on: Not today.',
        'call_1 pay ALICE | call_1: Not today. | call_9 look x | call_9: LOOKED'],
    'gemini, asked, no, later step, result, what is handed on' => ['gemini', null, ['asked', 'no', 'later step', 'result', 'what is handed on'], [], 'stored, handed on: Not today.',
        'pay ALICE | pay: Not today. | look x | look: LOOKED'],
    'ollama, asked, no, later step, result, what is handed on' => ['ollama', null, ['asked', 'no', 'later step', 'result', 'what is handed on'], [], 'stored, handed on: Not today.',
        'pay ALICE | pay: Not today. | look x | look: LOOKED'],
    'openai, asked, yes, started, no, later step, result with other arguments, what is handed on' => ['openai', null, ['asked', 'yes', 'started', 'no', 'later step', 'result with other arguments', 'what is handed on'], [], 'stored, handed on: FROM THE APP',
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, yes, started, no, later step, result with other arguments, then what is handed on' => ['openai', 'asked, yes, started, no, later step, result with other arguments', ['what is handed on'], [], ', handed on: FROM THE APP',
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'openai, asked, yes, started, later step, result with other arguments, what is handed on' => ['openai', null, ['asked', 'yes', 'started', 'later step', 'result with other arguments', 'what is handed on'], [], 'stored, handed on: FROM THE APP',
        'call_1 pay ALICE | call_1: FROM THE APP | call_9 look x | call_9: LOOKED'],
    'gemini, asked, yes, started, no, later step, result with other arguments, what is handed on' => ['gemini', null, ['asked', 'yes', 'started', 'no', 'later step', 'result with other arguments', 'what is handed on'], [], 'stored, handed on: FROM THE APP',
        'pay ALICE | pay: FROM THE APP | look x | look: LOOKED'],
    'stored by 0.26.11: gemini, asked, yes, started, no, later step, result with other arguments, then what is handed on' => ['gemini', 'asked, yes, started, no, later step, result with other arguments', ['what is handed on'], [], ', handed on: FROM THE APP',
        'pay ALICE | pay: FROM THE APP | look x | look: LOOKED'],
    'gemini, asked, yes, started, later step, result with other arguments, what is handed on' => ['gemini', null, ['asked', 'yes', 'started', 'later step', 'result with other arguments', 'what is handed on'], [], 'stored, handed on: FROM THE APP',
        'pay ALICE | pay: FROM THE APP | look x | look: LOOKED'],
    // A no whose id names no question stops every call that waits.
    // "A denial whose id differs from that of a question only by spaces,
    // invisible characters or case is stored, and the calls do not run." Given
    // before the yes, the model reads its reason.
    'openai, asked, no with a space after its id, yes' => ['openai', null, ['asked', 'no with a space after its id', 'yes'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, no with a space after its id' => ['openai', null, ['asked', 'yes', 'no with a space after its id'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, yes, no with its id in other case' => ['openai', null, ['asked', 'yes', 'no with its id in other case'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, yes, no with an invisible character after its id' => ['openai', null, ['asked', 'yes', 'no with an invisible character after its id'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, yes, no with a cut-off id' => ['openai', null, ['asked', 'yes', 'no with a cut-off id'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, yes, no under an unknown id' => ['openai', null, ['asked', 'yes', 'no under an unknown id'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, yes, no with a space after its id, no' => ['openai', null, ['asked', 'yes', 'no with a space after its id', 'no'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, a list with a no for another thread and a yes' => ['openai', null, ['asked', 'a list with a no for another thread and a yes'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked for two, yes to both, no under an unknown id' => ['openai', null, ['asked for two', 'yes to both', 'no under an unknown id'], [], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: Not approved: the stored answer was not a clear yes. | call_2: Not approved: the stored answer was not a clear yes.'],
    'openai, asked for two, yes to both, no with a space for the second while the first runs' => ['openai', null, ['asked for two', 'yes to both', 'no with a space for the second while the first runs'], ['ALICE'], null,
        'call_1 pay ALICE | call_2 pay BOB | call_1: PAID ALICE | call_2: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, an answer row with a yes and a no one list too deep' => ['openai', null, ['asked', 'an answer row with a yes and a no one list too deep'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, a second question about a call nobody made, yes, no to the second question' => ['openai', null, ['asked', 'a second question about a call nobody made', 'yes', 'no to the second question'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, a second question about a call nobody made, no to the second question, yes' => ['openai', null, ['asked', 'a second question about a call nobody made', 'no to the second question', 'yes'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    'openai, asked, a second question about a call nobody made, yes' => ['openai', null, ['asked', 'a second question about a call nobody made', 'yes'], [], null,
        'call_1 pay ALICE | call_1: Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.'],
    'openai, asked, a second question one list too deep, an answer row with a yes and a no to the second question' => ['openai', null, ['asked', 'a second question one list too deep', 'an answer row with a yes and a no to the second question'], [], null,
        'call_1 pay ALICE | call_1: Not approved: the stored answer was not a clear yes.'],
    // A field of the application's own that is called approved is no answer; one beside an approval id field is.
    'openai, asked, yes, a field approved without an id on a system row' => ['openai', null, ['asked', 'yes', 'a field approved without an id on a system row'], ['ALICE'], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'openai, asked, yes, a no without a value for its id on a system row' => ['openai', null, ['asked', 'yes', 'a no without a value for its id on a system row'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'openai, asked, yes, a field approved without an id on a result row' => ['openai', null, ['asked', 'yes', 'a field approved without an id on a result row'], ['ALICE'], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'openai, asked, yes, a no without a value for its id on a result row' => ['openai', null, ['asked', 'yes', 'a no without a value for its id on a result row'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    // A no under an id asked or answered under before the step stops nothing, unless a call of the step has that id.
    'gemini, turn 1 with its own id unanswered, turn 2, yes to turn 2, no to turn 1' => ['gemini', null, ['turn 1 with its own id unanswered', 'turn 2', 'yes to turn 2', 'no to turn 1'], ['BOB'], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with its own id, the application cuts turn 1 but for its answer, turn 2, yes to turn 2, no to turn 1' => ['gemini', null, ['turn 1 with its own id', 'the application cuts turn 1 but for its answer', 'turn 2', 'yes to turn 2', 'no to turn 1'], ['BOB'], null,
        'pay BOB | pay: PAID BOB'],
    'gemini, turn 1 with the call id, the application cuts turn 1 but for its answer, turn 2, yes to turn 2, no for the call id' => ['gemini', null, ['turn 1 with the call id', 'the application cuts turn 1 but for its answer', 'turn 2', 'yes to turn 2', 'no for the call id'], [], null,
        'pay BOB | pay: Not today.'],
    'gemini, turn 1 with its own id, no to turn 2 before its question, turn 2, yes to turn 2' => ['gemini', null, ['turn 1 with its own id', 'no to turn 2 before its question', 'turn 2', 'yes to turn 2'], [], null,
        'pay ALICE | pay: FROM THE APP | pay BOB | pay: Not today.'],
    // record() refuses such a no while the newest step waits, and stores nothing of that call.
    'openai, asked, a yes and a no under an unknown id by record, what is stored' => ['openai', null, ['asked', 'a yes and a no under an unknown id by record', 'what is stored'], [], 'approval_not_pending, stored: nothing',
        'call_1 pay ALICE | call_1: No approval response provided'],
    'openai, asked, a yes and a no under an unknown id by record, yes' => ['openai', null, ['asked', 'a yes and a no under an unknown id by record', 'yes'], ['ALICE'], 'approval_not_pending',
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'openai, asked, a list with a no for another thread and a yes by record' => ['openai', null, ['asked', 'a list with a no for another thread and a yes by record'], [], 'approval_not_pending',
        'call_1 pay ALICE | call_1: No approval response provided'],
    'gemini, turn 1 with its own id unanswered, turn 2 with a no before its question, yes to turn 2' => ['gemini', null, ['turn 1 with its own id unanswered', 'turn 2 with a no before its question', 'yes to turn 2'], [], null,
        'pay ALICE | pay: Not approved: the stored answer was not a clear yes. | pay BOB | pay: Not today.'],
    'gemini, turn 1 with its own id unanswered, no to turn 2 by record, turn 2 with a no before its question, yes to turn 2' => ['gemini', null, ['turn 1 with its own id unanswered', 'no to turn 2 by record', 'turn 2 with a no before its question', 'yes to turn 2'], [], 'approval_not_pending',
        'pay ALICE | pay: Not approved: the stored answer was not a clear yes. | pay BOB | pay: Not today.'],
    // A no after a text that says the call did not run is what the model reads.
    'openai, asked, a turn, no by record' => ['openai', null, ['asked', 'a turn', 'no by record'], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    'stored by 0.26.11: openai, asked, a turn, no by record' => ['openai', 'asked, a turn, no by record', [], [], null,
        'call_1 pay ALICE | call_1: Not today.'],
    // A yes 0.26.11 stored, and its text that a later step replaced the call: it may have run.
    'stored by 0.26.11: openai, asked, yes, later step' => ['openai', 'asked, yes, later step', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run | call_9 look x | call_9: LOOKED'],
    'stored by 0.26.11: openai, asked, yes, later step, no by record' => ['openai', 'asked, yes, later step, no by record', [], [], null,
        'call_1 pay ALICE | call_1: Tool call has no stored result, it may have run. Not today. | call_9 look x | call_9: LOOKED'],
    'openai, asked, yes, later step' => ['openai', null, ['asked', 'yes', 'later step'], [], null,
        'call_1 pay ALICE | call_1: Tool call was not run because a later step replaced it | call_9 look x | call_9: LOOKED'],
    // A result for a refused call never takes the place of what the next step's call with its id gave.
    'stored by 0.26.11: gemini, turn 1 with its own id unanswered, no to turn 1, turn 2, turn 2 approved and ran, result' => ['gemini', 'turn 1 with its own id unanswered, no to turn 1, turn 2, turn 2 approved and ran, result', [], [], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    'stored by 0.26.11: gemini, turn 1 with its own id unanswered, turn 2, turn 2 approved and ran, result, no to turn 1' => ['gemini', 'turn 1 with its own id unanswered, turn 2, turn 2 approved and ran, result, no to turn 1', [], [], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    'stored by 0.26.11: gemini, turn 1 with its own id unanswered, no to turn 1, turn 2, turn 2 approved and ran, result under an empty id' => ['gemini', 'turn 1 with its own id unanswered, no to turn 1, turn 2, turn 2 approved and ran, result under an empty id', [], [], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    'stored by 0.26.11: gemini, turn 1 with its own id unanswered, turn 2, turn 2 approved and ran, result under an empty id, no to turn 1' => ['gemini', 'turn 1 with its own id unanswered, turn 2, turn 2 approved and ran, result under an empty id, no to turn 1', [], [], null,
        'pay ALICE | pay: Not today. | pay BOB | pay: PAID BOB'],
    // An approved call with nothing else stored runs.
    'openai, asked, yes' => ['openai', null, ['asked', 'yes'], ['ALICE'], null,
        'call_1 pay ALICE | call_1: PAID ALICE'],
    'gemini, asked, yes' => ['gemini', null, ['asked', 'yes'], ['ALICE'], null,
        'pay ALICE | pay: PAID ALICE'],
]);
