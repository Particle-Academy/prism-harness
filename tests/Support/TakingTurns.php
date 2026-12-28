<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

/** A session of its own for every use, for the participant of this name. */
function sessionOf(string $name): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => $name]))->session('chat');
}

/**
 * What the two closures give when they take turns, each in a fiber of its
 * own: each stops after every query outside a transaction, and the other goes
 * on. The second begins `$later` turns after the first, or before it when
 * the number is negative.
 *
 * @param  array{0: Closure, 1: Closure}  $work
 */
function takingTurns(array $work, int $later): array
{
    $outside = DB::transactionLevel();
    $stops = 0;
    $wait = [max(0, -$later), max(0, $later)];
    $fibers = [];
    foreach ($work as $i => $do) {
        $fibers[$i] = new Fiber(static function () use ($do, $wait, $i): mixed {
            for ($n = 0; $n < $wait[$i]; $n++) {
                Fiber::suspend();
            }

            return $do();
        });
    }
    DB::listen(static function () use (&$fibers, &$stops, $outside): void {
        if (Fiber::getCurrent() !== null && in_array(Fiber::getCurrent(), $fibers, true) && DB::transactionLevel() === $outside) {
            $stops++;
            Fiber::suspend();
        }
    });
    foreach ($fibers as $fiber) {
        $fiber->start();
    }
    while (($open = array_filter($fibers, static fn (Fiber $fiber): bool => ! $fiber->isTerminated())) !== []) {
        foreach ($open as $fiber) {
            $fiber->resume();
        }
    }
    $given = array_map(static fn (Fiber $fiber): mixed => $fiber->getReturn(), $fibers);
    $fibers = [];
    expect($stops)->toBeGreaterThan(3);

    return $given;
}

/**
 * Two conversations. In the first a call that pays ALICE is approved. In the
 * second a call that pays BOB waits, or, with `$repeated`, two calls that
 * share one id.
 */
function twoConversations(object $test, string $first, string $second, bool $repeated = false): void
{
    $test->names = ['ALICE'];
    $id = sessionOf($first)->send('the first')->pendingApprovals()[0]->approvalId;
    // decide() stores the approval and throws SessionLocked: no run acts on it yet.
    $told = null;
    $release = sessionOf($first)->holdFencedLock(30, 0);
    try {
        sessionOf($first)->decide([new ToolApprovalResponse($id, true)]);
    } catch (SessionLocked $told) {
    } finally {
        $release();
    }
    expect($told)->toBeInstanceOf(SessionLocked::class);
    $test->names = $repeated ? ['BOB', 'CARL'] : ['BOB'];
    sessionOf($second)->send('the second');
    if ($repeated) {
        repeatTheId(sessionOf($second));
    }
}

/** The second call of the stored step gets the ids of the first. */
function repeatTheId(Session $session): void
{
    $step = DB::table('harness_thread_messages')->where('thread_id', $session->thread()->getKey())->where('type', 'assistant')->first();
    DB::table('harness_thread_messages')->where('id', $step->id)->update(['payload' => str_replace(['fc_2', 'call_2'], ['fc_1', 'call_1'], $step->payload)]);
}
