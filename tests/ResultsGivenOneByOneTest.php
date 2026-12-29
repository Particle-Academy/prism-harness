<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Steps\RunStep;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// A streamed turn that carries out several approved calls stores and gives out
// what one returned before it starts the next. A person who reads the stream
// can still deny the next call, and an application that stops reading starts
// no further one.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE', 'BOB', 'CAROL'];
});

/** The approved calls carried out in the way the row names. */
function oneByOneStream(string $way, array $approvals, bool $capped, string $prompt = ''): Generator
{
    if ($capped) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
        app()->forgetInstance(AgentRuntime::class);
    }
    if ($way === 'streamDecision()') {
        return paySession()->streamDecision(array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $approvals));
    }
    // Stored while another request holds the session, and carried out by the next turn.
    payWhileHeld(fn () => payAnswer('decide()', array_map(static fn (string $id): array => [$id, true], $approvals)));

    return $way === 'stream()' ? paySession()->stream($prompt) : paySession()->streamSteps($prompt);
}

function oneByOneIsResult(object $event): bool
{
    return $event instanceof ToolResultEvent || ($event instanceof RunStep && $event->type === RunStep::TOOL_RESULT);
}

/** @return array<string, list<string>> every result stored for each call */
function oneByOneStored(): array
{
    $stored = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            $stored[$result['tool_call_id']][] = $result['result'];
        }
    }

    return $stored;
}

dataset('one by one', ['stream()', 'streamSteps()', 'streamDecision()']);
dataset('one by one, limits', ['no limit on the cost' => [false], 'a limit on the cost' => [true]]);

it('has stored what each call returned, and started no further one, when the stream gives it out', function (string $way, bool $capped): void {
    $paid = $stored = [];
    foreach (oneByOneStream($way, payAsk(), $capped) as $event) {
        if (oneByOneIsResult($event)) {
            $paid[] = $this->paid;
            $stored[] = array_map(count(...), oneByOneStored());
        }
    }

    expect($paid)->toBe([['ALICE'], ['ALICE', 'BOB'], ['ALICE', 'BOB', 'CAROL']])
        ->and($stored)->toBe([['fc_1' => 1], ['fc_1' => 1, 'fc_2' => 1], ['fc_1' => 1, 'fc_2' => 1, 'fc_3' => 1]])
        ->and(oneByOneStored())->toBe(['fc_1' => ['PAID ALICE'], 'fc_2' => ['PAID BOB'], 'fc_3' => ['PAID CAROL']])
        ->and($this->requests)->toHaveCount(2)
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB', 'call_3' => 'PAID CAROL']);
})->with('one by one')->with('one by one, limits');

it('does not start a call that a person denies after the result before it was given out', function (string $way, bool $capped): void {
    [$alice, $bob, $carol] = payAsk();
    $first = true;
    foreach (oneByOneStream($way, [$alice, $bob, $carol], $capped) as $event) {
        if ($first && oneByOneIsResult($event)) {
            $first = false;
            payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $bob, 'approved' => false, 'reason' => 'Stop.']]]);
        }
    }

    expect($this->paid)->toBe(['ALICE', 'CAROL'])
        ->and(oneByOneStored())->toBe(['fc_1' => ['PAID ALICE'], 'fc_2' => ['Stop.'], 'fc_3' => ['PAID CAROL']])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'Stop.', 'call_3' => 'PAID CAROL']);
})->with('one by one')->with('one by one, limits');

it('runs calls of one tool with equal arguments once for each approval', function (string $way, bool $capped, bool $denied): void {
    $this->names = ['ALICE', 'ALICE', 'ALICE'];
    $approvals = payAsk();
    $first = true;
    foreach (oneByOneStream($way, $approvals, $capped) as $event) {
        if ($denied && $first && oneByOneIsResult($event)) {
            $first = false;
            payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $approvals[1], 'approved' => false, 'reason' => 'Stop.']]]);
        }
    }

    expect($this->paid)->toBe($denied ? ['ALICE', 'ALICE'] : ['ALICE', 'ALICE', 'ALICE'])
        ->and(oneByOneStored())->toBe(['fc_1' => ['PAID ALICE'], 'fc_2' => [$denied ? 'Stop.' : 'PAID ALICE'], 'fc_3' => ['PAID ALICE']])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $denied ? 'Stop.' : 'PAID ALICE', 'call_3' => 'PAID ALICE']);
})->with('one by one')->with('one by one, limits')->with(['every call approved' => [false], 'the second denied meanwhile' => [true]]);

it('starts no further call when the stream is not read past a result, and the next turn runs each of the others once', function (string $way, bool $capped): void {
    $stream = oneByOneStream($way, payAsk(), $capped);
    foreach ($stream as $event) {
        if (oneByOneIsResult($event)) {
            break;
        }
    }
    unset($stream, $event);
    gc_collect_cycles();

    expect($this->paid)->toBe(['ALICE'])
        ->and(oneByOneStored())->toBe(['fc_1' => ['PAID ALICE']])
        ->and($this->requests)->toHaveCount(1);

    paySession()->send('');
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB', 'CAROL'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB', 'call_3' => 'PAID CAROL']);
})->with('one by one')->with('one by one, limits');

it('stores the message of the turn once, behind the results', function (bool $capped): void {
    foreach (oneByOneStream('stream()', payAsk(), $capped, 'And then?') as $event) {
    }

    expect($this->paid)->toBe(['ALICE', 'BOB', 'CAROL'])
        ->and(DB::table('harness_thread_messages')->where('type', 'user')->where('payload', 'like', '%And then?%')->count())->toBe(1)
        ->and(oneByOneStored())->toBe(['fc_1' => ['PAID ALICE'], 'fc_2' => ['PAID BOB'], 'fc_3' => ['PAID CAROL']]);
})->with('one by one, limits');

it('reports a call that a person denied right before its start as failed, beside the calls that ran', function (string $way, bool $capped): void {
    config()->set('prism.telemetry.enabled', true);
    $told = [];
    Event::listen(ToolInvoked::class, function (ToolInvoked $event) use (&$told): void {
        $told[] = [$event->toolCallId, $event->failed];
    });
    [$alice, $bob, $carol] = payAsk();
    $this->during = fn () => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $bob, 'approved' => false, 'reason' => 'Stop.']]]);
    if ($way === 'decide()') {
        payAnswer('decide()', [[$alice, true], [$bob, true], [$carol, true]]);
    } else {
        iterator_to_array(oneByOneStream($way, [$alice, $bob, $carol], $capped), false);
    }

    expect($this->paid)->toBe(['ALICE', 'CAROL'])
        ->and($told)->toBe([['fc_1', false], ['fc_2', true], ['fc_3', false]]);
})->with(['decide()', 'stream()', 'streamSteps()', 'streamDecision()'])->with('one by one, limits');
