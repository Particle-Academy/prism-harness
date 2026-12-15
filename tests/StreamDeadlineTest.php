<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\PrismManager;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Testing\PrismFake;
use Prism\Prism\Text\Request;
use Tests\Fixtures\CostObserver;

require_once __DIR__.'/Support/CallBudgetFixtures.php';

// Core 0.156 stops a stream that runs past its total deadline by throwing
// PrismStreamDeadlineExceededException partway through it. The harness maps no
// exception for this: the throw must take the same path as any other provider
// failure. The run fails with the exception's class, the exception reaches the
// caller unchanged, no further step is bought, and a capped call is settled as
// failed at its reserved maximum rather than released as completed.
it('fails the run when core stops a stream at its deadline', function (bool $capped): void {
    $provider = new class(callBudgetResponses('stream', true, [0.04, 0.04])) extends PrismFake
    {
        public function stream(Request $request): Generator
        {
            $this->recorded[] = $request;
            yield new StreamStartEvent('deadline-start', time(), 'budget-model', 'anthropic');
            throw new PrismStreamDeadlineExceededException(300.0, 300.5);
        }
    };
    app(PrismManager::class)->extend('anthropic', fn () => $provider, true);
    $observer = new CostObserver;
    $base = callBudgetContext(1.0);
    $run = new RunContext($base->ledger, $base->budget, pricing: $base->pricing, observer: $observer);
    $session = callBudgetSession();
    Event::fake([RunFailed::class, RunFinished::class]);

    $thrown = null;
    try {
        foreach ($session->stream('go', context: $capped ? $run : null) as $event) {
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
    if ($capped) {
        expect($run->ledger->steps())->toBe(1)
            ->and($observer->reservations)->toHaveCount(1)
            ->and($observer->settlements)->toHaveCount(1)
            ->and($observer->settlements[0]->outcome)->toBe('failed')
            ->and($run->ledger->reservedCostUsd())->toBe(0.0)
            ->and($run->ledger->costUsd())->toBe($observer->reservations[0]->worstCaseUsd);
    }
})->with([
    'capped' => [true],
    'uncapped' => [false],
])->skip(fn (): bool => ! class_exists(PrismStreamDeadlineExceededException::class), 'Requires core 0.156, which adds the stream deadline.');
