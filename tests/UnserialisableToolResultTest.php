<?php

declare(strict_types=1);

// A tool whose result cannot be serialised (bytes that are not UTF-8, in its
// text, in a ToolOutput's result or in an artifact's metadata) is recorded as
// the tool FAILING, with one fixed message, and nothing of the value is
// stored or sent: never left standing as a started call (read back as
// interrupted), never a run that fails after the tool ran. Output-only
// checks: the stored rows and the requests the model received.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolOutput;
use Tests\Support\G360;

const UNSERIALISABLE_TEXT = "The tool's result could not be serialised, so it was not recorded.";

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['bad']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class] as $class) {
        app()->forgetInstance($class);
    }
});

/** @return list<array{type: string, payload: array<string, mixed>, raw: string}> */
function unserialisableRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()
        ->map(fn ($row): array => ['type' => $row->type, 'payload' => json_decode((string) $row->payload, true), 'raw' => (string) $row->payload])->all();
}

function unserialisableTool(mixed $returns, bool $concurrent = false): Tool
{
    $tool = (new Tool)->as('bad')->for('Bad.')->withStringParameter('x', 'X')->using(fn (string $x): mixed => $returns);

    return $concurrent ? $tool->concurrent() : $tool;
}

/** The results stored for the call, and whether any stored or sent byte carries the value. */
function unserialisableOutcome(): array
{
    $results = [];
    $journal = false;
    foreach (unserialisableRows() as $row) {
        foreach ($row['payload']['tool_results'] ?? [] as $result) {
            $results[] = $result['result'];
        }
        $journal = $journal || isset($row['payload']['harness_journal']);
    }
    $leaked = str_contains(implode('', array_column(unserialisableRows(), 'raw')), 'LEAK')
        || collect(Http::recorded())->contains(fn ($pair): bool => str_contains((string) $pair[0]->body(), 'LEAK'));

    return ['results' => $results, 'standing' => $journal, 'leaked' => $leaked];
}

it('records a result that cannot be serialised as the tool failing, with a fixed message, and carries on', function (mixed $returns): void {
    app(ToolRegistry::class)->register(unserialisableTool($returns));
    G360::calls([['bad', ['x' => 'a']]]);
    G360::text('Done.');
    G360::session()->send('Go.');

    expect(unserialisableOutcome())->toBe(['results' => [UNSERIALISABLE_TEXT], 'standing' => false, 'leaked' => false])
        ->and(collect(G360::lastRequest()['input'] ?? [])->pluck('output')->filter()->values()->all())->toBe([UNSERIALISABLE_TEXT])
        ->and(G360::threadText())->toContain('Done.');
})->with([
    'text that is not UTF-8' => ["LEAK \xB1\x31"],
    'a ToolOutput whose result is not UTF-8' => [new ToolOutput("LEAK \xB1\x31")],
    'an artifact whose metadata is not UTF-8' => [new ToolOutput('fine', [new Artifact('ZGF0YQ==', 'text/plain', ['note' => "LEAK \xB1\x31"])])],
]);

it('stores the same outcome for a concurrent tool, which the harness does not wrap', function (): void {
    // In this process: the tool runs as it would in a worker.
    config()->set('concurrency.default', 'sync');
    app(ToolRegistry::class)->register(unserialisableTool("LEAK \xB1\x31", concurrent: true));
    G360::calls([['bad', ['x' => 'a']]]);
    G360::text('Done.');
    $thrown = null;
    try {
        G360::session()->send('Go.');
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // The stored outcome is the tool failing; core itself then cannot encode
    // the value for the next request, so the run ends there, sending nothing.
    expect(unserialisableOutcome())->toBe(['results' => [UNSERIALISABLE_TEXT], 'standing' => false, 'leaked' => false])
        ->and($thrown)->not->toBeNull()
        ->and(Http::recorded())->toHaveCount(1);
});

it('records an approved call whose result cannot be serialised as the tool failing', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['bad']);
    app(ToolRegistry::class)->register(unserialisableTool("LEAK \xB1\x31"));
    G360::calls([['bad', ['x' => 'a']]]);
    G360::session()->send('Go.');
    $approval = collect(unserialisableRows())->firstWhere('type', 'assistant')['payload']['tool_approval_requests'][0]['approval_id'];
    G360::text('Done.');
    try {
        G360::session()->decide([new ToolApprovalResponse($approval, true)]);
    } catch (Throwable) {
    }

    expect(unserialisableOutcome())->toBe(['results' => [UNSERIALISABLE_TEXT], 'standing' => false, 'leaked' => false])
        ->and(G360::threadText())->toContain('Done.');
});
