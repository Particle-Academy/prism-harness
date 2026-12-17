<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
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
            return new static($this->origin, $this->reason, $this->type, $this->id, $this->location, $step);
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
