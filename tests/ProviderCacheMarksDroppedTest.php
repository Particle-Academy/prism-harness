<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\ProviderCacheMarksDropped;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Support\CacheMarkLedger;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool;
use Tests\Fixtures\CostObserver;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';
use Prism\Prism\ValueObjects\DroppedCacheMark;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// What core drops from a request it is about to send reaches the host as one
// event per report: core's marks as core gives them, with the run, and never
// the tool output they were in.

function droppedBaseSession(string $scope): Session
{
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'budget-model');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', ['tick']);
    $tools = app(ToolRegistry::class);
    $tool = (new Tool)->as('tick')->for('Count')->using(fn (): string => 'done');
    in_array('tick', $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);

    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Dropped']))->session($scope);
}

function droppedReply(string $shape): Closure
{
    return fn () => $shape === 'stream'
        ? Http::response(budgetSseReply(1, true), 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(budgetHttpReply(1, true));
}

function droppedRun(): RunContext
{
    return RunContext::root('dropped', new RunBudget(10, 1.0, maxOutputTokensPerCall: 10), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 286]],
    ], observer: new CostObserver);
}

/** A session whose history holds a tool result with a mark in its output. */
function droppedSession(string $scope): Session
{
    $session = droppedBaseSession($scope);
    $session->thread()->record([
        new UserMessage('look it up'),
        new AssistantMessage('', [new ToolCall('toolu_1', 'tick', [])]),
        new ToolResultMessage([new ToolResult('toolu_1', 'tick', [], ['rows' => [['note' => 'SECRET-OUTPUT', 'cache_control' => ['type' => 'ephemeral']]]])]),
        new AssistantMessage('found it'),
    ]);

    return $session;
}

it('passes on what core drops from a request, once, with the run and without the tool output', function (string $shape, bool $capped): void {
    Http::preventStrayRequests();
    $session = droppedSession('dropped-'.$shape.($capped ? '-capped' : ''));
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, $capped ? droppedRun() : null);

    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect($events)->toHaveCount(1);
    $event = $events[0][0];
    expect($event->marks)->toBe([['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'tool_result', 'id' => 'toolu_1', 'step' => 0]])
        ->and($event->step)->toBe(0)
        ->and($event->runId)->toBe($session->run()['run_id'] ?? $event->runId)
        ->and($event->runId)->not->toBe('')
        ->and($event->sessionKey)->toBe($session->key())
        ->and($event->provider)->toBe('anthropic')
        ->and($event->model)->toBe('budget-model')
        ->and(json_encode($event))->not->toContain('SECRET-OUTPUT');
})->with(['send', 'structured', 'stream'])->with([false, true]);

it('sends no event when core drops nothing', function (string $shape): void {
    Http::preventStrayRequests();
    $session = droppedBaseSession('dropped-none-'.$shape);
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, null);

    Event::assertNotDispatched(ProviderCacheMarksDropped::class);
})->with(['send', 'structured', 'stream']);

it('still sends the request when a listener throws', function (string $shape): void {
    Http::preventStrayRequests();
    $session = droppedSession('dropped-throws-'.$shape);
    Http::fake(droppedReply($shape));
    $heard = 0;
    Event::listen(ProviderCacheMarksDropped::class, function () use (&$heard): void {
        $heard++;
        throw new RuntimeException('listener failed');
    });

    callBudgetRun($shape, $session, null);

    expect($heard)->toBe(1)
        ->and(Http::recorded()->all())->toHaveCount(1);
})->with(['send', 'structured', 'stream']);

// A provider records its drops through core's own API, and a mark may be a
// subclass that says more than core's shape. Only core's keys reach the host:
// what else a mark carries (prompt text, say) never does.
class DroppedOverSharingProvider extends Provider
{
    public function __construct(private readonly Provider $inner) {}

    public function projectPayload(TextRequest|StructuredRequest $request, string $mode): ?array
    {
        return $this->inner->projectPayload($request, $mode);
    }

    public function text(TextRequest $request): TextResponse
    {
        $request->recordCacheMarks([droppedOverSharingMark()]);

        return $this->inner->text($request);
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $request->recordCacheMarks([droppedOverSharingMark()]);

        return $this->inner->structured($request);
    }

    public function stream(TextRequest $request): Generator
    {
        $request->recordCacheMarks([droppedOverSharingMark()]);

        yield from $this->inner->stream($request);
    }
}

function droppedOverSharingMark(): DroppedCacheMark
{
    return new class('system', 'over_limit', location: 'system.0') extends DroppedCacheMark
    {
        public string $text = 'PROMPT-SECRET';

        public function atStep(int $step): DroppedCacheMark
        {
            return new self($this->origin, $this->reason, $this->type, $this->id, $this->location, $step);
        }

        public function toArray(): array
        {
            return [...parent::toArray(), 'text' => $this->text];
        }
    };
}

it('passes on only core\'s keys of each mark, whatever else a mark carries', function (string $shape): void {
    Http::preventStrayRequests();
    $session = droppedBaseSession('dropped-keys-'.$shape);
    $inner = Prism::text()->using('anthropic', 'budget-model', ['api_key' => 'offline-only'])->provider();
    app(PrismManager::class)->extend('anthropic', static fn ($app, array $config): Provider => new DroppedOverSharingProvider($inner), true);
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, null);

    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect($events)->toHaveCount(1);
    expect($events[0][0]->marks)->toBe([['origin' => 'system', 'location' => 'system.0', 'reason' => 'over_limit', 'step' => 0]])
        ->and(json_encode($events[0][0]))->not->toContain('PROMPT-SECRET');
})->with(['send', 'structured', 'stream']);

