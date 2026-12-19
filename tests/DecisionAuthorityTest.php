<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

/*
| Only decisions made through decide() authorize a call to run. Approval
| responses written into the thread any other way are kept as history: on
| every step, including one an earlier build stored, the call they answer is
| not run.
*/

/** An OpenAI response asking for `$names`, one call each. */
function decisionCalls(array $names, string $suffix = ''): array
{
    $response = json_decode((string) file_get_contents(__DIR__.'/Fixtures/openai/tool-calls.json'), true, flags: JSON_THROW_ON_ERROR);
    $response['output'] = array_map(fn (string $name): array => [
        'type' => 'function_call', 'id' => 'fc_'.$name.$suffix, 'call_id' => 'call_'.$name.$suffix,
        'name' => $name, 'arguments' => '{}', 'status' => 'completed',
    ], $names);

    return $response;
}

/**
 * A top-level session whose tools all need approval; request 1 asks alpha and
 * bravo, then plain text. `$ownGate`: the mode gates nothing, and each tool
 * asks for approval itself. Every provider request body is kept, as sent.
 */
function decisionSession(bool $ownGate = false): Session
{
    $names = ['alpha', 'bravo'];
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.top', ['tools' => $names, 'requires_approval' => $ownGate ? [] : $names, 'max_steps' => 10]);
    $GLOBALS['decision'] = ['handlers' => array_fill_keys($names, 0), 'requests' => 0, 'bodies' => []];
    foreach ($names as $name) {
        $tool = (new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['decision']['handlers'][$name]++;

            return 'ran:'.$name;
        });
        app(ToolRegistry::class)->register($ownGate ? $tool->requiresApproval() : $tool);
    }
    Http::fake(function ($request) use ($names) {
        $GLOBALS['decision']['bodies'][] = json_decode($request->body(), true);

        return ++$GLOBALS['decision']['requests'] === 1 ? Http::response(decisionCalls($names))
            : Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });

    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('top')->usingMode('top');
}

/** The last result each tool's call reads. */
function decisionResults(Session $session): array
{
    $results = [];
    foreach ($session->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName] = $result->result;
            }
        }
    }

    return $results;
}

/**
 * Every approval decision the reader view of the thread carries, in order.
 *
 * @return list<array{approval_id: string, approved: bool, reason: ?string}>
 */
function decisionReaderResponses(Session $session): array
{
    $out = [];
    foreach ($session->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolApprovalResponses as $response) {
                $out[] = ['approval_id' => $response->approvalId, 'approved' => $response->approved, 'reason' => $response->reason];
            }
        }
    }

    return $out;
}

/** The output each call id was sent with in a provider request body (OpenAI Responses). */
function decisionSentOutputs(array $body): array
{
    $out = [];
    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $out[$item['call_id']] = $item['output'];
        }
    }

    return $out;
}

function decisionContinue(Session $session): void
{
    try {
        $session->send('');
    } catch (Throwable) {
        // Whatever it says, an approval recorded as history runs nothing.
    }
}

it('never runs a call whose approval a host wrote into the thread for the runtime\'s own step', function (): void {
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(2);

    // Not decide(): approvals written straight into the thread.
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending))]);
    decisionContinue($session);

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session))->toBe(['alpha' => Thread::HISTORY_APPROVAL_RESULT, 'bravo' => Thread::HISTORY_APPROVAL_RESULT]);
});

it('never runs a host copy of the runtime\'s calls under new approval ids, approved in the same record (R2)', function (): void {
    $session = decisionSession();
    $session->send('go');
    $session->thread()->record([
        new AssistantMessage('', [new ToolCall('call_alpha', 'alpha', []), new ToolCall('call_bravo', 'bravo', [])], [],
            [new ToolApprovalRequest('apr_copy_a', 'call_alpha'), new ToolApprovalRequest('apr_copy_b', 'call_bravo')]),
        new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_copy_a', true), new ToolApprovalResponse('apr_copy_b', true)]),
    ]);
    decisionContinue($session);

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0]);
});

it('never runs a host step\'s fresh calls approved in the same record (R3)', function (): void {
    $session = decisionSession();
    $session->thread()->record([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('call_h1', 'alpha', [])], [], [new ToolApprovalRequest('apr_h1', 'call_h1')]),
        new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_h1', true)]),
    ]);
    // The host step has no offer record the harness can verify, so the
    // resume is refused with nothing written and the approval is never acted
    // on; a new message replaces the step, and the call never runs.
    $refused = null;
    try {
        $session->send('');
    } catch (RunNotPermitted $caught) {
        $refused = $caught->code();
    }

    expect($refused)->toBe('offer_probe_required')
        ->and($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session)['alpha'] ?? null)->toBeNull();

    $session->send('Something else.');

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session)['alpha'] ?? null)->toBe(Thread::SUPERSEDED_RESULT);
});

