<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Tests\Fixtures\Participant;

// Two decisions on one approval id, in every order, with the order FORCED: the
// second is made while the first holds the session lock (inside it, after its
// pending check), is refused there with SessionLocked having written nothing,
// and is retried once the first returns. The same four orders are pinned in the
// TypeScript and Python ports.
//
// One row differs from the ports, by design of this entry point: approve()
// records AND resumes inside one locked section, so the approved call has run
// before any later decision can take the lock. A deny that follows finds
// nothing pending or revocable. The ports' recordApproval() records only, so
// there a deny that follows still revokes the approve (any deny is final).

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = ['search' => 0, 'weather' => 0];
    $ran = &$this->ran;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('search')->for('Search.')->withStringParameter('query', 'Query')
            ->using(function (string $query) use (&$ran): string {
                $ran['search']++;

                return 'The tigers game is today at 3pm in detroit';
            }),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran['weather']++;

                return 'The weather will be 75 and sunny';
            }),
    ]);

    $fixture = fn (string $name): string => (string) file_get_contents(__DIR__.'/Fixtures/openai/'.$name.'.json');
    Http::fakeSequence()
        ->push($fixture('tool-calls'))
        ->push($fixture('after-tools'))
        ->push($fixture('text-reply'))
        ->push($fixture('text-reply'));
});

function decisionOrderSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function decisionOrderDecide(string $id, bool $approved): string
{
    try {
        $approved ? decisionOrderSession()->approve($id) : decisionOrderSession()->deny($id, 'no');

        return 'recorded';
    } catch (ApprovalNotPending) {
        return 'approval_not_pending';
    } catch (SessionLocked) {
        return 'session_locked';
    }
}

/** @return list<bool> every decision stored on the thread, in order */
function decisionOrderRecorded(): array
{
    $recorded = [];
    foreach (decisionOrderSession()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolApprovalResponses as $decision) {
                $recorded[] = $decision->approved;
            }
        }
    }

    return $recorded;
}

it('serialises two decisions on one approval id, and a deny never follows a call that ran', function (bool $first, bool $second, array $outcomes, array $recorded, int $ran): void {
    $id = decisionOrderSession()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0]->approvalId;

    $inside = [];
    $listener = function () use ($id, $second, &$inside): void {
        if ($inside === []) {
            // The leader holds the lock here, past its pending check.
            $inside[] = decisionOrderDecide($id, $second);
        }
    };
    Event::listen(ToolApproved::class, $listener);
    Event::listen(ToolDenied::class, $listener);

    $leader = decisionOrderDecide($id, $first);
    // The follower, made while the leader held the lock, wrote nothing.
    expect($inside)->toBe(['session_locked']);

    $follower = decisionOrderDecide($id, $second);

    expect([$leader, $follower])->toBe($outcomes)
        ->and(decisionOrderRecorded())->toBe($recorded)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => $ran]);
})->with([
    'approve, approve' => [true, true, ['recorded', 'approval_not_pending'], [true], 1],
    'deny, deny' => [false, false, ['recorded', 'approval_not_pending'], [false], 0],
    'deny then approve' => [false, true, ['recorded', 'approval_not_pending'], [false], 0],
    // approve() ran the call inside its own lock; nothing is left to revoke.
    'approve then deny' => [true, false, ['recorded', 'approval_not_pending'], [true], 1],
]);
