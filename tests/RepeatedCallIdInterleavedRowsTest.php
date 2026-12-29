<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// The repeated-id guard selects the paused step by core's rule.
// Rows a host records between the park and the decision (an assistant note,
// the user's follow-up, a system row, a tool result row) do not change which
// step a decision belongs to. A step whose call ids repeat runs none of its
// gated calls, and each of them ends with exactly one outcome, the denial.

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);

    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    $call = function (string $city): array {
        $sent = ReleasedSteps::sent('w');

        return ['id' => $sent, 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode(['city' => $city]), 'call_id' => $sent, 'name' => 'weather'];
    };
    // Each reply is built when it is requested, so a test can choose the ids
    // it carries (see ReleasedSteps).
    $n = 0;
    Http::fake(function () use (&$n, $call, $usage) {
        $n++;
        if ($n === 1) {
            return Http::response(['id' => 'resp_interleaved', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [$call('Paris'), $call('Rome')], 'usage' => $usage]);
        }

        return Http::response(['id' => 'resp_interleaved_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_interleaved', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]);
    });
});

/**
 * The parked step as a release that kept repeated ids stored it.
 *
 * @return list<ToolApprovalRequest>
 */
function interleavedReleased(): array
{
    interleavedSession()->send('Weather in Paris and Rome?');
    ReleasedSteps::stored();

    return ReleasedSteps::pending(interleavedSession());
}

function interleavedSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * The denial each call ends with: a text or user row recorded outside the
 * step's run supersedes the step; a system or tool result row does not.
 */
function interleavedReason(string $row): string
{
    return in_array($row, ['an assistant note', "the user's follow-up"], true)
        ? 'Tool call was not run because a later step replaced it'
        : Session::REPEATED_CALL_ID_REASON;
}

/** @return array<string, Message> */
function interleavedRows(): array
{
    return [
        'an assistant note' => new AssistantMessage('Waiting for your approval.'),
        'the user\'s follow-up' => new UserMessage('Hurry.'),
        'a system row' => new SystemMessage('Approvals are pending.'),
        'a tool result row' => new ToolResultMessage([new ToolResult('other', 'weather', ['city' => 'Oslo'], 'Cloudy in Oslo')]),
    ];
}

/**
 * Record the row between the park and the decision. A tool result row that
 * answers no call of the conversation is refused, and nothing is written.
 */
function interleavedRecord(string $row): void
{
    $before = DB::table('harness_thread_messages')->count();
    $code = ReleasedSteps::failure(fn () => interleavedSession()->thread()->record([interleavedRows()[$row]]));
    if ($row === 'a tool result row') {
        expect($code)->toBe('unresolved_tool_result')
            ->and(DB::table('harness_thread_messages')->count())->toBe($before);
    } else {
        expect($code)->toBeNull();
    }
}

/** @return array<string, Closure(Session, ToolApprovalRequest): mixed> */
function interleavedResumes(): array
{
    return [
        'decide' => fn (Session $session, ToolApprovalRequest $last): mixed => ReleasedSteps::turn(fn (): mixed => $session->decide([new ToolApprovalResponse($last->approvalId, true)])),
        'approve' => fn (Session $session, ToolApprovalRequest $last): mixed => ReleasedSteps::turn(fn (): mixed => $session->approve($last)),
        'streamDecision' => fn (Session $session, ToolApprovalRequest $last): mixed => iterator_to_array($session->streamDecision([new ToolApprovalResponse($last->approvalId, true)]), false),
    ];
}

/**
 * The distinct results recorded for each city's call.
 *
 * @return array<string, list<string>>
 */
function interleavedOutcomes(): array
{
    $outcomes = [];
    foreach (interleavedSession()->thread()->storedMessages()->reorder('position')->get() as $stored) {
        $message = $stored->toPrismMessage();
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                if ($result->toolCallId === 'w') {
                    $outcomes[(string) ($result->args['city'] ?? '?')][] = (string) $result->result;
                }
            }
        }
    }
    ksort($outcomes);

    return array_map(fn (array $results): array => array_values(array_unique($results)), $outcomes);
}

