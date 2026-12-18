<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\RunContinued;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\RunOutcome;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// G-391.3: a blank end_turn. A provider can end a step cleanly with nothing in
// it (no text a person can see, no tool call), most often straight after tool
// results. Before this the run completed as `stop` with an empty answer:
// silent success. Every test enters at the public Session API over core's real
// Anthropic handler on faked HTTP; no request leaves the process.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);

    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('lookup')->for('Look something up.')->withStringParameter('q', 'Query')
            ->using(function (string $q) use (&$ran): string {
                $ran++;

                return 'Paris is 18C and sunny.';
            }),
    ]);

    $this->events = [];
    $events = &$this->events;
    Event::listen([RunContinued::class, RunFinished::class, RunFailed::class], function (object $event) use (&$events): void {
        $events[] = $event;
    });
});

/** @param list<array<string, mixed>> $content */
function g3913Reply(array $content, string $stop = 'end_turn'): array
{
    return ['id' => 'msg_'.bin2hex(random_bytes(4)), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]];
}

function g3913Tool(): array
{
    return g3913Reply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'paris']]], 'tool_use');
}

function g3913Text(string $text = 'It is 18C in Paris.'): array
{
    return g3913Reply([['type' => 'text', 'text' => $text]]);
}

function g3913Blank(): array
{
    return g3913Reply([]);
}

function g3913ThinkingOnly(): array
{
    return g3913Reply([['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-blank-1']]);
}

/** Queue Anthropic replies; `$onRequest` sees each request's 1-based index first. */
function g3913Queue(array $replies, ?Closure $onRequest = null): void
{
    $count = 0;
    Http::fake(['*' => function (Request $request) use (&$replies, &$count, $onRequest) {
        $count++;
        if ($onRequest !== null) {
            $onRequest($count);
        }
        $reply = array_shift($replies);
        if ($reply === null) {
            throw new RuntimeException('No reply queued for request '.$count);
        }

        return is_string($reply)
            ? Http::response($reply, 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    }]);
}

/** One Anthropic reply as a server-sent event stream. */
function g3913Sse(array $reply): string
{
    $events = [['type' => 'message_start', 'message' => [...$reply, 'content' => [], 'stop_reason' => null,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]]];
    foreach ($reply['content'] as $index => $block) {
        $start = match ($block['type']) {
            'text' => ['type' => 'text', 'text' => ''],
            'thinking' => ['type' => 'thinking', 'thinking' => ''],
            default => [...$block, 'input' => new stdClass],
        };
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start];
        $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => match ($block['type']) {
            'text' => ['type' => 'text_delta', 'text' => $block['text']],
            'thinking' => ['type' => 'signature_delta', 'signature' => $block['signature']],
            default => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])],
        }];
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }
    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $reply['stop_reason'], 'stop_sequence' => null],
        'usage' => ['output_tokens' => 2]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

