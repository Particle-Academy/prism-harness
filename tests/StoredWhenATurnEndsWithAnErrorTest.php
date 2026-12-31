<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\StartedToolCalls;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A turn that ends with an error after one of its tools was started is
// stored, so that the next turn tells the model what ran instead of running it
// again. Judged by the tools' own record, the stored rows and what the next
// request holds.

const ENDED_NOT_STARTED = 'Not run: this run was stopped before this call was started. Call the tool again if it is still needed.';

const ENDED_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

const ENDED_NOT_SHOWN = 'The tool ran, but its result could not be written as JSON, so it is not shown. Running it again may repeat what it did.';

const ENDED_STARTED = 'These tool calls of this turn were started before the error: ';

/** A handler that can be sent to another process: it captures nothing, and belongs to no test. */
function endedWide(): Closure
{
    return static function (string $at): string {
        test()->ran = [...test()->ran, 'wide:'.$at];
        (test()->inside)();

        return 'WIDE '.$at;
    };
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    $mode = [...config('prism-harness.agent.modes.chat'), 'max_steps' => 9, 'tools' => ['look', 'pay', 'crash', 'garble', 'wide', 'widecrash', 'nest'], 'requires_approval' => ['pay']];
    config()->set('prism-harness.agent.modes', ['chat' => $mode, 'asking' => [...$mode, 'requires_approval' => $mode['tools']]]);
    app()->forgetInstance(AgentRuntime::class);

    $this->ran = [];
    $this->sent = [];
    // The replies to come: a list of blocks or items, or a status. A plain
    // text follows the last one.
    $this->replies = [];
    // Runs inside every tool but `nest`, once it is on record.
    $this->inside = static fn () => null;
    $test = $this;
    $tool = static fn (string $name, Closure $does): Tool => (new Tool)->as($name)->for('A tool.')->withStringParameter('at', 'Where')
        ->withoutErrorHandling()->using(function (string $at) use ($test, $name, $does): string {
            $test->ran[] = $name.':'.$at;
            ($test->inside)();

            return $does($at);
        });
    $crash = static fn (string $at): string => throw new DomainException('secret-of-the-tool');
    app(ToolRegistry::class)->registerMany([
        $tool('look', static fn (string $at): string => 'SEEN '.$at),
        $tool('pay', static fn (string $at): string => 'PAID '.$at),
        $tool('crash', $crash),
        $tool('garble', static fn (string $at): string => "\xB1\x31"),
        (new Tool)->as('wide')->for('A tool.')->withStringParameter('at', 'Where')->withoutErrorHandling()->using(endedWide())->concurrent(),
        $tool('widecrash', $crash)->concurrent(),
        (new Tool)->as('nest')->for('Takes a turn of its own.')->withStringParameter('at', 'Where')
            ->using(static fn (string $at): string => app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session($at)->send('inner')->text()),
    ]);
    Http::fake(function (Request $request) use ($test) {
        $test->sent[] = $body = json_decode((string) $request->body(), true);
        $reply = array_shift($test->replies) ?? endedText();
        if ($reply instanceof Throwable) {
            throw $reply;
        }
        if (is_int($reply)) {
            return Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'no']], $reply);
        }
        if (config('prism-harness.agent.provider') === 'openai') {
            return Http::response(config('prism.providers.openai.api_format') === 'responses' ? endedResponsesReply($reply) : endedChatReply($reply));
        }

        return ($body['stream'] ?? false) === true
            ? Http::response(endedAnthropicStream($reply), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => $reply,
                'stop_reason' => endedStop($reply), 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
});

/** A closing text that is a document too, for either provider. @return list<array<string, mixed>> */
function endedText(): array
{
    $text = '{"answer":"done"}';

    return config('prism-harness.agent.provider') === 'anthropic' ? [['type' => 'text', 'text' => $text]]
        : [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]];
}

/** Content core takes and the harness refuses to store: only a user's turn can hold it. */
function endedUnsendable(): array
{
    return ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']];
}

/** An Anthropic call. */
function endedCall(string $id, string $tool, string $at): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => $tool, 'input' => ['at' => $at]];
}

/** @param list<array<string, mixed>> $blocks */
function endedStop(array $blocks): string
{
    return in_array('tool_use', array_column($blocks, 'type'), true) ? 'tool_use' : 'end_turn';
}

/** @param list<array<string, mixed>> $blocks */
function endedAnthropicStream(array $blocks): string
{
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]];
    foreach ($blocks as $index => $block) {
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => match ($block['type']) {
            'tool_use' => [...$block, 'input' => new stdClass],
            'text' => ['type' => 'text', 'text' => ''],
            default => $block,
        }];
        if ($block['type'] === 'tool_use') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]];
        }
        if ($block['type'] === 'text') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]];
        }
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }
    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => endedStop($blocks), 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