it('runs no call of a repeated-id step when rows were recorded between the park and the decision', function (string $row, string $resume): void {
    $pending = interleavedReleased();
    expect($pending)->toHaveCount(2);

    interleavedRecord($row);

    // A decision that comes too late for its call throws ApprovalNotPending,
    // and so does an approval of a call that shares its id with another call
    // of its step.
    expect(fn () => interleavedResumes()[$resume](interleavedSession(), $pending[1]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([]);
    // Each call is ended once: a later turn changes nothing.
    ReleasedSteps::turn(fn (): mixed => interleavedSession()->send(''));
    expect(interleavedSession()->send('Again?')->text())->toBe('Done.');

    expect($this->ran)->toBe([])
        ->and(interleavedOutcomes())->toBe([
            'Paris' => [interleavedReason($row)],
            'Rome' => [interleavedReason($row)],
        ]);
})->with(array_keys(interleavedRows()))->with(array_keys(interleavedResumes()));

it('stores no decision for the refused approvals of the step when a row was recorded between', function (string $row): void {
    $pending = interleavedReleased();

    interleavedRecord($row);
    expect(fn () => interleavedSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true), new ToolApprovalResponse($pending[1]->approvalId, true)]))->toThrow(ApprovalNotPending::class);
    expect(interleavedSession()->send('Again?')->text())->toBe('Done.');

    $decisions = [];
    foreach (interleavedSession()->thread()->storedMessages()->get() as $stored) {
        foreach ($stored->payload['tool_approval_responses'] ?? [] as $response) {
            $decisions[] = [$response['approved'] ?? null, $response['reason'] ?? null];
        }
    }

    expect($decisions)->toBe([])
        ->and(interleavedOutcomes())->toBe(['Paris' => [interleavedReason($row)], 'Rome' => [interleavedReason($row)]])
        ->and($this->ran)->toBe([]);
})->with(array_keys(interleavedRows()));

it('refuses such a step when it is received: nothing is stored, no gated call runs, and the next send works', function (): void {
    $code = ReleasedSteps::asGiven(fn (): ?string => ReleasedSteps::failure(function (): void {
        // The fake is set in beforeEach; its ids are read when the reply is built.
        interleavedSession()->send('Weather in Paris and Rome?');
    }));

    expect($code)->toBe('duplicate_tool_call_id')
        ->and(interleavedSession()->thread()->storedMessages()->count())->toBe(0)
        ->and($this->ran)->toBe([]);

    expect(interleavedSession()->send('Again?')->text())->toBe('Done.')
        ->and(interleavedSession()->thread()->storedMessages()->pluck('type')->all())->toBe(['user', 'assistant']);
});

// The application stores the yes for both calls itself, past the checks of
// decide(). The resolution starts neither of them, and no gated tool finds an
// approval it could use.
it('runs no call of a repeated-id step whose approvals the application stored itself', function (string $row, string $prompt): void {
    $pending = interleavedReleased();
    $usable = fn (): array => array_map(
        fn (string $city): int => interleavedSession()->thread()->approvedCallsAwaitingResult('weather', CanonicalJson::digest(['city' => $city])), ['Paris', 'Rome']);
    interleavedRecord($row);

    interleavedSession()->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(
        fn (ToolApprovalRequest $request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $pending))]);
    expect($usable())->toBe([0, 0]);
    ReleasedSteps::turn(fn (): mixed => interleavedSession()->send($prompt));

    expect($this->ran)->toBe([])
        ->and($usable())->toBe([0, 0]);
})->with(array_keys(interleavedRows()))->with(['no message' => [''], 'a message' => ['And now?']]);

it('says of the paused step what the row behind it leaves open', function (string $row, bool $open): void {
    interleavedReleased();
    interleavedRecord($row);

    $thread = interleavedSession()->thread();
    expect($thread->pendingApprovalIds() !== [])->toBe($open)
        ->and($thread->pausedApprovalIds() !== [])->toBe($open)
        ->and($thread->unansweredApprovals() !== [])->toBe($open)
        ->and($thread->approvalToolNames() !== null)->toBe($open)
        // The step core would resolve repeats an id, whatever is behind it.
        ->and($thread->pausedStepRepeatsCallIds())->toBeTrue();
})->with([
    'an assistant note' => ['an assistant note', false],
    "the user's follow-up" => ["the user's follow-up", false],
    'a system row' => ['a system row', true],
    'a tool result row' => ['a tool result row', true],
]);