function g3913Session(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<array{type: string, payload: array<string, mixed>, harness: bool}> */
function g3913Rows(): array
{
    return Thread::query()->firstOrFail()->storedMessages()->orderBy('position')->get()
        ->map(fn ($row): array => ['type' => $row->type, 'payload' => $row->payload, 'harness' => (bool) $row->harness_written])
        ->all();
}

/** @return list<array<string, mixed>> each request body sent to the provider */
function g3913Bodies(): array
{
    return array_map(fn (array $pair): array => $pair[0]->data(), Http::recorded()->all());
}

/** @return list<string> */
function g3913EventNames(array $events): array
{
    return array_map(fn (object $event): string => class_basename($event), $events);
}

it('asks again after a blank end_turn that follows tool results, and the run completes', function (): void {
    g3913Queue([g3913Tool(), g3913Blank(), g3913Text()]);

    $response = g3913Session()->send('Weather in Paris?');

    expect($response->text())->toBe('It is 18C in Paris.')
        ->and($response->outcome())->toBe('completed')
        ->and($response->isEmpty())->toBeFalse()
        ->and($response->isError())->toBeFalse()
        ->and($response->stopReason())->toBe('end_turn')
        ->and($response->providerStopReason())->toBe('end_turn')
        ->and($response->blankContinuations)->toBe(1)
        ->and($this->ran)->toBe(1)
        ->and(Http::recorded())->toHaveCount(3);

    $rows = g3913Rows();
    expect(array_column($rows, 'type'))->toBe(['user', 'assistant', 'tool_result', 'assistant', 'user', 'assistant']);
    // The blank turn is KEPT, flagged for audit; the continuation is the
    // harness's, never the person's words, and written by the runtime.
    expect($rows[3]['payload'][BlankTurns::ROW_BLANK] ?? null)->toBeTrue()
        ->and($rows[3]['payload']['content'])->toBe('')
        ->and($rows[4]['payload']['content'])->toBe('Please continue.')
        ->and($rows[4]['payload'][BlankTurns::ROW_ORIGIN] ?? null)->toBe('harness')
        ->and($rows[4]['payload'][BlankTurns::ROW_REASON] ?? null)->toBe('blank_end_turn')
        ->and($rows[4]['harness'])->toBeTrue()
        // Nothing else is marked: the person's prompt and the answer are not.
        ->and(array_key_exists(BlankTurns::ROW_ORIGIN, $rows[0]['payload']))->toBeFalse()
        ->and(array_key_exists(BlankTurns::ROW_BLANK, $rows[5]['payload']))->toBeFalse();

    expect(g3913EventNames($this->events))->toBe(['RunContinued', 'RunFinished']);
    [$continued, $finished] = $this->events;
    expect($continued->reason)->toBe('blank_end_turn')
        ->and($continued->attempt)->toBe(1)
        ->and($continued->max)->toBe(1)
        // It carries no text, the model's or the continuation's.
        ->and(json_encode(get_object_vars($continued)))->not->toContain('Please continue')
        ->and($finished->outcome)->toBe('completed')
        ->and($finished->finishReason)->toBe('stop')
        ->and($finished->blankContinuations)->toBe(1);
});

it('ends EMPTY when every attempt is blank, after exactly 1 + max requests', function (int $limit): void {
    config()->set('prism-harness.agent.modes.chat.blank_continuations', $limit);
    g3913Queue(array_fill(0, $limit + 2, g3913Blank()));

    $response = g3913Session()->send('Hello?');

    expect(Http::recorded())->toHaveCount($limit + 1)
        ->and($response->outcome())->toBe('empty')
        ->and($response->isEmpty())->toBeTrue()
        ->and($response->isError())->toBeFalse()
        ->and($response->stopReason())->toBe('end_turn')
        ->and($response->blankContinuations)->toBe($limit)
        // The legacy finish reason never reads as a clean stop.
        ->and($response->response->finishReason)->not->toBe(FinishReason::Stop);
    $finished = collect($this->events)->first(fn (object $event): bool => $event instanceof RunFinished);
    expect($finished->finishReason)->toBe('empty')
        ->and($finished->finishReason)->not->toBe('stop')
        ->and($finished->outcome)->toBe('empty')
        ->and($finished->stopReason)->toBe('end_turn')
        ->and($finished->blankContinuations)->toBe($limit)
        ->and(collect($this->events)->filter(fn (object $event): bool => $event instanceof RunContinued))->toHaveCount($limit)
        ->and(g3913Session()->run()['status'] ?? null)->not->toBe('failed');
    // Every blank turn is kept, flagged; one continuation per attempt.
    $rows = g3913Rows();
    expect(collect($rows)->filter(fn (array $row): bool => ($row['payload'][BlankTurns::ROW_BLANK] ?? false) === true))->toHaveCount($limit + 1)
        ->and(collect($rows)->filter(fn (array $row): bool => ($row['payload'][BlankTurns::ROW_ORIGIN] ?? null) === 'harness'))->toHaveCount($limit);
})->with([1, 3]);

it('turns continuation off with 0: the first blank ends the run empty', function (): void {
    config()->set('prism-harness.agent.modes.chat.blank_continuations', 0);
    g3913Queue([g3913Blank(), g3913Text()]);

    $response = g3913Session()->send('Hello?');

    expect(Http::recorded())->toHaveCount(1)
        ->and($response->isEmpty())->toBeTrue()
        ->and($response->blankContinuations)->toBe(0);
});

it('lets a run lower the mode limit and refuses one that raises it, before any request', function (): void {
    config()->set('prism-harness.agent.modes.chat.blank_continuations', 1);
    g3913Queue([g3913Blank(), g3913Blank(), g3913Blank()]);

    expect(fn () => g3913Session()->usingBlankContinuations(2)->send('Hello?'))
        ->toThrow(InvalidArgumentException::class, 'never raise it');
    expect(Http::recorded())->toHaveCount(0);

    $response = g3913Session()->usingBlankContinuations(0)->send('Hello?');
    expect(Http::recorded())->toHaveCount(1)
        ->and($response->isEmpty())->toBeTrue();
});

it('refuses a limit outside 0..3 wherever it is set', function (mixed $limit): void {
    config()->set('prism-harness.agent.modes.chat.blank_continuations', $limit);
    g3913Queue([g3913Text()]);

    expect(fn () => g3913Session()->send('Hello?'))->toThrow(InvalidArgumentException::class, 'blank_continuations');
    expect(Http::recorded())->toHaveCount(0);
})->with([4, -1, '1', 1.0, true]);

it('refuses a session limit outside 0..3', function (int $limit): void {
    expect(fn () => g3913Session()->usingBlankContinuations($limit))->toThrow(InvalidArgumentException::class);
})->with([4, -1, PHP_INT_MAX]);

it('refuses a continuation text with nothing visible in it', function (mixed $text): void {
    config()->set('prism-harness.agent.modes.chat.continuation_text', $text);
    g3913Queue([g3913Text()]);

    expect(fn () => g3913Session()->send('Hello?'))->toThrow(InvalidArgumentException::class, 'continuation_text');
})->with(['', " \t\n", "\u{200B}\u{FEFF}\u{00A0}", 42]);

it('sends the configured continuation text, never anything from the turn', function (): void {
    config()->set('prism-harness.agent.modes.chat.continuation_text', 'Carry on.');
    g3913Queue([g3913Tool(), g3913Blank(), g3913Text()]);

    g3913Session()->send('Weather in Paris?');

    $rows = g3913Rows();
    expect($rows[4]['payload']['content'])->toBe('Carry on.');
    $last = g3913Bodies()[2]['messages'];
    expect(json_encode(end($last)))->toContain('Carry on.');
});

it('takes no continuation the step budget has no room for', function (): void {
    g3913Queue([g3913Blank(), g3913Text()]);

    $response = g3913Session()->usingMaxSteps(1)->send('Hello?');

    expect(Http::recorded())->toHaveCount(1)
        ->and($response->isEmpty())->toBeTrue()
        ->and($response->blankContinuations)->toBe(0);
});

it('lets a cancel that lands during the blank step win: no continuation is sent', function (): void {
    $worker = g3913Session();
    g3913Queue([g3913Blank(), g3913Text()], function (int $request): void {
        if ($request === 1) {
            $web = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat',
                new DatabaseSessionStore(DB::connection()), new DatabaseSessionStore(DB::connection()),
                runtime: app(AgentRuntime::class));
            $web->cancel((string) ($web->run()['id'] ?? ''));
        }
    });

    $refused = null;
    try {
        $worker->send('Hello?');
    } catch (RunNotPermitted $failure) {
        $refused = $failure;
    }

    expect($refused?->code())->toBe('run_cancelled')
        ->and(Http::recorded())->toHaveCount(1)
        ->and(collect($this->events)->filter(fn (object $event): bool => $event instanceof RunContinued))->toHaveCount(0);
});

