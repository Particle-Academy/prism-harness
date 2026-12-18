<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// A decision is judged against the paused step, inside the session lock, and
// written only while that step is still the paused step. A host may write
// thread rows without the lock: a step it writes after the judgement, before
// the decision's write, refuses the decision with nothing written, nothing
// announced, nothing run and no provider call. The host step is written here
// at the start of the decision's write transaction, the last point a write
// that does not hold the thread row can land.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'clock']);

    $this->ran = [];
    $ran = &$this->ran;
    foreach (['weather', 'clock'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('The '.$name.' tool.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, $name): string {
                $ran[] = $name.':'.$city;

                return 'done';
            }));
    }

    $this->requests = 0;
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $n = ++$requests;
        $output = $n === 1
            ? [['id' => 'fc_a', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_a', 'name' => 'weather'],
                ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Lima"}', 'call_id' => 'call_b', 'name' => 'clock']]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]];

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });

    $this->announced = [];
    $announced = &$this->announced;
    Event::listen([ToolApproved::class, ToolDenied::class], function (object $event) use (&$announced): void {
        $announced[] = $event::class;
    });
});

function boundSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** A host step calling weather and clock again, asking under the same approval ids. */
function boundHostStep(array $ids, string $suffix): AssistantMessage
{
    return new AssistantMessage('', [
        new ToolCall('x1'.$suffix, 'weather', ['city' => 'Rome'], 'x1'.$suffix),
        new ToolCall('x2'.$suffix, 'clock', ['city' => 'Oslo'], 'x2'.$suffix),
    ], [], [new ToolApprovalRequest($ids[0], 'x1'.$suffix), new ToolApprovalRequest($ids[1], 'x2'.$suffix)]);
}

/**
 * Records `$step` as the host's, once, when the session's decision write
 * opens its transaction: after every judgement, before the write.
 *
 * @return Closure(): bool whether the host step was written
 */
function boundHostWritesAtDecisionWrite(AssistantMessage $step): Closure
{
    $fired = false;
    DB::connection()->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$fired, $step): void {
        if ($fired) {
            return;
        }
        $frames = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        if (! in_array('recordDecisions', $frames, true) || ! in_array('recordRows', $frames, true)) {
            return;
        }
        $fired = true;
        boundSession()->thread()->record([$step]);
    });

    return function () use (&$fired): bool {
        return $fired;
    };
}

/** @return Throwable|null what `$act` threw */
function boundThrown(Closure $act): ?Throwable
{
    try {
        $act();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** Rows that record a person's decisions and nothing else. */
function boundDecisionRows(): int
{
    $n = 0;
    foreach (DB::table('harness_thread_messages')->get() as $row) {
        $payload = json_decode((string) $row->payload, true);
        if (($payload['tool_results'] ?? []) === [] && ($payload['tool_approval_responses'] ?? []) !== []) {
            $n++;
        }
    }

    return $n;
}

/** @return list<string> */
function boundParkedRuntimeStep(): array
{
    return array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId,
        boundSession()->send('Weather in Paris, time in Lima?')->pendingApprovals());
}

it('refuses a decision on a runtime step when a host step re-using its approval ids lands before the write', function (string $via, array $answers): void {
    $ids = boundParkedRuntimeStep();
    expect($ids)->toHaveCount(2);
    $fired = boundHostWritesAtDecisionWrite(boundHostStep($ids, 'r'));

    $decisions = array_map(static fn (int $k): ToolApprovalResponse => new ToolApprovalResponse($ids[$k], $answers[$k]), array_keys($answers));
    $act = $via === 'stream'
        ? fn () => iterator_to_array(boundSession()->streamDecision($decisions), false)
        : fn () => boundSession()->decide($decisions);

    $thrown = boundThrown($act);

    expect($fired())->toBeTrue()
        ->and($thrown)->toBeInstanceOf(ApprovalNotPending::class)
        ->and(boundDecisionRows())->toBe(0)
        ->and($this->announced)->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toBe(1)
        // The host's step is the paused step, its approvals still undecided.
        ->and(boundSession()->thread()->pendingApprovalIds())->toBe($ids);
})->with([
    'decide, approve both' => ['decide', [true, true]],
    'decide, approve one, deny the other' => ['decide', [true, false]],
    'decide, deny both' => ['decide', [false, false]],
    'stream, approve both' => ['stream', [true, true]],
    'stream, deny one' => ['stream', [false]],
]);

it('refuses the deny-only judgement on a host step when another host step re-using its approval ids lands before the write', function (array $answers): void {
    boundSession()->thread()->record([boundHostStep(['apr_1', 'apr_2'], 'a')]);
    $fired = boundHostWritesAtDecisionWrite(boundHostStep(['apr_1', 'apr_2'], 'b'));

    $ids = ['apr_1', 'apr_2'];
    $decisions = array_map(static fn (int $k): ToolApprovalResponse => new ToolApprovalResponse($ids[$k], $answers[$k]), array_keys($answers));

    $thrown = boundThrown(fn () => boundSession()->decide($decisions));

    expect($fired())->toBeTrue()
        ->and($thrown)->toBeInstanceOf(ApprovalNotPending::class)
        ->and(boundDecisionRows())->toBe(0)
        ->and($this->announced)->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toBe(0)
        ->and(boundSession()->thread()->pendingApprovalIds())->toBe($ids);
})->with([
    'deny one, approve the other' => [[false, true]],
    'deny both' => [[false, false]],
    'deny one, the other undecided' => [[false]],
]);

it('writes the decision when no other step lands before the write', function (): void {
    $ids = boundParkedRuntimeStep();

    boundSession()->decide([new ToolApprovalResponse($ids[0], true), new ToolApprovalResponse($ids[1], false)]);

    expect(boundDecisionRows())->toBe(1)
        ->and($this->announced)->toBe([ToolApproved::class, ToolDenied::class])
        ->and($this->ran)->toBe(['weather:Paris'])
        ->and($this->requests)->toBe(2);
});