/** @param list<array<string, mixed>> $items */
function endedResponsesReply(array $items): array
{
    return ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
}

/** The same items as a Chat Completions reply. @param list<array<string, mixed>> $items */
function endedChatReply(array $items): array
{
    $calls = array_values(array_map(static fn (array $item): array => ['id' => $item['call_id'], 'type' => 'function', 'function' => ['name' => $item['name'], 'arguments' => $item['arguments']]],
        array_filter($items, static fn (array $item): bool => $item['type'] === 'function_call')));

    return ['id' => 'chatcmpl_1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'gpt-4o',
        'choices' => [['index' => 0, 'finish_reason' => $calls === [] ? 'stop' : 'tool_calls', 'message' => ['role' => 'assistant', 'content' => $calls === [] ? 'done' : null, ...($calls === [] ? [] : ['tool_calls' => $calls])]]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

/** A Responses function call item; without a call id when that is null. */
function endedItem(string $id, ?string $callId, string $tool, string $at): array
{
    return ['id' => $id, 'type' => 'function_call', 'status' => 'completed', 'name' => $tool, 'arguments' => json_encode(['at' => $at]), ...($callId === null ? [] : ['call_id' => $callId])];
}

/** A Responses item the harness refuses to store: the client would run it. */
function endedComputerCall(): array
{
    return ['id' => 'cu_1', 'type' => 'computer_call', 'status' => 'completed', 'call_id' => 'call_cu', 'action' => ['type' => 'click', 'x' => 1, 'y' => 1], 'pending_safety_checks' => []];
}

/** The session as another request would have it. */
function endedSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Takes one turn in the form the row names. @return ?Throwable what the application gets */
function endedTurn(string $form, string $prompt): ?Throwable
{
    $run = match (true) {
        str_ends_with($form, 'capped') => RunContext::root('ended', new RunBudget(9, 1000.0, null, 100), ['anthropic' => ['claude-sonnet-5-5' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 300]]]),
        str_ends_with($form, 'of a run') => RunContext::root('ended', new RunBudget(9)),
        default => null,
    };
    try {
        match (true) {
            str_starts_with($form, 'sendStructured') => endedSession()->sendStructured($prompt, new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer']), context: $run),
            str_starts_with($form, 'stream') => iterator_to_array(endedSession()->stream($prompt, context: $run), false),
            default => endedSession()->send($prompt, context: $run),
        };
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

/** The code of an error, its class when it has none, or null. */
function endedCode(?Throwable $error): ?string
{
    return $error instanceof HasErrorCode ? $error->code() : ($error === null ? null : $error::class);
}

/** @return list<array<string, mixed>> the stored payloads with their type, oldest first */
function endedRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()
        ->map(static fn (object $row): array => ['row' => $row->type, ...json_decode((string) $row->payload, true)])->all();
}

/** @return list<mixed> the provider content each stored step was stored without; null for a step that kept all of it */
function endedLeftOut(): array
{
    return array_values(array_map(static fn (array $row): mixed => $row['additional_content']['harness_left_out'] ?? null,
        array_filter(endedRows(), static fn (array $row): bool => $row['row'] === 'assistant')));
}

/**
 * The next turn, which has to work: what it tells the model of each call, by
 * the id the call is answered under, in the order of the ids. Each call is
 * sent once, with one result.
 *
 * @return array<string, string>
 */
function endedTold(): array
{
    $before = count(test()->sent);
    endedSession()->send('again');
    $sent = test()->sent;
    expect(count($sent))->toBe($before + 1);
    $body = end($sent);
    expect(json_encode($body))->not->toContain('harness_left_out')->not->toContain('secret-of-the-tool');
    $calls = $results = [];
    if (isset($body['input'])) {
        foreach ($body['input'] as $item) {
            $calls = ($item['type'] ?? null) === 'function_call' ? [...$calls, $item['call_id']] : $calls;
            $results = ($item['type'] ?? null) === 'function_call_output' ? [...$results, [$item['call_id'], $item['output']]] : $results;
        }
    } else {
        foreach ($body['messages'] as $message) {
            $calls = [...$calls, ...array_column($message['tool_calls'] ?? [], 'id')];
            $results = $message['role'] === 'tool' ? [...$results, [$message['tool_call_id'], $message['content']]] : $results;
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                $calls = $block['type'] === 'tool_use' ? [...$calls, $block['id']] : $calls;
                $results = $block['type'] === 'tool_result' ? [...$results, [$block['tool_use_id'], $block['content']]] : $results;
            }
        }
    }
    $told = array_column($results, 1, 0);
    ksort($told);
    sort($calls);
    expect($results)->toHaveCount(count($calls))->and(array_keys($told))->toBe($calls);

    return $told;
}

dataset('ended forms', ['send', 'send, capped', 'send of a run', 'sendStructured', 'sendStructured, capped', 'stream', 'stream, capped']);

it('stores every step of a turn whose second step cannot be sent back, that one without its provider content', function (string $form): void {
    $this->replies = [
        [['type' => 'text', 'text' => 'First.'], endedCall('toolu_1', 'look', 'Paris')],
        [['type' => 'text', 'text' => 'Then.'], endedUnsendable(), endedCall('toolu_2', 'look', 'Bern')],
    ];

    expect(endedCode(endedTurn($form, 'go')))->toBe('unreplayable_stored_content')
        ->and($this->ran)->toBe(['look:Paris', 'look:Bern'])
        ->and(array_slice(endedLeftOut(), 0, 2))->toBe([null, ['content_blocks']])
        ->and(endedRows()[1]['additional_content']['content_blocks'])->toHaveCount(2)
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => 'SEEN Bern'])
        ->and(json_encode(end($this->sent)))->not->toContain('example.com')
        ->and($this->ran)->toBe(['look:Paris', 'look:Bern']);
})->with('ended forms');

it('stores the steps before a closing reply that cannot be sent back', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')], [...endedText(), endedUnsendable()]];

    expect(endedCode(endedTurn($form, 'go')))->toBe('unreplayable_stored_content')
        ->and($this->ran)->toBe(['look:Paris'])
        ->and(endedLeftOut()[0])->toBeNull()
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and(json_encode(end($this->sent)))->not->toContain('example.com')
        ->and($this->ran)->toBe(['look:Paris']);
})->with('ended forms');