it('reads a step holding only thinking, or only invisible codepoints, as blank', function (array $first): void {
    g3913Queue([$first, g3913Text()]);

    $response = g3913Session()->send('Hello?');

    expect(Http::recorded())->toHaveCount(2)
        ->and($response->blankContinuations)->toBe(1)
        ->and($response->outcome())->toBe('completed');
})->with([
    'thinking only' => [fn () => g3913ThinkingOnly()],
    'zero-width and no-break spaces' => [fn () => g3913Text("\u{200B}\u{200C}\u{200D}\u{2060}\u{FEFF}\u{00A0} \t\r\n\x0B\x0C")],
]);

it('reads a length stop, a refusal and visible-but-unusual text as NOT blank', function (array $first, string $outcome): void {
    g3913Queue([$first, g3913Text()]);

    $response = g3913Session()->send('Hello?');

    expect(Http::recorded())->toHaveCount(1)
        ->and($response->blankContinuations)->toBe(0)
        ->and($response->isEmpty())->toBeFalse()
        ->and($response->outcome())->toBe($outcome);
})->with([
    'max_tokens with no text' => [fn () => g3913Reply([], 'max_tokens'), 'max_tokens'],
    'refusal with no text' => [fn () => g3913Reply([], 'refusal'), 'refusal'],
    // Not in the set, so content: never each language's own trim().
    'ideographic space' => [fn () => g3913Text("\u{3000}"), 'completed'],
    'mongolian vowel separator' => [fn () => g3913Text("\u{180E}"), 'completed'],
]);

