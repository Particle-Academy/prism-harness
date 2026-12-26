<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';

// The application's policies are asked right before each call, about the
// session as it is then: a permission withdrawn, or a mode switched, while an
// earlier call runs stops the next one.

const WITHDRAWN = 'Tool call was not run because its tool is not offered';

beforeEach(function (): void {
    paySetUp($this);
    $modes = config('prism-harness.agent.modes');
    config()->set('prism-harness.agent.modes', [...$modes, 'plan' => $modes['chat']]);
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    $this->may = true;
    $this->asked = 0;
    $test = $this;
    Gate::define(ToolAuthorizer::ABILITY, function (?Participant $user, Session $session, Tool $tool) use ($test): bool {
        $test->asked++;

        return $test->may instanceof Throwable ? throw $test->may : $test->may;
    });
});

/** A tool class with a public method of its own. */
final class WithdrawnOwnTool extends Tool
{
    public function ownMethod(): string
    {
        return 'its own';
    }
}

/** Puts one in the place of the tool "pay". */
function withdrawnOwnTool(object $test): void
{
    app(ToolRegistry::class)->register((new WithdrawnOwnTool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid[] = $to;
        [$during, $test->during] = [$test->during, null];
        if ($during !== null) {
            $during();
        }

        return "PAID {$to}";
    }));
}

dataset('withdrawn', ['withdrawn' => [true], 'not withdrawn' => [false]]);

it('does not run an approved call whose permission is withdrawn while the one before it runs', function (string $way, bool $withdrawn): void {
    [$alice, $bob] = payAsk();
    $this->during = fn () => $this->may = ! $withdrawn;

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe($withdrawn ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $withdrawn ? WITHDRAWN : 'PAID BOB']);
})->with(['decide()', 'streamDecision()'])->with('withdrawn');

it('does not run the call later when the permission is given back', function (string $way): void {
    [$alice, $bob] = payAsk();
    $this->during = fn () => $this->may = false;
    payAnswer($way, [[$alice, true], [$bob, true]]);
    $this->may = true;

    $told = payAnswer($way, [[$bob, true]]);
    paySession()->send('last');

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$bob => 'call_answered'])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => WITHDRAWN]);
})->with(['decide()', 'streamDecision()']);

it('does not run a call nobody has to approve when its permission is withdrawn while the one before it runs', function (bool $withdrawn): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->during = fn () => $this->may = ! $withdrawn;

    paySession()->send('go');

    expect($this->paid)->toBe($withdrawn ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $withdrawn ? WITHDRAWN : 'PAID BOB']);
})->with('withdrawn');

