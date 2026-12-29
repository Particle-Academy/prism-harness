<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Support\G360;

// A denial can be stored after its call was approved and started. It did not
// stop the call, so the approval's status does not read "denied". A denial
// stored before the start stops the call, and the status says so. The check
// right before a start reads every denial, as before.

const DENIAL_AFTER_START_REFUSED = 'Not run: this call needs approval, and none is recorded.';

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $this->during = null;
    $ran = &$this->ran;
    $during = &$this->during;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran, &$during): string {
            $ran[] = $city;
            if ($during !== null) {
                ($during)($city);
            }

            return "Sunny in {$city}";
        }));
});

/** @return array{string, string} the approval ids of the calls for Paris and for Rome */
function denialAfterStartAsk(): array
{
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris'], ['weather', ['city' => 'Rome'], 'call_rome']]);
    $pending = G360::session()->send('Weather?')->pendingApprovals();

    return [$pending[0]->approvalId, $pending[1]->approvalId];
}

function denialAfterStartDeny(string $approvalId): void
{
    G360::session()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($approvalId, false, 'No.')])]);
}

/** @return array<string, list<string>> the stored results by call id */
function denialAfterStartResults(): array
{
    $results = [];
    foreach (G360::session()->thread()->storedMessages()->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            $results[$entry['tool_call_id']][] = $entry['result'];
        }
    }

    return $results;
}

it('reads approved for a call that a denial reached while it ran, and stops the next call that a denial reached before its start', function (): void {
    [$paris, $rome] = denialAfterStartAsk();
    $this->during = function () use ($paris, $rome): void {
        denialAfterStartDeny($paris);
        denialAfterStartDeny($rome);
    };
    G360::text();

    G360::session()->decide([new ToolApprovalResponse($paris, true), new ToolApprovalResponse($rome, true)]);
    $started = G360::session()->thread()->storedMessages()->get()
        ->map(fn (ThreadMessage $row): ?string => $row->payload[Thread::STARTED]['tool_call_id'] ?? null)->filter()->values()->all();

    expect($this->ran)->toBe(['Paris'])
        ->and($started)->toBe(['call_paris'])
        ->and(G360::session()->approvalStatus($paris))->toBe('approved')
        ->and(G360::session()->approvalStatus($rome))->toBe('denied')
        ->and(denialAfterStartResults()['call_paris'])->toBe(['Sunny in Paris'])
        ->and(denialAfterStartResults()['call_rome'])->toBe(['No.']);
});

it('reads approved for a call that a denial reached after it ran, and never runs it again', function (): void {
    [$paris, $rome] = denialAfterStartAsk();
    G360::text();
    G360::session()->decide([new ToolApprovalResponse($paris, true), new ToolApprovalResponse($rome, true)]);
    denialAfterStartDeny($paris);

    expect(G360::session()->approvalStatus($paris))->toBe('approved')
        ->and(G360::session()->approvalStatus($rome))->toBe('approved')
        // What decides a start still reads the denial.
        ->and(G360::session()->thread()->approvalDecisions())->toBe([$paris => false, $rome => true]);

    G360::text();
    G360::session()->send('Thanks.');
    expect($this->ran)->toBe(['Paris', 'Rome'])
        ->and(G360::session()->approvalStatus($paris))->toBe('approved');
});

it('reads denied for a started call that the last check before it ran refused', function (): void {
    [$paris, $rome] = denialAfterStartAsk();
    G360::text();
    $stored = false;
    DB::listen(function ($query) use ($paris, &$stored): void {
        if ($stored || ! str_starts_with(strtolower(ltrim($query->sql)), 'insert')
            || array_filter($query->bindings, static fn (mixed $value): bool => is_string($value) && str_contains($value, '"harness_started"') && str_contains($value, 'call_paris')) === []) {
            return;
        }
        // Another worker's denial lands between the started row and the call.
        $stored = true;
        $thread = G360::session()->thread();
        $thread->storedMessages()->create(['position' => (int) $thread->storedMessages()->max('position') + 1, 'type' => 'tool_result', 'run_id' => null,
            'payload' => ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $paris, 'approved' => false, 'reason' => 'No.']]]]);
    });

    G360::session()->decide([new ToolApprovalResponse($paris, true), new ToolApprovalResponse($rome, true)]);

    expect($stored)->toBeTrue()
        ->and($this->ran)->toBe(['Rome'])
        ->and(denialAfterStartResults()['call_paris'])->toBe([DENIAL_AFTER_START_REFUSED])
        ->and(G360::session()->approvalStatus($paris))->toBe('denied');
});

it('reads interrupted for a started call without a result that was denied later, and denied when the denial came first', function (bool $deniedFirst, string $status): void {
    [$paris] = denialAfterStartAsk();
    $thread = G360::session()->thread();
    $step = $thread->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->firstOrFail();
    $answer = static fn (bool $approved): array => ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $paris, 'approved' => $approved, 'reason' => null]]];
    $start = Thread::startedPayload('call_paris', 'weather', $paris, (int) $step->position);
    $rows = $deniedFirst ? [$answer(true), $answer(false), $start] : [$answer(true), $start, $answer(false)];
    foreach ($rows as $index => $payload) {
        $row = $thread->storedMessages()->make(['position' => (int) $step->position + $index + 1, 'type' => 'tool_result',
            'run_id' => isset($payload[Thread::STARTED]) ? $step->run_id : null, 'payload' => $payload]);
        $row->forceFill(['harness_written' => isset($payload[Thread::STARTED])])->save();
    }

    expect(G360::session()->approvalStatus($paris))->toBe($status)
        ->and($this->ran)->toBe([]);
})->with([
    'the denial after the start' => [false, 'interrupted'],
    'the denial before the start' => [true, 'denied'],
]);

it('reads denied when an approval is stored after the denial', function (): void {
    [$paris, $rome] = denialAfterStartAsk();
    G360::text();
    G360::session()->decide([new ToolApprovalResponse($paris, false, 'No.'), new ToolApprovalResponse($rome, true)]);
    G360::session()->thread()->storedMessages()->create(['position' => (int) G360::session()->thread()->storedMessages()->max('position') + 1, 'type' => 'tool_result', 'run_id' => null,
        'payload' => ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $paris, 'approved' => true, 'reason' => null]]]]);

    expect($this->ran)->toBe(['Rome'])
        ->and(G360::session()->approvalStatus($paris))->toBe('denied');
});
