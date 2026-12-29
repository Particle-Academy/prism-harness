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
// second is made right after the first is stored, before its call starts, and
// is made again once the first returns. The second answer is stored before the
// call starts, and a stored no stops a call that has not started.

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
        ->push($fixture('text-reply'))
        // The no given again is taken as well, and its turn goes on.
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

it('takes a second answer while the first is carried out, and runs a call once or, once a no is stored, not at all', function (bool $first, bool $second, array $during, array $outcomes, int $ran): void {
    $id = decisionOrderSession()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0]->approvalId;

    $inside = [];
    $listener = function () use ($id, $second, &$inside): void {
        if ($inside === []) {
            // The first answer is stored here, and its call has not started.
            $inside[] = decisionOrderDecide($id, $second);
        }
    };
    Event::listen(ToolApproved::class, $listener);
    Event::listen(ToolDenied::class, $listener);

    $leader = decisionOrderDecide($id, $first);
    expect($inside)->toBe($during);

    $follower = decisionOrderDecide($id, $second);

    $recorded = decisionOrderRecorded();
    expect($this->ran)->toBe(['search' => 1, 'weather' => $ran])
        ->and([$leader, $follower])->toBe($outcomes)
        ->and($recorded)->not->toBe([]);
    if ($first && $second) {
        expect($recorded)->not->toContain(false);
    } elseif ($first) {
        expect($recorded)->toContain(false);
    } else {
        // The no comes first, and no yes stands before a no.
        $yes = array_search(true, $recorded, true);
        expect($recorded[0])->toBeFalse()
            ->and($yes === false ? [] : array_slice($recorded, $yes))->not->toContain(false);
    }
})->with([
    'approve, approve' => [true, true, ['recorded'], ['recorded', 'recorded'], 1],
    'deny, deny' => [false, false, ['recorded'], ['recorded', 'recorded'], 0],
    // The yes is taken without effect: the no stands.
    'deny then approve' => [false, true, ['recorded'], ['recorded', 'recorded'], 0],
    // Storing the no calls the listener once more.
    'approve then deny' => [true, false, ['recorded', 'recorded'], ['recorded', 'approval_not_pending'], 0],
]);