it('spells the invisible set exactly, and reads text that is not UTF-8 as content', function (): void {
    expect(BlankTurns::INVISIBLE)->toBe([0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0x200B, 0x200C, 0x200D, 0x2060, 0xFEFF])
        ->and(BlankTurns::visiblyEmpty(''))->toBeTrue()
        ->and(BlankTurns::visiblyEmpty("\xFF"))->toBeFalse()
        ->and(BlankTurns::visiblyEmpty("\u{0000}"))->toBeFalse()
        ->and(BlankTurns::visiblyEmpty("\u{0085}"))->toBeFalse()
        ->and(BlankTurns::visiblyEmpty("\u{2028}"))->toBeFalse();
});

it('continues a blank streamed step the same way, and ends a streamed run empty', function (string $path): void {
    g3913Queue([g3913Sse(g3913Blank()), g3913Sse(g3913Blank())]);

    $session = g3913Session();
    iterator_to_array($path === 'stream' ? $session->stream('Hello?') : $session->streamSteps('Hello?'), false);

    expect(Http::recorded())->toHaveCount(2);
    $finished = collect($this->events)->first(fn (object $event): bool => $event instanceof RunFinished);
    expect($finished->outcome)->toBe('empty')
        ->and($finished->finishReason)->toBe('empty')
        ->and($finished->blankContinuations)->toBe(1);
    $rows = g3913Rows();
    expect(array_column($rows, 'type'))->toBe(['user', 'assistant', 'user', 'assistant'])
        ->and($rows[1]['payload'][BlankTurns::ROW_BLANK] ?? null)->toBeTrue()
        ->and($rows[2]['payload'][BlankTurns::ROW_ORIGIN] ?? null)->toBe('harness')
        ->and($rows[3]['payload'][BlankTurns::ROW_BLANK] ?? null)->toBeTrue();
})->with(['stream', 'streamSteps']);

it('recovers a blank streamed step after tool results', function (): void {
    g3913Queue([g3913Sse(g3913Tool()), g3913Sse(g3913Blank()), g3913Sse(g3913Text())]);

    iterator_to_array(g3913Session()->stream('Weather in Paris?'), false);

    $finished = collect($this->events)->first(fn (object $event): bool => $event instanceof RunFinished);
    expect(Http::recorded())->toHaveCount(3)
        ->and($finished->outcome)->toBe('completed')
        ->and($finished->blankContinuations)->toBe(1);
});

it('marks the blank step on RunStepped, and only that step', function (array $second, bool $blank): void {
    config()->set('prism-harness.step_events', true);
    $finishes = [];
    Event::listen(RunStepped::class, function (RunStepped $event) use (&$finishes): void {
        if ($event->step->type === RunStep::STEP_FINISH) {
            $finishes[] = $event->blank;
        }
    });
    g3913Queue([g3913Sse(g3913Tool()), g3913Sse($second), g3913Sse(g3913Text())]);

    iterator_to_array(g3913Session()->stream('Weather in Paris?'), false);

    expect($finishes)->toBe($blank ? [false, true, false] : [false, false]);
})->with([
    'nothing at all' => [g3913Blank(), true],
    'thinking only' => [g3913ThinkingOnly(), true],
    'zero-width text' => [g3913Text("\u{200B}\u{FEFF} "), true],
    'ideographic space is content' => [g3913Text("\u{3000}"), false],
    'a length stop is not blank' => [g3913Reply([], 'max_tokens'), false],
]);

it('keeps the blank flag off steps that are not a step finish', function (): void {
    config()->set('prism-harness.step_events', true);
    $flags = [];
    Event::listen(RunStepped::class, function (RunStepped $event) use (&$flags): void {
        if ($event->step->type !== RunStep::STEP_FINISH) {
            $flags[] = $event->blank;
        }
    });
    g3913Queue([g3913Sse(g3913Blank()), g3913Sse(g3913Blank())]);

    iterator_to_array(g3913Session()->stream('Hello?'), false);

    expect($flags)->not->toBeEmpty()->and(array_unique($flags))->toBe([false]);
});

function g3913Schema(): ObjectSchema
{
    return new ObjectSchema('answer', 'The answer', [new BooleanSchema('ok', 'ok')], ['ok']);
}

