<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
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

// The cache-mark check and the call budget share one provider projection per
// model call: the check reads the marks from the built request, and a
// projection that fails is never read as "within the limit".

class CacheMarkCountingProvider extends Provider
{
    public int $projectionCalls = 0;

    public int $sendCalls = 0;

    public function __construct(private readonly Provider $inner, private readonly bool $throwing = false) {}

    public function projectPayload(TextRequest|StructuredRequest $request, string $mode): ?array
    {
        $this->projectionCalls++;
        if ($this->throwing) {
            throw new LogicException('synthetic-projection-failure');
        }

        return $this->inner->projectPayload($request, $mode);
    }

    public function text(TextRequest $request): TextResponse
    {
        $this->sendCalls++;

        return $this->inner->text($request);
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->sendCalls++;

        return $this->inner->structured($request);
    }

    public function stream(TextRequest $request): Generator
    {
        $this->sendCalls++;
        yield from $this->inner->stream($request);
    }
}

/** A session whose request carries a host cache mark next to the harness's own. */
function cacheMarkSession(string $scope): Session
{
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'budget-model');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', ['tick']);
    $tools = app(ToolRegistry::class);
    $tool = (new Tool)->as('tick')->for('Count')->using(fn (): string => 'done')
        ->withProviderOptions(['cacheType' => 'ephemeral']);
    in_array('tick', $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);

    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Budget']))->session($scope);
}

function cacheMarkProvider(bool $throwing = false): CacheMarkCountingProvider
{
    $inner = Prism::text()->using('anthropic', 'budget-model', ['api_key' => 'offline-only'])->provider();
    $provider = new CacheMarkCountingProvider($inner, $throwing);
    app(PrismManager::class)->extend('anthropic', static fn ($app, array $config): Provider => $provider, true);

    return $provider;
}

function cacheMarkRun(): RunContext
{
    return RunContext::root('cache-mark', new RunBudget(10, 1.0, maxOutputTokensPerCall: 10), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 286]],
    ], observer: new CostObserver);
}

/** @return int the `cache_control` marks in the one body sent */
function cacheMarksSent(): int
{
    $recorded = Http::recorded()->all();
    expect($recorded)->toHaveCount(1);

    return substr_count((string) $recorded[0][0]->body(), '"cache_control"');
}

function cacheMarkReply(string $shape): Closure
{
    return fn () => $shape === 'stream'
        ? Http::response(budgetSseReply(1, true), 200, ['Content-Type' => 'text/event-stream'])
        : Http::response(budgetHttpReply(1, true));
}

it('projects a capped request exactly once per model call while it checks the request\'s cache marks', function (string $shape): void {
    Http::preventStrayRequests();
    $session = cacheMarkSession('cache-mark-once-'.$shape);
    $provider = cacheMarkProvider();
    Http::fake(cacheMarkReply($shape));

    callBudgetRun($shape, $session, cacheMarkRun());

    // The host's tool mark, the harness's system mark and its automatic one:
    // the check ran, against a request that carries marks.
    expect(cacheMarksSent())->toBe(3)
        ->and($provider->projectionCalls)->toBe(1)
        ->and($provider->sendCalls)->toBe(1);
})->with(['send', 'structured', 'stream']);

it('never sends a capped call whose projection throws, with cache marks on', function (string $shape): void {
    Http::preventStrayRequests();
    Http::fake();
    $session = cacheMarkSession('cache-mark-throw-'.$shape);
    $provider = cacheMarkProvider(throwing: true);

    try {
        callBudgetRun($shape, $session, cacheMarkRun());
        $this->fail('A projection that throws must not let the call through.');
    } catch (RunNotPermitted $error) {
        expect($error->code())->toBe('budget_input_unbounded')
            ->and($error->getMessage())->not->toContain('synthetic-projection-failure');
    }

    expect($provider->sendCalls)->toBe(0)
        ->and($provider->projectionCalls)->toBe(1);
    Http::assertNothingSent();
})->with(['send', 'structured', 'stream']);

it('decides the cache-mark limit from the request itself, so a projection that throws cannot pass the check', function (string $shape): void {
    Http::preventStrayRequests();
    // The harness keeps its own marks here, so the limit check runs. It reads
    // the request, so the throwing projection is never asked and never
    // stands in for an answer.
    $session = cacheMarkSession('cache-mark-uncapped-'.$shape);
    $provider = cacheMarkProvider(throwing: true);
    Http::fake(cacheMarkReply($shape));

    callBudgetRun($shape, $session, null);

    expect($provider->projectionCalls)->toBe(0)
        ->and(cacheMarksSent())->toBe(3);
})->with(['send', 'structured', 'stream']);
