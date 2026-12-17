<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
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
    foreach ([AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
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

    heldToolSession()->approve($parked->pendingApprovals()[0]->approvalId);

    expect($this->ran['booking'])->toBe(1)
        ->and(heldToolResults())->toBe(['booking done']);
});
