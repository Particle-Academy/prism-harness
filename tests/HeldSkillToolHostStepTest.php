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
    $travel = ['skill' => 'travel', 'declaration' => hash('sha256', '["booking"]')];
    expect($step->payload[Thread::SKILLS_READ] ?? null)->toBe([$travel])
        ->and(Thread::offerDigest($step->payload))->toBe(hash('sha256', (string) json_encode([$step->payload[Thread::UNSUPPLIED_AT_PARK],
            $step->payload['harness_tool_names'], [['declaration' => $travel['declaration'], 'skill' => 'travel']]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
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
        ->and(Thread::offerDigest(['harness_unsupplied' => [], 'harness_tool_names' => ['alpha'],
            'harness_skills_read' => [['skill' => 'travel', 'declaration' => hash('sha256', '["booking"]')]]]))
        ->toBe(hash('sha256', '[[],["alpha"],[{"declaration":"'.hash('sha256', '["booking"]').'","skill":"travel"}]]'));
});

it('digests a skill\'s declaration as its sorted, de-duplicated tool names', function (): void {
    expect(Thread::declarationDigest(['booking']))->toBe(hash('sha256', '["booking"]'))
        ->and(Thread::declarationDigest(['booking']))->toBe('ff0601ab34e6419ef2e689a3c2135199e908447a7ec8ff7950147a1dadca1fcf')
        ->and(Thread::declarationDigest(['search', 'booking', 'search']))->toBe(hash('sha256', '["booking","search"]'))
        ->and(Thread::declarationDigest(['search', 'booking', 'search']))->toBe('69562b4a03fd8d1918f9edb5001989814ec612de2789f25a69162ff4c31f53d3')
        ->and(Thread::declarationDigest([]))->toBe('4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945')
        ->and(Thread::declarationDigest(['travel.book', 'Booking', 'booking']))->toBe(hash('sha256', '["Booking","booking","travel.book"]'));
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

it('refuses to resume a step whose recorded skill reads were edited in the store, and runs nothing', function (string $edit): void {
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills'));
    heldToolFreshProcess();
    config()->set('prism-harness.agent.modes.chat.skills', ['other']);
    G360::calls([['skill_read', ['skill' => 'other', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    $step = heldToolSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->get()
        ->first(fn ($row): bool => ($row->payload['tool_approval_requests'] ?? []) !== []);
    $booking = hash('sha256', '["booking"]');
    expect($step->payload[Thread::SKILLS_READ] ?? null)->toBe([['skill' => 'other', 'declaration' => $booking]]);
    // Edited directly in the store: claims travel was read, or another declaration.
    $edited = match ($edit) {
        'added' => [['skill' => 'other', 'declaration' => $booking], ['skill' => 'travel', 'declaration' => $booking]],
        'swapped' => [['skill' => 'travel', 'declaration' => $booking]],
        'redeclared' => [['skill' => 'other', 'declaration' => hash('sha256', '["booking","search"]')]],
        'names only' => ['other', 'travel'],
    };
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
    'a skill added' => 'added',
    'a skill swapped' => 'swapped',
    'a declaration changed' => 'redeclared',
    'names without declarations' => 'names only',
]);

// A skill releases a held tool only with the declaration it had when it was
// read: a skill of the same name declaring other tools, or one whose file
// changed between the park and the resume, releases nothing.

it('never releases a held tool by a same-name skill whose declaration at the park was different', function (): void {
    // The parking runtime's travel declares search only: booking is not held there.
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills-alt'));
    heldToolFreshProcess();
    G360::calls([['skill_read', ['skill' => 'travel', 'path' => 'NOTES.md']]]);
    G360::calls([['booking', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    expect($parked->awaitingApproval())->toBeTrue()
        ->and(G360::offered(0))->toContain('booking');

    // The executing runtime's travel declares booking.
    app()->instance(SkillRegistry::class, new SkillRegistry(__DIR__.'/Fixtures/held-skills'));
    heldToolFreshProcess();
    G360::text('Done.');
    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(0)
        ->and(heldToolOutcomes())->toBe(['Tool call was not run because its tool is not offered'])
        ->and(G360::offered(count(Http::recorded()) - 1))->not->toContain('booking');
});

it('never releases a held tool by a skill whose file changed between the park and the resume', function (string $change): void {
    $dir = sys_get_temp_dir().'/held-skills-'.bin2hex(random_bytes(6));
    mkdir($dir.'/travel', 0777, true);
    copy(__DIR__.'/Fixtures/held-skills/travel/SKILL.md', $dir.'/travel/SKILL.md');
    copy(__DIR__.'/Fixtures/held-skills/travel/NOTES.md', $dir.'/travel/NOTES.md');
    try {
        app()->instance(SkillRegistry::class, new SkillRegistry($dir));
        heldToolFreshProcess();
        G360::calls([['skill_read', ['skill' => 'travel', 'path' => 'NOTES.md']]]);
        G360::calls([['booking', ['query' => 'Paris']]]);
        $parked = heldToolSession()->send('go');
        expect(G360::offered(1))->toContain('booking');

        $skill = (string) file_get_contents($dir.'/travel/SKILL.md');
        file_put_contents($dir.'/travel/SKILL.md', match ($change) {
            'a tool added' => str_replace("  - booking\n", "  - booking\n  - search\n", $skill),
            'unchanged' => $skill,
        });
        app()->instance(SkillRegistry::class, new SkillRegistry($dir));
        heldToolFreshProcess();
        G360::text('Done.');
        heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

        expect($this->ran['booking'])->toBe($change === 'unchanged' ? 1 : 0)
            ->and(heldToolOutcomes())->toBe([$change === 'unchanged' ? 'booking done' : 'Tool call was not run because its tool is not offered']);
    } finally {
        foreach (['SKILL.md', 'NOTES.md'] as $file) {
            @unlink($dir.'/travel/'.$file);
        }
        @rmdir($dir.'/travel');
        @rmdir($dir);
    }
})->with(['a tool added' => 'a tool added', 'the control, unchanged' => 'unchanged']);

// A runtime with no holds parks on another gated call, its stored offer
// naming booking. The executing runtime holds booking behind travel, never
// read: the continuation never offers booking, and a call to it never runs.

it('never offers or runs a tool the executing runtime holds, when a runtime with no holds parked on another call', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'booking']);
    config()->set('prism-harness.agent.modes.chat.skills', []);
    G360::calls([['search', ['query' => 'Paris']]]);
    $parked = heldToolSession()->send('go');
    expect($parked->awaitingApproval())->toBeTrue()
        ->and(G360::offered(0))->toContain('booking');

    config()->set('prism-harness.agent.modes.chat.skills', ['travel']);
    heldToolFreshProcess();
    G360::calls([['booking', ['query' => 'Paris']]]);
    G360::text('Done.');
    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran)->toBe(['search' => 1, 'booking' => 0])
        ->and(G360::offered(1))->toContain('search')
        ->and(G360::offered(1))->not->toContain('booking');
    foreach (range(1, count(Http::recorded()) - 1) as $request) {
        expect(G360::offered($request))->not->toContain('booking');
    }
});

it('answers a held tool the model calls before its skill is read in the run, and never parks on it', function (): void {
    G360::calls([['booking', ['query' => 'Paris']]]);
    G360::text('Ok.');

    $response = heldToolSession()->send('go');

    $results = heldToolResults();
    expect($response->awaitingApproval())->toBeFalse()
        ->and($response->pendingApprovals())->toBe([])
        ->and(heldToolSession()->thread()->pendingApprovalIds())->toBe([])
        ->and($this->ran['booking'])->toBe(0)
        ->and(G360::offered(0))->not->toContain('booking')
        // Answered in the same run: the model is sent the answer, once.
        ->and(Http::recorded())->toHaveCount(2)
        ->and($results)->toBe(['Tool (booking) not found'])
        ->and(array_values(G360::outputs()))->toBe($results);
});
