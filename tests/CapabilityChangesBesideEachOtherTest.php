<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Fixtures\SwitchingStore;

require_once __DIR__.'/Support/AskedPayments.php';

// Two workers change the capabilities of one session at one moment. Both
// changes stand. The policy lets the tool "pay" run only with "may-pay".

beforeEach(function (): void {
    paySetUp($this);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    Gate::define(ToolAuthorizer::ABILITY, static fn (?Participant $user, Session $session, Tool $tool): bool => true);
    Gate::define('harness.tool.call', static fn (?Participant $user, Session $session, Tool $tool, array $arguments): bool => $session->capability('may-pay') !== null);
    $this->names = ['ALICE'];
});

/** @return Closure(array<string, mixed>): bool */
function capabilitiesStored(): Closure
{
    return static fn (array $payload): bool => isset($payload['capabilities']);
}

it('keeps a capability away that is taken away while another one is stored or taken away', function (string $change, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingCapability('may-pay', ['on' => true])->usingCapability('old', ['on' => true]);
    $store->beside(capabilitiesStored(), static fn () => paySession()->forgetCapability('may-pay'));
    $change === 'stored' ? paySession()->usingCapability('new', ['on' => true]) : paySession()->forgetCapability('old');
    paySession()->send('go');

    expect($this->paid)->toBe([])
        ->and(paySession()->capability('may-pay'))->toBeNull()
        ->and(paySession()->capability('new'))->toBe($change === 'stored' ? ['on' => true] : null)
        ->and(paySession()->capability('old'))->toBe($change === 'stored' ? ['on' => true] : null)
        ->and([$store->acted, $store->askedTwice])->toBe([1, 0]);
})->with(['stored', 'taken away'])->with(['database', 'redis']);

it('keeps a capability that is given while another one is stored', function (string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    $store->beside(capabilitiesStored(), static fn () => paySession()->usingCapability('may-pay', ['on' => true]));
    paySession()->usingCapability('new', ['on' => true]);
    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE'])
        ->and(paySession()->capability('new'))->toBe(['on' => true])
        ->and([$store->acted, $store->askedTwice])->toBe([1, 0]);
})->with(['database', 'redis']);

it('runs the tool only with the capability', function (bool $given, string $driver): void {
    SwitchingStore::forTheApplication($driver);
    if ($given) {
        paySession()->usingCapability('may-pay', ['on' => true]);
    }
    paySession()->send('go');

    expect($this->paid)->toBe($given ? ['ALICE'] : []);
})->with([true, false])->with(['database', 'redis']);