// A blank structured step never reaches the harness as a response: core's
// structured builder raises on an empty clean stop before the step is handed
// back, so there is nothing to continue from. What this pins is that it is
// LOUD: the run fails, never completes, and nothing reads as a clean stop.
// Continuing it needs core to hand the blank step back (a core change).
it('fails a blank structured run loudly, never as a clean stop', function (): void {
    g3913Queue([g3913Blank(), g3913Text('{"ok":true}')]);

    expect(fn () => g3913Session()->sendStructured('Is it ok?', g3913Schema()))->toThrow(PrismStructuredDecodingException::class);

    expect(Http::recorded())->toHaveCount(1)
        ->and(g3913EventNames($this->events))->toBe(['RunFailed'])
        ->and(g3913Session()->run()['status'] ?? null)->toBe('failed');
});

it('passes on only a short token as the provider stop reason', function (mixed $raw, ?string $expected): void {
    expect(RunOutcome::providerStopReason(['stop_reason' => $raw]))->toBe($expected);
})->with([
    ['end_turn', 'end_turn'],
    ['https://proxy.example/v1?key=abc', null],
    ['a reason with spaces', null],
    [str_repeat('a', 65), null],
    ["end_turn\n", null],
    [42, null],
]);

// THE PREVENTION GUARD, at the seam: no request the harness builds carries its
// own text right after tool_result blocks (Anthropic's documented first cause
// of a blank end_turn; consecutive user turns are merged). Today a blank turn
// with nothing to replay is dropped on the wire, so the continuation lands
// right after the tool results: this is RED until the projection the paid
// measurement chooses is built, and then the guard is wired into the loop.
it('never sends harness text right after tool_result blocks', function (): void {
    g3913Queue([g3913Tool(), g3913Blank(), g3913Text()]);

    g3913Session()->send('Weather in Paris?');

    foreach (g3913Bodies() as $body) {
        $previousHadResults = false;
        foreach ($body['messages'] as $message) {
            $blocks = is_array($message['content']) ? $message['content'] : [['type' => 'text', 'text' => $message['content']]];
            $texts = array_column(array_filter($blocks, fn (array $b): bool => ($b['type'] ?? '') === 'text'), 'text');
            $results = array_filter($blocks, fn (array $b): bool => ($b['type'] ?? '') === 'tool_result') !== [];
            if ($message['role'] === 'user' && in_array('Please continue.', $texts, true)) {
                expect($previousHadResults || $results)->toBeFalse('the continuation follows tool results');
            }
            $previousHadResults = $message['role'] === 'user' && $results;
        }
    }
});

// The projection (G-391.3, measured 2026-12-16: sandbox/g387/g391-3-measure).
// A blank turn is SENT as one fixed harness assistant turn, "(no reply)", and
// STORED as what it was: empty, flagged. Live and replay send the same bytes.

/** @return list<array<string, mixed>> the messages of request `$n` (1-based) */
function g3913Messages(int $n): array
{
    return g3913Bodies()[$n - 1]['messages'];
}

it('sends a blank turn as the fixed placeholder between the tool results and the continuation', function (): void {
    g3913Queue([g3913Tool(), g3913Blank(), g3913Text()]);

    g3913Session()->send('Weather in Paris?');

    $sent = g3913Messages(3);
    expect(array_column($sent, 'role'))->toBe(['user', 'assistant', 'user', 'assistant', 'user'])
        ->and($sent[3]['content'])->toBe([['type' => 'text', 'text' => BlankTurns::PLACEHOLDER]])
        ->and($sent[4]['content'])->toBe([['type' => 'text', 'text' => 'Please continue.']])
        ->and(BlankTurns::PLACEHOLDER)->toBe('(no reply)');
    // Stored as what it was: the placeholder is never written to the thread.
    $rows = g3913Rows();
    expect($rows[3]['payload']['content'])->toBe('')
        ->and(json_encode(array_column($rows, 'payload')))->not->toContain('(no reply)');
});

it('drops a blank turn\'s thinking from the wire: the placeholder is all that is sent', function (): void {
    g3913Queue([g3913Tool(), g3913ThinkingOnly(), g3913Text()]);

    g3913Session()->send('Weather in Paris?');

    expect(g3913Messages(3)[3]['content'])->toBe([['type' => 'text', 'text' => BlankTurns::PLACEHOLDER]])
        ->and(json_encode(g3913Messages(3)))->not->toContain('sig-blank-1');
});

