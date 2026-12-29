<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// Calls of one tool with equal arguments look the same to the tool. Each runs
// on the approval of that very call, once: neither another call's approval nor
// a result stored for another call lets one more run. Every test counts the
// payments exactly.

const EQUAL_CALLS_REFUSED = 'Not run: this call needs approval, and none is recorded.';

beforeEach(fn () => paySetUp($this));

/** Approve these questions and carry the calls out in the way the row names. @param list<string> $approvals */
function equalCallsApprove(string $way, array $approvals): void
{
    if (str_ends_with($way, 'a limit on the cost')) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
        app()->forgetInstance(AgentRuntime::class);
    }
    $yes = array_map(static fn (string $id): array => [$id, true], $approvals);
    if (in_array($way, ['decide()', 'streamDecision()'], true)) {
        expect(payAnswer($way, $yes))->toBeNull();

        return;
    }
    // Stored while another request holds the session, and carried out by the next turn.
    payWhileHeld(fn () => payAnswer('decide()', $yes));
    match (strtok($way, ',')) {
        'send()' => paySession()->send(''),
        'stream()' => iterator_to_array(paySession()->stream(''), false),
        'streamSteps()' => iterator_to_array(paySession()->streamSteps(''), false),
        'sendStructured()' => equalCallsStructured(),
    };
}

/** The replies here are no document, and one that asks again cannot wait. */
function equalCallsStructured(): void
{
    try {
        paySession()->sendStructured('', new ObjectSchema('doc', 'A document', [new StringSchema('title', 'Its title')], ['title']));
    } catch (PrismStructuredDecodingException|StructuredSchemaViolation) {
    }
}

/** A result for a call that this turn did not run. */
function equalCallsResult(string $by, int $n): void
{
    if ($by === 'the application') {
        paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_'.$n, 'pay', ['to' => 'ALICE'], 'ELSEWHERE', 'call_'.$n)])]);

        return;
    }
    payStore('tool_result', ['tool_results' => [['tool_call_id' => 'fc_'.$n, 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'ELSEWHERE', 'tool_call_result_id' => 'call_'.$n, 'artifacts' => []]], 'tool_approval_responses' => []], 'run_other');
}

/**
 * Keep the tool as a run offers it, and let it be called with equal arguments
 * once more when the model is asked after a payment.
 */
function equalCallsOffered(object $test): void
{
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    $test->offered = null;
    $test->said = [];
    Event::listen(GenerationStarted::class, function (GenerationStarted $event) use ($test): void {
        $tool = array_values(array_filter($event->request->tools(), static fn (Tool $tool): bool => $tool->name() === 'pay'))[0];
        if ($test->paid === []) {
            $test->offered = $tool;

            return;
        }
        $test->said[] = $tool->handle(to: 'ALICE');
    });
}

dataset('equal calls, ways', ['decide()', 'streamDecision()', 'send()', 'stream()', 'streamSteps()', 'sendStructured()', 'send(), a limit on the cost', 'stream(), a limit on the cost', 'sendStructured(), a limit on the cost']);

it('runs one of two equal calls when only that one is approved and a result of the other is stored meanwhile', function (string $way, int $approved, string $by): void {
    $this->names = ['ALICE', 'ALICE'];
    $approvals = payAsk();
    $this->during = fn () => equalCallsResult($by, $approved === 0 ? 2 : 1);

    equalCallsApprove($way, [$approvals[$approved]]);

    expect($this->paid)->toBe(['ALICE']);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
})->with('equal calls, ways')->with(['the first approved' => [0], 'the second approved' => [1]])->with(['the application', 'another process']);

it('runs one of two approved equal calls when a result of the second is stored while the first runs', function (string $way, string $by): void {
    $this->names = ['ALICE', 'ALICE'];
    $approvals = payAsk();
    $this->during = fn () => equalCallsResult($by, 2);

    equalCallsApprove($way, $approvals);

    expect($this->paid)->toBe(['ALICE']);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
})->with('equal calls, ways')->with(['the application', 'another process']);

it('asks a person again when the model repeats two approved equal calls inside the turn', function (string $way): void {
    $this->names = ['ALICE', 'ALICE'];
    $approvals = payAsk();
    $this->during = function (): void {
        $this->names = ['ALICE'];
        $this->from = 2;
    };

    equalCallsApprove($way, $approvals);

    expect($this->paid)->toBe(['ALICE', 'ALICE'])
        ->and($this->requests)->toHaveCount(2);
    if (! str_starts_with($way, 'sendStructured()')) {
        expect(paySession()->thread()->pendingApprovalIds())->toHaveCount(1);
    }
})->with('equal calls, ways');

it('does not run the tool again when it is called with equal arguments from inside a call or beside the model', function (string $way): void {
    equalCallsOffered($this);
    $this->names = ['ALICE', 'ALICE'];
    $approvals = payAsk();
    // Inside the first call the second is approved and has not started.
    $this->during = function (): void {
        $this->said[] = $this->offered->handle(to: 'ALICE');
    };

    equalCallsApprove($way, $approvals);

    expect($this->paid)->toBe(['ALICE', 'ALICE'])
        ->and($this->said)->toBe([EQUAL_CALLS_REFUSED, EQUAL_CALLS_REFUSED]);
})->with('equal calls, ways');

it('runs each approved call once when an equal call of an earlier step has a stored result', function (string $way, bool $both): void {
    $this->names = ['ALICE'];
    expect(payAnswer('decide()', [[payAsk()[0], true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
    $this->names = ['ALICE', 'ALICE'];
    $this->from = 1;
    $approvals = payAsk();

    equalCallsApprove($way, $both ? $approvals : [$approvals[0]]);

    $paid = $both ? ['ALICE', 'ALICE', 'ALICE'] : ['ALICE', 'ALICE'];
    expect($this->paid)->toBe($paid);

    paySession()->send('last');

    expect($this->paid)->toBe($paid);
})->with('equal calls, ways')->with(['both approved' => [true], 'one approved' => [false]]);

it('runs each of two equal calls once when their approvals are sent again', function (string $way): void {
    $this->names = ['ALICE', 'ALICE'];
    $approvals = payAsk();
    $yes = array_map(static fn (string $id): array => [$id, true], $approvals);
    $again = [];
    $this->during = function () use ($yes, &$again): void {
        $again[] = payAnswer('decide()', $yes);
    };

    equalCallsApprove($way, $approvals);
    $again[] = payAnswer('decide()', $yes);
    $again[] = payAnswer('streamDecision()', $yes);

    expect($this->paid)->toBe(['ALICE', 'ALICE'])
        ->and($again)->toHaveCount(3)
        ->and($again[1])->toBeInstanceOf(ApprovalNotPending::class)
        ->and($again[2])->toBeInstanceOf(ApprovalNotPending::class);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'ALICE']);
})->with('equal calls, ways');