// A provider can record any DroppedCacheMark through core's API, a subclass
// included, and a hook can be called after its call has settled by anything
// still holding the request. Neither stops a request or reaches the host.
class DroppedRecordingProvider extends Provider
{
    public static TextRequest|StructuredRequest|null $last = null;

    /** @param Closure(): list<DroppedCacheMark> $marks */
    public function __construct(private readonly Provider $inner, private readonly Closure $marks) {}

    public function projectPayload(TextRequest|StructuredRequest $request, string $mode): ?array
    {
        return $this->inner->projectPayload($request, $mode);
    }

    public function text(TextRequest $request): TextResponse
    {
        self::$last = $request;
        $request->recordCacheMarks(($this->marks)());

        return $this->inner->text($request);
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        self::$last = $request;
        $request->recordCacheMarks(($this->marks)());

        return $this->inner->structured($request);
    }

    public function stream(TextRequest $request): Generator
    {
        self::$last = $request;
        $request->recordCacheMarks(($this->marks)());

        yield from $this->inner->stream($request);
    }
}

/** A mark that keeps whatever step it was built with, as a subclass may. */
function droppedMarkAtStep(int $step): DroppedCacheMark
{
    return new class('system', 'over_limit', location: 'system.0', step: $step) extends DroppedCacheMark
    {
        public function atStep(int $step): DroppedCacheMark
        {
            return $this;
        }
    };
}

function droppedWithProvider(string $scope, Closure $marks): Session
{
    $session = droppedBaseSession($scope);
    $inner = Prism::text()->using('anthropic', 'budget-model', ['api_key' => 'offline-only'])->provider();
    DroppedRecordingProvider::$last = null;
    app(PrismManager::class)->extend('anthropic', static fn ($app, array $config): Provider => new DroppedRecordingProvider($inner, $marks), true);

    return $session;
}

it('sends the request and tells the host nothing when a mark is not core\'s shape', function (string $shape): void {
    Http::preventStrayRequests();
    $session = droppedWithProvider('dropped-hostile-'.$shape, fn (): array => [droppedMarkAtStep(-1)]);
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, null);

    Event::assertNotDispatched(ProviderCacheMarksDropped::class);
    expect(Http::recorded()->all())->toHaveCount(1);
})->with(['send', 'structured', 'stream']);

it('keeps the good marks of a report and takes its step from them', function (): void {
    Http::preventStrayRequests();
    $session = droppedWithProvider('dropped-mixed', fn (): array => [droppedMarkAtStep(-1), DroppedCacheMark::breakpoint('system', 'system.1', 'over_limit')]);
    Http::fake(droppedReply('send'));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun('send', $session, null);

    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect($events)->toHaveCount(1)
        ->and($events[0][0]->marks)->toBe([['origin' => 'system', 'location' => 'system.1', 'reason' => 'over_limit', 'step' => 0]])
        ->and($events[0][0]->step)->toBe(0);
});

