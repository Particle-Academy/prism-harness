<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Skills\SkillRegistry;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

// A tool a skill holds back is offered only once the skill is read. A host's
// step that calls it, approved and resumed, never runs it: the step has no
// offer record the harness can verify. The control: read in the parking run,
// the same tool, approved, runs once.

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/g391-skills'));
    foreach ([ToolRegistry::class, AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
        app()->forgetInstance($bound);
    }
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'booking']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['booking']);
    // travel declares booking: held until travel is read.
    config()->set('prism-harness.agent.modes.chat.skills', ['travel']);
    $this->ran = ['search' => 0, 'booking' => 0];
    $ran = &$this->ran;
    foreach (array_keys($this->ran) as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('The '.$name.' tool.')->withStringParameter('query', 'Query')
            ->using(function (string $query) use (&$ran, $name): string {
                $ran[$name]++;

                return $name.' done';
            }));
    }
});

function heldToolSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** A fresh process: nothing the parking run resolved is still in memory. */
function heldToolFreshProcess(): void
{
    foreach ([ModeRegistry::class, AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
        app()->forgetInstance($bound);
    }
}

/** @return list<mixed> every stored result of the held tool */
function heldToolResults(): array
{
    $results = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        foreach (json_decode((string) $row->payload, true)['tool_results'] ?? [] as $result) {
            if (($result['tool_name'] ?? null) === 'booking') {
                $results[] = $result['result'];
            }
        }
    }

    return $results;
}

/** One run that never reads travel (booking is not offered), then the host's step calling booking. */
function heldToolHostStep(): void
{
    G360::text('Hello.');
    heldToolSession()->send('hi');
    heldToolSession()->thread()->record([new AssistantMessage('', [new ToolCall('h1', 'booking', ['query' => 'Rome'], 'h1')], [],
        [new ToolApprovalRequest('apr_h1', 'h1')])]);
}

it('never runs a held tool a host step calls, approved and resumed in a fresh process', function (array $skillsAtResume): void {
    heldToolHostStep();
    expect(G360::offered(0))->not->toContain('booking');
    config()->set('prism-harness.agent.modes.chat.skills', $skillsAtResume);
    G360::text('Booked.');
    heldToolFreshProcess();

    $refused = null;
    try {
        heldToolSession()->approve('apr_h1');
    } catch (RunNotPermitted $e) {
        $refused = $e;
    }

    expect($refused)->toBeInstanceOf(RunNotPermitted::class)
        ->and($refused?->code())->toBe('offer_probe_required')
        ->and($this->ran['booking'])->toBe(0)
        ->and(heldToolResults())->toBe([])
        // No provider request after the refusal.
        ->and(Http::recorded())->toHaveCount(1);
})->with([
    'the registered runtime, booking still held' => [['travel']],
    'a runtime with no skills, booking not held' => [[]],
]);