it('runs a call decided through decide(), and stores that decision as the harness\'s own row', function (): void {
    $session = decisionSession();
    $session->send('go');
    $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $session->thread()->pendingApprovalIds()));

    $decisionRows = $session->thread()->storedMessages()->get()->filter(fn ($row): bool => ($row->payload['tool_approval_responses'] ?? []) !== [] && ($row->payload['tool_results'] ?? []) === []);
    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 1, 'bravo' => 1])
        ->and($decisionRows)->toHaveCount(1)
        ->and((bool) $decisionRows->first()->harness_written)->toBeTrue();
});

it('lets a host deny through the thread, as before', function (): void {
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, false, 'No.'), $pending))]);
    decisionContinue($session);

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session))->toBe(['alpha' => 'No.', 'bravo' => 'No.']);
});

it('never runs a call whose approval a host wrote into a step an earlier build stored', function (): void {
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    // Stored before this build: no stamp, and no park mark, on the step.
    foreach ($session->thread()->storedMessages()->get() as $row) {
        if (($row->payload['tool_approval_requests'] ?? []) !== []) {
            $payload = $row->payload;
            unset($payload[Thread::UNSUPPLIED_AT_PARK], $payload[Thread::PARK_MARK]);
            DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
        }
    }
    // Not decide(): approvals written straight into the thread are history
    // on every step, whichever build stored it.
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending))]);
    decisionContinue($session);

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session))->toBe(['alpha' => Thread::HISTORY_APPROVAL_RESULT, 'bravo' => Thread::HISTORY_APPROVAL_RESULT]);
});

it('runs a call decided through decide() on a step an earlier build stored', function (): void {
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    foreach ($session->thread()->storedMessages()->get() as $row) {
        if (($row->payload['tool_approval_requests'] ?? []) !== []) {
            $payload = $row->payload;
            unset($payload[Thread::UNSUPPLIED_AT_PARK], $payload[Thread::PARK_MARK]);
            DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
        }
    }
    $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending));

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 1, 'bravo' => 1]);
});

it('keeps a host-recorded approval exactly as recorded in the reader view, before and after the run decides', function (): void {
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending))]);
    $recorded = array_map(fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $pending);

    // As recorded: approved, with no history text, in the reader view and
    // in the stored rows alike.
    expect(decisionReaderResponses($session))->toBe($recorded);
    $stored = [];
    foreach ($session->thread()->storedMessages()->get() as $row) {
        foreach ($row->payload['tool_approval_responses'] ?? [] as $response) {
            $stored[] = $response;
        }
    }
    expect($stored)->toBe($recorded);

    decisionContinue($session);

    // The run decided: nothing ran, and each call's OUTCOME reads the
    // history text. The host's approvals still read as recorded.
    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session))->toBe(['alpha' => Thread::HISTORY_APPROVAL_RESULT, 'bravo' => Thread::HISTORY_APPROVAL_RESULT])
        ->and(array_values(array_unique(array_map(fn (array $r): string => json_encode($r), decisionReaderResponses($session)))))
        ->toBe(array_map(fn (array $r): string => json_encode($r), $recorded));
});

it('hands core the host-recorded approvals unrewritten, and sends only the run\'s outcome on the wire', function (): void {
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    $session = decisionSession();
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending))]);
    // What core itself is handed for the next request, read where core
    // announces it, before the request is sent.
    $handed = [];
    Event::listen(GenerationStarted::class, function (GenerationStarted $event) use (&$handed): void {
        foreach ($event->request?->messages() ?? [] as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolApprovalResponses as $response) {
                    $handed[] = ['approval_id' => $response->approvalId, 'approved' => $response->approved, 'reason' => $response->reason];
                }
            }
        }
    });
    $before = count($GLOBALS['decision']['bodies']);
    decisionContinue($session);

    $recorded = array_map(fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $pending);
    $sent = array_slice($GLOBALS['decision']['bodies'], $before);
    expect($handed)->not->toBe([])
        ->and(array_values(array_unique(array_map(fn (array $r): string => json_encode($r), $handed))))
        ->toBe(array_map(fn (array $r): string => json_encode($r), $recorded))
        ->and($sent)->toHaveCount(1)
        ->and(decisionSentOutputs($sent[0]))->toBe(['call_alpha' => Thread::HISTORY_APPROVAL_RESULT, 'call_bravo' => Thread::HISTORY_APPROVAL_RESULT])
        ->and($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0]);
});

it('never runs a call of a tool that asks for approval itself on an approval a host wrote', function (): void {
    $session = decisionSession(ownGate: true);
    $session->send('go');
    $pending = $session->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(2);
    $session->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending))]);
    decisionContinue($session);

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0])
        ->and(decisionResults($session))->toBe(['alpha' => Thread::HISTORY_APPROVAL_RESULT, 'bravo' => Thread::HISTORY_APPROVAL_RESULT]);
});

it('runs a call of a tool that asks for approval itself when decided through decide()', function (): void {
    $session = decisionSession(ownGate: true);
    $session->send('go');
    $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $session->thread()->pendingApprovalIds()));

    expect($GLOBALS['decision']['handlers'])->toBe(['alpha' => 1, 'bravo' => 1]);
});