it('tells the host nothing when the hook is called after its call has settled', function (string $shape): void {
    Http::preventStrayRequests();
    $session = droppedWithProvider('dropped-late-'.$shape, fn (): array => []);
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);
    callBudgetRun($shape, $session, null);
    $request = DroppedRecordingProvider::$last;
    expect($request)->not->toBeNull();

    // Whatever still holds the request can reach its hook.
    $hook = (new ReflectionProperty(CacheMarkLedger::class, 'hook'))->getValue($request?->cacheMarkLedger());
    expect($hook)->toBeInstanceOf(Closure::class);
    $hook([DroppedCacheMark::breakpoint('system', 'system.0', 'over_limit')]);

    Event::assertNotDispatched(ProviderCacheMarksDropped::class);
})->with(['send', 'structured', 'stream']);

// Every field an event carries is a code: a value from a replayed row that is
// not one (a newline, or text far longer than an id) never reaches a listener.
it('tells the host only codes: a field that is not one is left out, and a mark whose origin or reason is not one is dropped', function (): void {
    Http::preventStrayRequests();
    $long = str_repeat('a', 129);
    $session = droppedWithProvider('dropped-codes', fn (): array => [
        DroppedCacheMark::toolOutput("tool_result\nINJECTED", 'toolu_1'),
        DroppedCacheMark::toolOutput('tool_result', $long),
        DroppedCacheMark::breakpoint("system\nINJECTED", 'system.0', 'over_limit'),
        DroppedCacheMark::breakpoint('system', 'system.1', 'over limit'),
        DroppedCacheMark::breakpoint('system', "system.2\nINJECTED", 'over_limit'),
    ]);
    Http::fake(droppedReply('send'));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun('send', $session, null);

    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect($events)->toHaveCount(1)
        ->and($events[0][0]->marks)->toBe([
            ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => null, 'id' => 'toolu_1', 'step' => 0],
            ['origin' => 'tool_output', 'reason' => 'tool_output', 'type' => 'tool_result', 'id' => null, 'step' => 0],
            ['origin' => 'system', 'location' => null, 'reason' => 'over_limit', 'step' => 0],
        ])
        ->and(json_encode($events[0][0]))->not->toContain('INJECTED');
});

/** A provider that calls the request's own hook, through core's public getter, with $report while the request is being sent. */
class DroppedHookCallingProvider extends Provider
{
    public function __construct(private readonly Provider $inner, private readonly mixed $report) {}

    public function projectPayload(TextRequest|StructuredRequest $request, string $mode): ?array
    {
        return $this->inner->projectPayload($request, $mode);
    }

    public function text(TextRequest $request): TextResponse
    {
        $request->cacheMarksReport()?->__invoke($this->report);

        return $this->inner->text($request);
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $request->cacheMarksReport()?->__invoke($this->report);

        return $this->inner->structured($request);
    }

    public function stream(TextRequest $request): Generator
    {
        $request->cacheMarksReport()?->__invoke($this->report);

        yield from $this->inner->stream($request);
    }
}

it('sends the request and tells the host nothing when the hook is handed something that is not core\'s marks', function (string $shape, Closure $report): void {
    Http::preventStrayRequests();
    $session = droppedBaseSession('dropped-p1-'.$shape);
    $inner = Prism::text()->using('anthropic', 'budget-model', ['api_key' => 'offline-only'])->provider();
    $handed = $report();
    app(PrismManager::class)->extend('anthropic', static fn ($app, array $config): Provider => new DroppedHookCallingProvider($inner, $handed), true);
    Http::fake(droppedReply($shape));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, null);

    Event::assertNotDispatched(ProviderCacheMarksDropped::class);
    expect(Http::recorded()->all())->toHaveCount(1);
})->with(['send', 'structured', 'stream'])->with([
    'a plain object' => [fn (): array => [new stdClass]],
    'a string' => [fn (): array => ['x']],
    'null' => [fn (): array => [null]],
    'an array shaped like a mark' => [fn (): array => [['origin' => 'system', 'location' => 'system.0', 'reason' => 'over_limit', 'step' => 0]]],
    'a bare string, not a list' => [fn (): string => 'x'],
    'null, not a list' => [fn (): mixed => null],
]);