it('does not run a call of a tool class with methods of its own when its permission is withdrawn', function (bool $withdrawn): void {
    withdrawnOwnTool($this);
    [$alice, $bob] = payAsk();
    $this->during = fn () => $this->may = ! $withdrawn;

    expect(payAnswer('decide()', [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe($withdrawn ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(payTold($this)['call_2'])->toBe($withdrawn ? WITHDRAWN : 'PAID BOB');
})->with('withdrawn');

it('asks the policy once for the offer and once before each call', function (): void {
    [$alice, $bob] = payAsk();
    $this->asked = 0;
    payAnswer('decide()', [[$alice, true], [$bob, true]]);

    expect($this->paid)->toBe(['ALICE', 'BOB'])->and($this->asked)->toBe(3);
});

it('does not run an approved call while its policy cannot be asked, and gives the application the error', function (string $way): void {
    [$alice, $bob] = payAsk();
    $this->during = fn () => $this->may = new RuntimeException('The policy store is away.');

    $told = payAnswer($way, [[$alice, true], [$bob, true]]);
    expect($told?->getMessage())->toBe('The policy store is away.')
        ->and($this->paid)->toBe(['ALICE']);

    $this->may = true;
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB'])
        ->and(json_encode(end($this->requests)))->not->toContain('The policy store is away.');
})->with(['decide()', 'streamDecision()']);

it('keeps an approval when a check throws, and the call runs when it is approved again', function (string $ability, string $way): void {
    if ($ability === ToolAuthorizer::CALL_ABILITY) {
        Gate::define($ability, fn (): bool => $this->may instanceof Throwable ? throw $this->may : true);
        Gate::define(ToolAuthorizer::ABILITY, static fn (): bool => true);
        app()->forgetInstance(ToolAuthorizer::class);
        app()->forgetInstance(AgentRuntime::class);
    }
    [$alice, $bob] = payAsk();
    $this->during = fn () => $this->may = new RuntimeException('The policy store is away.');

    expect(payAnswer($way, [[$alice, true], [$bob, true]])?->getMessage())->toBe('The policy store is away.')
        ->and($this->paid)->toBe(['ALICE']);
    $this->may = true;

    expect(payAnswer($way, [[$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB']);

    payAnswer($way, [[$bob, true]]);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB']);
})->with([ToolAuthorizer::ABILITY, ToolAuthorizer::CALL_ABILITY])->with(['decide()', 'streamDecision()']);

it('does not run an approved call of a tool class with methods of its own whose policy cannot be asked, and gives the application the error', function (): void {
    withdrawnOwnTool($this);
    [$alice, $bob] = payAsk();
    Exceptions::fake();
    $this->during = fn () => $this->may = new RuntimeException('The policy store is away.');

    expect(payAnswer('decide()', [[$alice, true], [$bob, true]])?->getMessage())->toBe('The policy store is away.')
        ->and($this->paid)->toBe(['ALICE']);
    Exceptions::assertNothingReported();
    $this->may = true;
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this)['call_2'])->toBe('PAID BOB');
});

it('asks a policy about the mode the session has at the call', function (?string $agent, string $ability, bool $switched): void {
    $session = static function () use ($agent): Session {
        app()->forgetInstance(PrismHarness::class);
        $harness = app(PrismHarness::class);

        return ($agent === null ? $harness : $harness->forAgent($agent))->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    };
    if ($agent !== null) {
        config()->set('prism-harness.agents.'.$agent, ['owner' => $agent, 'modes' => config('prism-harness.agent.modes'), 'default' => 'chat', 'provider' => 'openai', 'model' => 'gpt-4o']);
        app(ToolRegistry::class)->forAgent($agent)->register(app(ToolRegistry::class)->resolve(['pay'], paySession())['pay'], $agent);
    }
    Gate::define(ToolAuthorizer::ABILITY, static fn (): bool => true);
    Gate::define($ability, static fn (?Participant $user, Session $session): bool => $session->mode() !== 'plan');
    [$alice, $bob] = $session()->send('go')->pendingApprovals();
    $this->during = fn () => $switched ? $session()->usingMode('plan') : null;

    $session()->decide([new ToolApprovalResponse($alice->approvalId, true), new ToolApprovalResponse($bob->approvalId, true)]);

    expect($this->paid)->toBe($switched ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(payTold($this)['call_2'])->toContain($switched ? ($ability === ToolAuthorizer::ABILITY ? WITHDRAWN : 'The host application refused this call with these arguments.') : 'PAID BOB');
})->with(['the general agent' => [null], 'a named agent' => ['support']])
    ->with([ToolAuthorizer::ABILITY, ToolAuthorizer::CALL_ABILITY])
    ->with(['switched to plan' => [true], 'not switched' => [false]]);

it('asks a policy about the mode switched to during the run when the short-lived state is lost since', function (string $ability): void {
    Gate::define(ToolAuthorizer::ABILITY, static fn (): bool => true);
    Gate::define($ability, static fn (?Participant $user, Session $session): bool => $session->mode() !== 'plan');
    [$alice, $bob] = payAsk();
    $lost = false;
    $this->during = function () use (&$lost): void {
        paySession()->usingMode('plan');
        $store = app(SessionStoreManager::class)->ephemeral();
        $store->forget(paySession()->key().':ephemeral');
        $store->forget(paySession()->key());
        $lost = $store->get(paySession()->key().':ephemeral') === null;
    };

    expect(payAnswer('decide()', [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($lost)->toBeTrue()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_2'])->toContain($ability === ToolAuthorizer::ABILITY ? WITHDRAWN : 'The host application refused this call with these arguments.');
})->with([ToolAuthorizer::ABILITY, ToolAuthorizer::CALL_ABILITY]);