it('replays the blank turn as the same bytes it sent live', function (string $path): void {
    $sse = $path !== 'send';
    $wrap = fn (array $reply): array|string => $sse ? g3913Sse($reply) : $reply;
    g3913Queue([$wrap(g3913Tool()), $wrap(g3913Blank()), $wrap(g3913Text()), $wrap(g3913Text('You are welcome.'))]);

    $send = fn (string $prompt) => $sse ? iterator_to_array(g3913Session()->stream($prompt), false) : g3913Session()->send($prompt);
    $send('Weather in Paris?');
    $send('Thanks');

    $live = g3913Messages(3);
    $replayed = array_slice(g3913Messages(4), 0, count($live));
    expect(json_encode($replayed))->toBe(json_encode($live));
})->with(['send', 'stream']);

it('replays the blank last turn of an empty run as the placeholder, never as two user turns in a row', function (): void {
    config()->set('prism-harness.agent.modes.chat.blank_continuations', 0);
    g3913Queue([g3913Tool(), g3913Blank(), g3913Text()]);

    expect(g3913Session()->send('Weather in Paris?')->isEmpty())->toBeTrue();
    g3913Session()->send('Hello?');

    $sent = g3913Messages(3);
    expect(array_column($sent, 'role'))->toBe(['user', 'assistant', 'user', 'assistant', 'user'])
        ->and($sent[3]['content'])->toBe([['type' => 'text', 'text' => BlankTurns::PLACEHOLDER]]);
});

it('never projects a row the runtime did not write, whatever marks it carries', function (): void {
    $session = g3913Session();
    $thread = $session->thread();
    $thread->storedMessages()->create(['position' => 1, 'type' => 'user', 'payload' => ['content' => 'Hi', 'additional_content' => []]]);
    $thread->storedMessages()->create(['position' => 2, 'type' => 'assistant', 'payload' => ['content' => 'my real words',
        'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [],
        BlankTurns::ROW_BLANK => true, BlankTurns::ROW_ORIGIN => 'harness', BlankTurns::ROW_REASON => BlankTurns::REASON]]);
    g3913Queue([g3913Text()]);

    $session->send('Again?');

    $sent = g3913Messages(1);
    expect($sent[1]['content'])->toBe([['type' => 'text', 'text' => 'my real words']])
        ->and(json_encode($sent))->not->toContain('(no reply)');
});

it('never lets a continuation replace a step another writer parked during the blank step', function (string $path): void {
    $sse = $path !== 'send';
    $wrap = fn (array $reply): array|string => $sse ? g3913Sse($reply) : $reply;
    g3913Queue([$wrap(g3913Tool()), $wrap(g3913Blank()), $wrap(g3913Text())], function (int $n): void {
        if ($n === 2) {
            // Another writer (the host, another run) parks a step on this
            // session while the blank step is in flight.
            g3913Session()->thread()->record([new AssistantMessage('', [new ToolCall('call_inner', 'lookup', ['q' => 'rome'], 'call_inner')], [],
                [new ToolApprovalRequest('apr_inner', 'call_inner')])], toolNames: ['lookup']);
        }
    });

    try {
        $sse ? iterator_to_array(g3913Session()->stream('Weather in Paris?'), false) : g3913Session()->send('Weather in Paris?');
        $outcome = 'returned';
    } catch (RunNotPermitted $refused) {
        $outcome = 'refused';
    }

    // No continuation request, no continuation row, and the parked step still waits.
    expect($outcome)->toBe('refused')
        ->and(Http::recorded())->toHaveCount(2)
        ->and(g3913Session()->thread()->pendingApprovalIds())->toBe(['apr_inner'])
        ->and(json_encode(array_column(g3913Rows(), 'payload')))->not->toContain('Please continue.');
})->with(['send', 'stream']);

it('reads a turn holding a call that outlasts it as awaiting_tool, never max_steps or completed', function (FinishReason $finish, bool $approval): void {
    expect(RunOutcome::outcome($finish, $approval, false, true))->toBe(RunOutcome::AWAITING_TOOL)
        ->and(RunOutcome::stopReason($finish, $approval, false, true))->toBe('end_turn')
        // A failed run stays failed whatever it held.
        ->and(RunOutcome::outcome(FinishReason::Error, false, false, true))->toBe(RunOutcome::FAILED)
        ->and(RunOutcome::stopReason(FinishReason::Error, false, false, true))->toBeNull()
        // Without a held call the old answers stand.
        ->and(RunOutcome::outcome($finish, false, false))->not->toBe(RunOutcome::AWAITING_TOOL);
})->with([
    'tool calls' => [FinishReason::ToolCalls, false],
    'stop' => [FinishReason::Stop, false],
    'with an approval asked' => [FinishReason::ToolCalls, true],
]);