it('runs the held tool once when the parking run read its skill, approved in a fresh process', function (): void {
    G360::calls([['skill_read', ['skill' => 'travel', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    G360::text('Booked.');
    $parked = heldToolSession()->send('go');
    expect($parked->awaitingApproval())->toBeTrue()
        ->and(G360::offered(0))->not->toContain('booking')
        ->and(G360::offered(1))->toContain('booking');
    heldToolFreshProcess();

    // The step it parked on records the skill it read, bound into its offer digest.
    $step = heldToolSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->get()
        ->first(fn ($row): bool => ($row->payload['tool_approval_requests'] ?? []) !== []);
    expect($step->payload[Thread::SKILLS_READ] ?? null)->toBe(['travel'])
        ->and(Thread::offerDigest($step->payload))->toBe(hash('sha256', (string) json_encode([$step->payload[Thread::UNSUPPLIED_AT_PARK],
            $step->payload['harness_tool_names'], ['travel']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    heldToolFreshProcess();

    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(1)
        ->and(heldToolResults())->toBe(['booking done']);
});

it('keeps the offer digest of a step with no skills read as the two-element record', function (): void {
    // The vectors every earlier park was stamped with are unchanged.
    expect(Thread::offerDigest(['harness_unsupplied' => [['tool_call_id' => 'c1', 'approval_id' => null]], 'harness_tool_names' => ['alpha']]))
        ->toBe(hash('sha256', '[[{"approval_id":null,"tool_call_id":"c1"}],["alpha"]]'))
        ->and(Thread::offerDigest([]))->toBe(hash('sha256', '[null,null]'))
        ->and(Thread::offerDigest(['harness_unsupplied' => [], 'harness_tool_names' => ['alpha']]))
        ->toBe(hash('sha256', '[[],["alpha"]]'))
        ->and(Thread::offerDigest(['harness_unsupplied' => [], 'harness_tool_names' => ['alpha'], 'harness_skills_read' => ['travel']]))
        ->toBe(hash('sha256', '[[],["alpha"],["travel"]]'));
});

// The executing runtime applies its OWN current offer, holds included, to
// every park, including one a runtime with another configuration made and
// recorded truthfully: a tool its skills hold back runs only if one of ITS
// skills declaring that tool was read in the run that parked the step.

/** @return list<mixed> every stored result of the held tool, by text */
function heldToolOutcomes(): array
{
    return heldToolResults();
}

it('never runs a held tool a runtime without the skill offered and parked on, approved by a runtime that holds it', function (): void {
    // The parking runtime has no skills: booking is offered, not held.
    config()->set('prism-harness.agent.modes.chat.skills', []);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    expect($parked->awaitingApproval())->toBeTrue()
        ->and(G360::offered(0))->toContain('booking');

    // The executing runtime holds booking behind travel, never read.
    config()->set('prism-harness.agent.modes.chat.skills', ['travel']);
    heldToolFreshProcess();
    G360::text('Done.');
    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(0)
        ->and(heldToolOutcomes())->toBe(['Tool call was not run because its tool is not offered'])
        ->and(heldToolSession()->thread()->pendingApprovalIds())->toBe([]);
});

it('never releases a held tool by a skill the executing runtime does not declare for it', function (): void {
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills'));
    foreach ([AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
        app()->forgetInstance($bound);
    }
    // The parking runtime holds booking behind its own skill, other, and reads it.
    config()->set('prism-harness.agent.modes.chat.skills', ['other']);
    G360::calls([['skill_read', ['skill' => 'other', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    expect($parked->awaitingApproval())->toBeTrue()
        ->and(G360::offered(1))->toContain('booking');

    // The executing runtime holds booking behind travel, which was never read.
    config()->set('prism-harness.agent.modes.chat.skills', ['travel']);
    heldToolFreshProcess();
    G360::text('Done.');
    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(0)
        ->and(heldToolOutcomes())->toBe(['Tool call was not run because its tool is not offered']);
});

it('runs a held tool once when the executing runtime declares it under the skill the parking run read, beside one it does not', function (): void {
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills'));
    foreach ([AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
        app()->forgetInstance($bound);
    }
    config()->set('prism-harness.agent.modes.chat.skills', ['other']);
    G360::calls([['skill_read', ['skill' => 'other', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');

    // The executing runtime declares booking under both; other was read.
    config()->set('prism-harness.agent.modes.chat.skills', ['travel', 'other']);
    heldToolFreshProcess();
    G360::text('Done.');
    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(1)
        ->and(heldToolOutcomes())->toBe(['booking done']);
});

it('refuses to resume a step whose recorded skill reads were edited in the store, and runs nothing', function (array $edited): void {
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills'));
    heldToolFreshProcess();
    config()->set('prism-harness.agent.modes.chat.skills', ['other']);
    G360::calls([['skill_read', ['skill' => 'other', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    $step = heldToolSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->get()
        ->first(fn ($row): bool => ($row->payload['tool_approval_requests'] ?? []) !== []);
    expect($step->payload[Thread::SKILLS_READ] ?? null)->toBe(['other']);
    // Edited directly in the store: claims travel was read too.
    $step->forceFill(['payload' => [...$step->payload, Thread::SKILLS_READ => $edited]])->save();
    config()->set('prism-harness.agent.modes.chat.skills', ['travel']);
    heldToolFreshProcess();
    G360::text('Done.');

    $refused = null;
    try {
        heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);
    } catch (RunNotPermitted $e) {
        $refused = $e;
    }

    expect($refused?->code())->toBe('offer_probe_required')
        ->and($this->ran['booking'])->toBe(0)
        ->and(heldToolResults())->toBe([]);
})->with([
    'a skill added' => [['other', 'travel']],
    'a skill swapped' => [['travel']],
]);
