<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\PrismManager;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Testing\PrismFake;
use Prism\Prism\Text\Request;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\CostObserver;

require_once __DIR__.'/Support/CallBudgetFixtures.php';

// Core 0.156 stops a stream that runs past its total deadline by throwing
// PrismStreamDeadlineExceededException partway through it. The harness maps no
// exception for this: the throw must take the same path as any other provider
// failure. The run fails with the exception's class, the exception reaches the
// caller unchanged, no further step is bought, and a capped call is settled as
// failed at its reserved maximum rather than released as completed. All three
// stream paths: plain (no run context), step-by-step (a run context without a
// cost cap, StepCalls) and capped (BudgetedCalls). The deadline lands either
// at the start of the stream or after provisional text, a tool call and an
// approval request have reached the host: none of those may be recorded as a
// turn, an approval or a tool result, and the tool must not run.
it('fails the run when core stops a stream at its deadline', function (string $path, bool $afterContent): void {
    $provider = new class(callBudgetResponses('stream', true, [0.04, 0.04])) extends PrismFake
    {
        public bool $afterContent = false;

        public function stream(Request $request): Generator
        {
            $this->recorded[] = $request;
            yield new StreamStartEvent('deadline-start', time(), 'budget-model', 'anthropic');
            if ($this->afterContent) {
                $call = new ToolCall('deadline-call', 'tick', []);
                yield new TextDeltaEvent('deadline-text', time(), 'Working on it', 'deadline-message');
                yield new ToolCallEvent('deadline-tool', time(), $call, 'deadline-message');
                yield new ToolApprovalRequestEvent('deadline-approval', time(), $call, 'deadline-message', 'deadline-approval-id');
            }
            throw new PrismStreamDeadlineExceededException(300.0, 300.5);
        }
    };
    $provider->afterContent = $afterContent;
    app(PrismManager::class)->extend('anthropic', fn () => $provider, true);
    $observer = new CostObserver;
    $base = callBudgetContext(1.0);
    $run = match ($path) {
        'capped' => new RunContext($base->ledger, $base->budget, pricing: $base->pricing, observer: $observer),
        'step' => RunContext::root('deadline-step', new RunBudget(10)),
        default => null,
    };
    $session = callBudgetSession();
    $ticks = 0;
    app(ToolRegistry::class)->replace((new Tool)->as('tick')->for('Count')->using(function () use (&$ticks): string {
        $ticks++;

        return 'done';
    }), 'legacy');
    Event::fake([RunFailed::class, RunFinished::class]);

    $thrown = null;
    try {
        foreach ($session->stream('go', context: $run) as $event) {
        }
    } catch (Throwable $failure) {
        $thrown = $failure;
    }

    expect($thrown)->toBeInstanceOf(PrismStreamDeadlineExceededException::class)
        ->and($thrown->code())->toBe('stream_deadline_exceeded');
    $provider->assertCallCount(1);
    expect($session->run()['status'])->toBe('failed')
        ->and($session->run()['failure'])->toBe(PrismStreamDeadlineExceededException::class);
    Event::assertDispatched(RunFailed::class, 1);
    Event::assertNotDispatched(RunFinished::class);
    $recorded = iterator_to_array($session->thread()->messages(), false);
    expect($ticks)->toBe(0)
        ->and(array_filter($recorded, fn ($message): bool => $message instanceof AssistantMessage))->toBe([])
        ->and(array_filter($recorded, fn ($message): bool => $message instanceof ToolResultMessage))->toBe([]);
    if ($path !== 'plain') {
        expect($run->ledger->steps())->toBe(1);
    }
    if ($path === 'capped') {
        expect($observer->reservations)->toHaveCount(1)
            ->and($observer->settlements)->toHaveCount(1)
            ->and($observer->settlements[0]->outcome)->toBe('failed')
            ->and($run->ledger->reservedCostUsd())->toBe(0.0)
            ->and($run->ledger->costUsd())->toBe($observer->reservations[0]->worstCaseUsd);
    }
})->with(['plain', 'step', 'capped'])->with(['at the start' => [false], 'after content' => [true]])
    // Skipped only where the class is missing AND the installed core is a
    // numbered release before 0.156 (the prefer-lowest legs). A dev or unknown
    // core runs the test, so a missing class there fails it instead.
    ->skip(fn (): bool => ! class_exists(PrismStreamDeadlineExceededException::class)
        && preg_match('/\A[0-9]+(\.[0-9]+)*\z/', (string) InstalledVersions::getVersion('particle-academy/prism')) === 1
        && version_compare((string) InstalledVersions::getVersion('particle-academy/prism'), '0.156.0.0', '<'),
        'Requires core 0.156, which adds the stream deadline.');