it('stores nothing of a refused turn that started no tool', function (string $form): void {
    $this->replies = [[...endedText(), endedUnsendable()]];

    expect(endedCode(endedTurn($form, 'go')))->toBe('unreplayable_stored_content')
        ->and(endedRows())->toBe([])
        ->and(endedTold())->toBe([])
        ->and($this->ran)->toBe([]);
})->with('ended forms');

it('stores the steps before a reply that is refused before any of its calls runs', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')], [endedCall('toolu_2', 'look', 'Bern'), endedCall('toolu_2', 'look', 'Oslo')]];

    expect(endedCode(endedTurn($form, 'go')))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(['look:Paris'])
        // A structured turn with a cost limit that ends with an error also stores a reply without text.
        ->and(array_map(static fn (array $row): string => $row['row'].(($row['row'] === 'assistant' && ($row['tool_calls'] ?? []) === []) ? ':'.($row['content'] ?? '') : ''), endedRows()))->toBe(['user', 'assistant', 'tool_result', ...($form === 'sendStructured, capped' ? ['assistant:'] : [])])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with('ended forms');

it('stores what ran, may have run and did not run when a tool ends the turn with its own error', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris'), endedCall('toolu_2', 'crash', 'Bern'), endedCall('toolu_3', 'look', 'Oslo')]];
    $error = endedTurn($form, 'go');

    expect($error)->toBeInstanceOf(DomainException::class)->and($error->getMessage())->toBe('secret-of-the-tool')
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern'])
        ->and(array_column(endedRows(), 'row'))->toBe(['user', 'assistant', 'tool_result'])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => ENDED_MAY_HAVE_RUN, 'toolu_3' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern']);
})->with('ended forms');

it('tells the model that a call waiting for a person did not run when another call ends the turn', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'pay', 'Paris'), endedCall('toolu_2', 'crash', 'Bern')]];

    expect(endedTurn($form, 'go'))->toBeInstanceOf(DomainException::class)
        ->and(json_encode(endedRows()))->not->toContain('approval_id')
        ->and(endedTold())->toBe(['toolu_1' => ENDED_NOT_STARTED, 'toolu_2' => ENDED_MAY_HAVE_RUN])
        ->and($this->ran)->toBe(['crash:Bern']);
})->with('ended forms');

it('tells the model that a call waiting for a person did not run when its step is refused', function (string $form): void {
    $this->replies = [[endedUnsendable(), endedCall('toolu_1', 'look', 'Paris'), endedCall('toolu_2', 'pay', 'Bern')]];

    expect(endedCode(endedTurn($form, 'go')))->toBe('unreplayable_stored_content')
        ->and(json_encode(endedRows()))->not->toContain('approval_id')
        ->and(endedLeftOut()[0])->toBe(['content_blocks'])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['look:Paris']);
})->with('ended forms');