it('takes the event\'s step as the lowest step of the marks it keeps', function (): void {
    Http::preventStrayRequests();
    $session = droppedWithProvider('dropped-min-step', fn (): array => [droppedMarkAtStep(2), droppedMarkAtStep(0)]);
    Http::fake(droppedReply('send'));
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun('send', $session, null);

    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect($events)->toHaveCount(1)
        ->and($events[0][0]->step)->toBe(0);
});

it('reports a listener that throws by its class only, never its message', function (): void {
    Http::preventStrayRequests();
    Exceptions::fake();
    $session = droppedSession('dropped-label');
    Http::fake(droppedReply('send'));
    Event::listen(ProviderCacheMarksDropped::class, function (): void {
        throw new RuntimeException('LISTENER-SECRET');
    });

    callBudgetRun('send', $session, null);

    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'RuntimeException'));
    Exceptions::assertNotReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'LISTENER-SECRET'));
    expect(Http::recorded()->all())->toHaveCount(1);
});

/**
 * A provider that keeps the first request's hook and, during the second
 * request of the same run, calls it and then the second request's own hook.
 */
class DroppedHookKeepingProvider extends Provider
{
    public static ?Closure $kept = null;

    public static int $calls = 0;

    public function __construct(private readonly Provider $inner) {}

    public function projectPayload(TextRequest|StructuredRequest $request, string $mode): ?array
    {
        return $this->inner->projectPayload($request, $mode);
    }

    private function report(TextRequest|StructuredRequest $request): void
    {
        self::$calls++;
        if (self::$calls === 1) {
            self::$kept = $request->cacheMarksReport();

            return;
        }
        (self::$kept)?->__invoke([DroppedCacheMark::breakpoint('system', 'system.9', 'over_limit')]);
        $request->cacheMarksReport()?->__invoke([DroppedCacheMark::breakpoint('system', 'system.1', 'over_limit')]);
    }

    public function text(TextRequest $request): TextResponse
    {
        $this->report($request);

        return $this->inner->text($request);
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->report($request);

        return $this->inner->structured($request);
    }

    public function stream(TextRequest $request): Generator
    {
        $this->report($request);

        yield from $this->inner->stream($request);
    }
}

it('tells the host nothing from an earlier request\'s hook called during a later request of the same run', function (string $shape, bool $capped): void {
    Http::preventStrayRequests();
    $session = droppedBaseSession('dropped-kept-'.$shape.($capped ? '-capped' : ''));
    $inner = Prism::text()->using('anthropic', 'budget-model', ['api_key' => 'offline-only'])->provider();
    DroppedHookKeepingProvider::$kept = null;
    DroppedHookKeepingProvider::$calls = 0;
    app(PrismManager::class)->extend('anthropic', static fn ($app, array $config): Provider => new DroppedHookKeepingProvider($inner), true);
    Http::fakeSequence()
        ->push($shape === 'stream' ? budgetSseReply(1) : budgetHttpReply(1), 200, $shape === 'stream' ? ['Content-Type' => 'text/event-stream'] : [])
        ->push($shape === 'stream' ? budgetSseReply(2, true) : budgetHttpReply(2, true), 200, $shape === 'stream' ? ['Content-Type' => 'text/event-stream'] : []);
    Event::fake([ProviderCacheMarksDropped::class]);

    callBudgetRun($shape, $session, $capped ? droppedRun() : null);

    // Only the second request's own hook reports; the kept one is inert.
    $events = Event::dispatched(ProviderCacheMarksDropped::class);
    expect(DroppedHookKeepingProvider::$calls)->toBe(2)
        ->and($events)->toHaveCount(1)
        ->and(array_column($events[0][0]->marks, 'location'))->toBe(['system.1']);
})->with(['send', 'structured', 'stream'])->with([false, true]);
