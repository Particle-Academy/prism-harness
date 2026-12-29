<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// decide(), approve() and deny() store the answer before they wait for the
// session. When another request holds it, the caller gets SessionLocked, the
// answer is kept, and the next turn acts on it once. The first answer to a
// question stands: a yes given after a no runs nothing.
//
// And the tool gate and the plan honour the FIRST recorded answer for an
// approval id, so a thread that holds two answers never runs a mode-gated call
// its first answer denied. (The replayed history folds decisions as the shared
// thread-rows corpus pins, keeping the later one; the gate refuses the call.)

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

function decisionLockSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function decisionLockRowCount(): int
{
    return Thread::query()->firstOrFail()->storedMessages()->count();
}

/** @return array<string, callable(Session, string): mixed> */
function decisionLockPaths(): array
{
    return [
        'approve' => fn (Session $session, string $id): mixed => $session->approve($id),
        'deny' => fn (Session $session, string $id): mixed => $session->deny($id, 'no'),
        'decide' => fn (Session $session, string $id): mixed => $session->decide([new ToolApprovalResponse($id, true)]),
    ];
}

it('stores the answer and runs nothing while another holder has the session lock; the next turn acts on it once', function (string $path): void {
    $pending = decisionLockSession()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $rows = decisionLockRowCount();
    $caught = null;

    decisionLockSession()->lock(function () use ($path, $pending, &$caught): void {
        try {
            decisionLockPaths()[$path](decisionLockSession(), $pending->approvalId);
        } catch (Throwable $failure) {
            $caught = $failure;
        }
    }, waitSeconds: 0);

    expect($caught)->toBeInstanceOf(SessionLocked::class)
        ->and(decisionLockRowCount())->toBe($rows + 1)
        ->and(decisionLockSession()->thread()->pendingApprovalIds())->toBe([])
        ->and(Http::recorded())->toHaveCount(1)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // The person's answer is kept, and the next turn acts on it.
    $runs = $path === 'deny' ? 0 : 1;
    $resumed = decisionLockSession()->send('');

    expect($resumed->awaitingApproval())->toBeFalse()
        ->and($this->ran)->toBe(['search' => 1, 'weather' => $runs]);

    // A further turn runs nothing, and neither does a yes behind the no.
    if ($path === 'deny') {
        try {
            decisionLockSession()->approve($pending);
        } catch (ApprovalNotPending) {
            // Refused aloud, or taken without effect: the no stands.
        }
    } else {
        decisionLockSession()->send('');
    }

    expect($this->ran)->toBe(['search' => 1, 'weather' => $runs]);
})->with(['approve', 'deny', 'decide']);

it('never runs a call whose first recorded answer denied it, though a later one approved it', function (string $resume): void {
    $session = decisionLockSession();
    $pending = $session->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $runId = $session->run()['id'] ?? null;

    // Two answers for one id, as two racing requests wrote them before the
    // check moved under the lock: a denial, then an approval.
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($pending->approvalId, false, 'no')])], $runId);
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($pending->approvalId, true)])], $runId);

    $thread = decisionLockSession()->thread();
    expect($thread->approvalDecisions())->toBe([$pending->approvalId => false])
        ->and($thread->approvedCallsAwaitingResult('weather', CanonicalJson::digest(['city' => 'Detroit'])))->toBe(0);

    // Continued the way a decision resumes a run: an empty prompt.
    if ($resume === 'send') {
        decisionLockSession()->send('');
    } else {
        iterator_to_array(decisionLockSession()->streamSteps(''), false);
    }

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0]);
})->with(['send', 'streamSteps']);