it('stores a step of a structured turn in which every call waits, once an earlier step ran a tool', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')], [endedCall('toolu_2', 'pay', 'Bern')]];

    expect(endedTurn($form, 'go'))->not->toBeNull()
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['look:Paris']);
})->with(['sendStructured', 'sendStructured of a run', 'sendStructured, capped']);

it('stores the steps before a request the provider answers with an error', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')], 400];

    expect(endedTurn($form, 'go'))->not->toBeNull()
        ->and($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe(['look:Paris'])
        // A structured turn with a cost limit that ends with an error also stores a reply without text.
        ->and(array_map(static fn (array $row): string => $row['row'].(($row['row'] === 'assistant' && ($row['tool_calls'] ?? []) === []) ? ':'.($row['content'] ?? '') : ''), endedRows()))->toBe(['user', 'assistant', 'tool_result', ...($form === 'sendStructured, capped' ? ['assistant:'] : [])])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with('ended forms');

it('stores a result no request can carry as core tells it to the model', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'garble', 'Paris'), endedCall('toolu_2', 'crash', 'Bern')]];

    expect(endedTurn($form, 'go'))->toBeInstanceOf(DomainException::class)
        ->and(endedTold())->toBe(['toolu_1' => ENDED_NOT_SHOWN, 'toolu_2' => ENDED_MAY_HAVE_RUN])
        ->and($this->ran)->toBe(['garble:Paris', 'crash:Bern']);
})->with(['send', 'sendStructured', 'stream']);

it('tells the model in the same turn that a tool ran whose result no request can carry', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'garble', 'Paris')]];

    expect(endedTurn($form, 'go'))->toBeNull()
        ->and($this->sent)->toHaveCount(2)
        ->and(json_encode($this->sent[1]))->toContain(ENDED_NOT_SHOWN)
        ->and(endedTold())->toBe(['toolu_1' => ENDED_NOT_SHOWN])
        ->and($this->ran)->toBe(['garble:Paris']);
})->with('ended forms');

it('tells the model that a started call may have run, and never runs it again, in a mode that now asks a person', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'crash', 'Paris')]];
    expect(endedTurn($form, 'go'))->toBeInstanceOf(DomainException::class);
    endedSession()->usingMode('asking');

    expect(endedTold())->toBe(['toolu_1' => ENDED_MAY_HAVE_RUN])
        ->and($this->ran)->toBe(['crash:Paris'])
        ->and(json_encode(endedRows()))->not->toContain('approval_id');
})->with('ended forms');

it('tells the model that calls handed to another process may have run, and that the call after them did not', function (string $form): void {
    config()->set('concurrency.default', 'process');
    $failing = new class
    {
        public int $handed = 0;

        public function driver(?string $name = null): self
        {
            return $this;
        }

        /** @param array<array-key, Closure> $tasks */
        public function run(array $tasks): array
        {
            $this->handed += count($tasks);

            throw new RuntimeException('The process was lost.');
        }
    };
    Concurrency::swap($failing);
    $this->replies = [[endedCall('toolu_1', 'wide', 'Paris'), endedCall('toolu_2', 'wide', 'Bern'), endedCall('toolu_3', 'look', 'Oslo')]];

    expect($error = endedTurn($form, 'go'))->toBeInstanceOf(RuntimeException::class)
        ->and($failing->handed)->toBe(2)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'wide [toolu_1], wide [toolu_2].')
        ->and(endedTold())->toBe(['toolu_1' => ENDED_MAY_HAVE_RUN, 'toolu_2' => ENDED_MAY_HAVE_RUN, 'toolu_3' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe([]);
})->with(['send', 'sendStructured', 'stream']);

it('tells a concurrent call that was not started apart where the calls run in this process', function (string $form): void {
    config()->set('concurrency.default', 'sync');
    $this->replies = [[endedCall('toolu_1', 'widecrash', 'Paris'), endedCall('toolu_2', 'wide', 'Bern')]];

    expect($error = endedTurn($form, 'go'))->toBeInstanceOf(DomainException::class)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'widecrash [toolu_1].')
        ->and($this->ran)->toBe(['widecrash:Paris'])
        ->and(endedTold())->toBe(['toolu_1' => ENDED_MAY_HAVE_RUN, 'toolu_2' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['widecrash:Paris']);
})->with(['send', 'sendStructured', 'stream']);

it('keeps what an approved call did when the reply after it is refused', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'pay', 'Paris')], [endedUnsendable(), endedCall('toolu_2', 'look', 'Bern')]];
    $yes = new ToolApprovalResponse(endedSession()->send('go')->pendingApprovals()[0]->approvalId, true);
    $error = null;
    try {
        $form === 'streamDecision' ? iterator_to_array(endedSession()->streamDecision([$yes]), false) : endedSession()->decide([$yes]);
    } catch (Throwable $told) {
        $error = $told;
    }

    expect(endedCode($error))->toBe('unreplayable_stored_content')
        ->and($this->ran)->toBe(['pay:Paris', 'look:Bern'])
        ->and(endedTold())->toBe(['toolu_1' => 'PAID Paris', 'toolu_2' => 'SEEN Bern'])
        ->and($this->ran)->toBe(['pay:Paris', 'look:Bern']);
})->with(['decide', 'streamDecision']);

it('leaves out only what the provider ran itself when the reply can be sent back without it', function (): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $this->replies = [[['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []], endedItem('fc_1', 'call_1', 'look', 'Paris'), endedComputerCall()]];

    expect(endedCode(endedTurn('send', 'go')))->toBe('unreplayable_stored_content')
        ->and(endedLeftOut()[0])->toBe(['provider_tool_calls'])
        ->and(endedTold())->toBe(['call_1' => 'SEEN Paris'])
        ->and(json_encode(end($this->sent)))->toContain('rs_1')->not->toContain('computer_call')
        ->and($this->ran)->toBe(['look:Paris']);
});

it('leaves the items of a reply out too when a reasoning item would stand alone, and names a call by its item then', function (?string $callId): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $this->replies = [[endedItem('fc_1', $callId, 'look', 'Paris'), ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []], endedComputerCall()]];

    expect(endedCode(endedTurn('send', 'go')))->toBe('unreplayable_stored_content')
        ->and(endedLeftOut()[0])->toBe(['provider_tool_calls', 'output_items'])
        ->and(endedTold())->toBe([$callId ?? 'fc_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with(['a call id' => ['call_1'], 'no call id' => [null]]);

it('stores a turn a tool ended on Chat Completions the same way', function (): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $this->replies = [[endedItem('fc_1', 'call_1', 'look', 'Paris'), endedItem('fc_2', 'call_2', 'crash', 'Bern'), endedItem('fc_3', 'call_3', 'look', 'Oslo')]];

    expect(endedTurn('send', 'go'))->toBeInstanceOf(DomainException::class)
        ->and(endedTold())->toBe(['call_1' => 'SEEN Paris', 'call_2' => ENDED_MAY_HAVE_RUN, 'call_3' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern']);
});

/** Follows the failed runs. @return Closure(): list<string|null> what each event said of the started calls */
function endedFailures(): Closure
{
    $said = [];
    Event::listen(RunFailed::class, static function (RunFailed $event) use (&$said): void {
        $said[] = $event->startedToolCalls;
    });

    return static function () use (&$said): array {
        return $said;
    };
}

/** Another request took the session over: its lock is no longer this run's. */
function endedLoseTheLock(): void
{
    expect(DB::table('harness_session_state')->where('key', 'lock:'.endedSession()->key())->delete())->toBe(1);
}

it('names the calls a turn had started beside its error, in the order they were started, and nowhere else', function (string $form): void {
    $failures = endedFailures();
    $this->replies = [
        [endedCall('toolu_1', 'look', 'Paris')],
        [endedCall('toolu_2', 'pay', 'Rome'), endedCall('toolu_3', 'crash', 'Bern'), endedCall('toolu_4', 'look', 'Oslo')],
    ];
    $error = endedTurn($form, 'go');

    expect($error)->toBeInstanceOf(DomainException::class)->and($error->getMessage())->toBe('secret-of-the-tool')
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'look [toolu_1], crash [toolu_3].')
        ->and($failures())->toBe([ENDED_STARTED.'look [toolu_1], crash [toolu_3].'])
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern']);
    endedTold();

    expect(json_encode(endedRows()))->not->toContain('were started before the error')
        ->and(json_encode($this->sent))->not->toContain('were started before the error');
})->with('ended forms');

it('names no call where the turn had started none', function (string $form): void {
    $failures = endedFailures();
    $this->replies = [400];
    $error = endedTurn($form, 'go');

    expect($error)->not->toBeNull()->and(StartedToolCalls::of($error))->toBeNull()
        ->and($failures())->toBe([null])->and($this->ran)->toBe([]);
})->with('ended forms');

it('does not name a call the mode refused', function (string $form): void {
    $this->inside = static fn () => endedSession()->usingMode('asking');
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris'), endedCall('toolu_2', 'look', 'Bern')], 400];
    $error = endedTurn($form, 'go');

    expect($this->ran)->toBe(['look:Paris'])->and($this->sent)->toHaveCount(2)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'look [toolu_1].');
})->with('ended forms');

it('names an approved call the turn had started', function (string $form): void {
    $this->replies = [[endedCall('toolu_1', 'pay', 'Paris'), endedCall('toolu_2', 'pay', 'Bern')], 400];
    [$first, $second] = endedSession()->send('go')->pendingApprovals();
    $answers = [new ToolApprovalResponse($first->approvalId, true), new ToolApprovalResponse($second->approvalId, false)];
    $failures = endedFailures();
    $error = null;
    try {
        $form === 'streamDecision' ? iterator_to_array(endedSession()->streamDecision($answers), false) : endedSession()->decide($answers);
    } catch (Throwable $told) {
        $error = $told;
    }

    expect($error)->not->toBeNull()->and($this->ran)->toBe(['pay:Paris'])
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'pay [toolu_1].')
        ->and($failures())->toBe([ENDED_STARTED.'pay [toolu_1].']);
})->with(['decide', 'streamDecision']);

it('keeps the own error of a turn that had lost the session too, as the one before', function (string $form): void {
    $this->inside = endedLoseTheLock(...);
    $this->replies = [[endedCall('toolu_1', 'crash', 'Paris')]];
    $error = endedTurn($form, 'go');

    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and($error->getMessage())->toBe('session_lock_lost: the harness run no longer owns the session lock.')
        ->and($error->getPrevious())->toBeInstanceOf(DomainException::class)
        ->and($error->getPrevious()?->getMessage())->toBe('secret-of-the-tool')
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'crash [toolu_1].');
})->with('ended forms');

it('names the calls beside the error of a turn that had lost the session', function (string $form): void {
    $this->inside = endedLoseTheLock(...);
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')]];
    $error = endedTurn($form, 'go');

    expect($error)->toBeInstanceOf(SessionLockLost::class)->and($error->getPrevious())->toBeNull()
        ->and($this->sent)->toHaveCount(1)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'look [toolu_1].');
})->with('ended forms');

it('gives the application the own error of a turn whose session object holds another run by then', function (string $form): void {
    $failures = endedFailures();
    $session = endedSession();
    $this->inside = static fn () => $session->beginRun('run_newer', 'chat', 'anthropic', 'claude-sonnet-5-5');
    $this->replies = [[endedCall('toolu_1', 'crash', 'Paris')]];
    $error = null;
    try {
        match ($form) {
            'sendStructured' => $session->sendStructured('go', new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer'])),
            'stream' => iterator_to_array($session->stream('go'), false),
            default => $session->send('go'),
        };
    } catch (Throwable $told) {
        $error = $told;
    }

    expect($error)->toBeInstanceOf(DomainException::class)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'crash [toolu_1].')
        ->and($failures())->toBe([ENDED_STARTED.'crash [toolu_1].'])
        ->and([endedSession()->run()['id'] ?? null, endedSession()->run()['status'] ?? null])->toBe(['run_newer', 'running']);
})->with(['send', 'sendStructured', 'stream']);

it('does not keep the calls of an earlier turn beside an error object that is thrown again', function (): void {
    $error = new DomainException('The same object.');
    $this->inside = static fn () => throw $error;
    $this->replies = [[endedCall('toolu_1', 'look', 'Paris')], $error];

    expect(endedTurn('send', 'go'))->toBe($error)
        ->and(StartedToolCalls::of($error))->toBe(ENDED_STARTED.'look [toolu_1].')
        ->and(endedTurn('send', 'again'))->toBe($error)
        ->and($this->ran)->toBe(['look:Paris'])
        ->and(StartedToolCalls::of($error))->toBeNull();
});

it('tells the model of a tool that takes a turn of its own nothing of the calls that turn had started', function (): void {
    $failures = endedFailures();
    $this->replies = [[endedCall('toolu_1', 'nest', 'inner')], [endedCall('toolu_2', 'crash', 'Bern')]];

    expect(endedTurn('send', 'go'))->toBeNull()
        ->and($this->ran)->toBe(['crash:Bern'])->and($this->sent)->toHaveCount(3)
        ->and($failures())->toBe([ENDED_STARTED.'crash [toolu_2].'])
        ->and(json_encode($this->sent[2]))->toContain('toolu_1')->not->toContain('were started before the error')->not->toContain('toolu_2');
});

/**
 * The stored rows, each with its text and the ids of its calls, or with the
 * results it holds.
 *
 * @return list<string>
 */
function endedShape(): array
{
    return array_map(static fn (array $row): string => $row['row'].':'.($row['row'] === 'tool_result'
        ? implode(',', array_column($row['tool_results'], 'result'))
        : $row['content'].($row['row'] === 'assistant' ? ':'.implode(',', array_map(static fn (array $call): string => $call['result_id'] ?? $call['id'], $row['tool_calls'] ?? [])) : '')), endedRows());
}

/** A reply with a text beside its call, for either provider. @return list<array<string, mixed>> */
function endedSaying(string $text, string $id, string $tool, string $at): array
{
    return config('prism-harness.agent.provider') === 'anthropic'
        ? [['type' => 'text', 'text' => $text], endedCall($id, $tool, $at)]
        : [['id' => 'msg_'.$id, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]],
            endedItem('fc_'.$id, $id, $tool, $at)];
}

/** A structured turn with a run of its own, an agent with subagents, or a limit on its time. */
function endedStructured(string $kind, string $prompt = 'go', ?RunContext $run = null): ?Throwable
{
    match ($kind) {
        'subagents' => config()->set('prism-harness.agent.modes.chat.subagents', ['helper' => ['description' => 'Helps.', 'mode' => 'asking', 'max_steps' => 2]]),
        'a time limit' => config()->set('prism-harness.agent.max_seconds', 600),
        default => null,
    };
    app()->forgetInstance(ModeRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    if ($run === null) {
        return endedTurn(match ($kind) {
            'a run' => 'sendStructured of a run',
            'a cost limit' => 'sendStructured, capped',
            default => 'sendStructured',
        }, $prompt);
    }
    try {
        endedSession()->sendStructured($prompt, new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer']), context: $run);
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

// Only a plain turn stores no reply after an error. Anthropic's structured
// turn leaves the text of a step to the message that is sent back.
dataset('structured turns and their reply', [
    'a plain turn' => ['plain', 'anthropic', 'First.', []],
    'a plain turn on OpenAI' => ['plain', 'openai', 'First.', []],
    'a turn of a run' => ['a run', 'anthropic', '', ['assistant::']],
    'a turn of a run on OpenAI' => ['a run', 'openai', '', ['assistant:First.:']],
    'a turn of an agent with subagents' => ['subagents', 'anthropic', '', ['assistant::']],
    'a turn with a time limit' => ['a time limit', 'anthropic', '', ['assistant::']],
    'a turn with a cost limit' => ['a cost limit', 'anthropic', '', ['assistant::']],
]);

function endedOn(string $provider): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
}

it('stores the steps of a structured turn whose next request fails, and a reply unless the turn is plain', function (string $kind, string $provider, string $text, array $reply, string $failure): void {
    endedOn($provider);
    $this->replies = [endedSaying('First.', 'toolu_1', 'look', 'Paris'), match ($failure) {
        'refused' => 400,
        'overloaded' => 529,
        default => new ConnectionException('cURL error 28: Operation timed out after 1000 milliseconds with 0 bytes received'),
    }];

    expect(endedStructured($kind))->not->toBeNull()
        ->and($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe(['look:Paris'])
        ->and(endedShape())->toBe(['user:go', 'assistant:'.$text.':toolu_1', 'tool_result:SEEN Paris', ...$reply])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with('structured turns and their reply')->with(['refused', 'overloaded', 'timed out']);

it('stores the same when the next reply of a structured turn repeats a call id', function (string $kind, string $provider, string $text, array $reply): void {
    endedOn($provider);
    $this->replies = [endedSaying('First.', 'toolu_1', 'look', 'Paris'), $provider === 'openai'
        ? [endedItem('fc_2', 'toolu_2', 'look', 'Bern'), endedItem('fc_3', 'toolu_2', 'look', 'Oslo')]
        : [endedCall('toolu_2', 'look', 'Bern'), endedCall('toolu_2', 'look', 'Oslo')]];

    expect(endedCode(endedStructured($kind)))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(['look:Paris'])
        ->and(endedShape())->toBe(['user:go', 'assistant:'.$text.':toolu_1', 'tool_result:SEEN Paris', ...$reply])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with('structured turns and their reply');

it('stores the step a tool of a structured turn ended behind the steps before it', function (string $kind, string $provider, string $text, array $reply): void {
    endedOn($provider);
    $this->replies = [endedSaying('First.', 'toolu_1', 'look', 'Paris'), $provider === 'openai'
        ? [endedItem('fc_2', 'toolu_2', 'crash', 'Bern'), endedItem('fc_3', 'toolu_3', 'look', 'Oslo')]
        : [endedCall('toolu_2', 'crash', 'Bern'), endedCall('toolu_3', 'look', 'Oslo')]];

    expect(endedStructured($kind))->toBeInstanceOf(DomainException::class)
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern'])
        ->and(endedShape())->toBe(['user:go', 'assistant:'.$text.':toolu_1', 'tool_result:SEEN Paris', ...$reply,
            'assistant::toolu_2,toolu_3', 'tool_result:'.ENDED_NOT_STARTED])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => ENDED_MAY_HAVE_RUN, 'toolu_3' => ENDED_NOT_STARTED])
        ->and($this->ran)->toBe(['look:Paris', 'crash:Bern']);
})->with('structured turns and their reply');

it('keeps the text of every step of a plain structured turn that an error ended', function (string $provider): void {
    endedOn($provider);
    $this->replies = [endedSaying('First.', 'toolu_1', 'look', 'Paris'), endedSaying('Then.', 'toolu_2', 'look', 'Bern'), 400];

    expect(endedStructured('plain'))->not->toBeNull()
        ->and($this->ran)->toBe(['look:Paris', 'look:Bern'])
        ->and(endedShape())->toBe(['user:go', 'assistant:First.:toolu_1', 'tool_result:SEEN Paris', 'assistant:Then.:toolu_2', 'tool_result:SEEN Bern'])
        ->and(endedTold())->toBe(['toolu_1' => 'SEEN Paris', 'toolu_2' => 'SEEN Bern'])
        ->and($this->ran)->toBe(['look:Paris', 'look:Bern']);
})->with(['anthropic', 'openai']);

it('stores nothing of a structured turn whose first request fails', function (string $kind, string $provider): void {
    endedOn($provider);
    $this->replies = [400];

    expect(endedStructured($kind))->not->toBeNull()
        ->and($this->sent)->toHaveCount(1)
        ->and($this->ran)->toBe([])
        ->and(endedShape())->toBe([]);
})->with('structured turns and their reply');

it('stores a reply of a structured turn whose run is stopped inside its tool', function (string $stop): void {
    $run = RunContext::root('ended', new RunBudget(9, maxSeconds: $stop === 'its time is over' ? 3 : null));
    $this->inside = static function () use ($run, $stop): void {
        if ($stop === 'it is cancelled') {
            $run->ledger->cancel('the person closed the window');
        } elseif ($stop === 'its steps are used up') {
            $run->ledger->recordSteps(9);
        }
        while ($stop === 'its time is over' && $run->ledger->elapsedSeconds() < 3) {
            usleep(50_000);
        }
    };
    $this->replies = [endedSaying('First.', 'toolu_1', 'look', 'Paris')];

    expect(endedStructured('a run', run: $run))->not->toBeNull()
        ->and($this->sent)->toHaveCount(1)
        ->and($this->ran)->toBe(['look:Paris'])
        ->and(endedShape())->toBe(['user:go', 'assistant::toolu_1', 'tool_result:SEEN Paris', 'assistant::']);
    $this->inside = static fn () => null;

    expect(endedTold())->toBe(['toolu_1' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['look:Paris']);
})->with(['it is cancelled', 'its steps are used up', 'its time is over']);

it('stores what a structured turn did behind an approved call when its next request fails', function (string $kind, string $provider, string $text, array $reply): void {
    endedOn($provider);
    $this->replies = [endedSaying('May I?', 'toolu_1', 'pay', 'Rome'), endedSaying('First.', 'toolu_2', 'look', 'Paris'), 400];
    $asked = endedSession()->send('go')->pendingApprovals()[0]->approvalId;
    endedSession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse($asked, true)]));

    expect(endedStructured($kind, ''))->not->toBeNull()
        ->and($this->sent)->toHaveCount(3)
        ->and($this->ran)->toBe(['pay:Rome', 'look:Paris']);
    $rows = endedShape();
    $paid = array_keys($rows, 'tool_result:PAID Rome', true);

    expect($paid)->toHaveCount(1)
        ->and(array_slice($rows, $paid[0] + 1))->toBe(['assistant:'.$text.':toolu_2', 'tool_result:SEEN Paris', ...$reply])
        ->and(endedTold())->toBe(['toolu_1' => 'PAID Rome', 'toolu_2' => 'SEEN Paris'])
        ->and($this->ran)->toBe(['pay:Rome', 'look:Paris']);
})->with('structured turns and their reply');
