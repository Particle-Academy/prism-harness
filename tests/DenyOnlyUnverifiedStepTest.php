<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// A paused step with no offer record the harness can verify (a host's step,
// or one an earlier version parked) can only be denied. A batch with a
// denial in it denies the whole step; an approval alone, or a resume with a
// call still undecided, is refused (offer_probe_required) with nothing
// written. No call of such a step ever runs.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = 'clock:'.$city;

                return 'noon';
            })]);

    $this->requests = 0;
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $n = ++$requests;
        $output = $n === 1
            ? [['id' => 'fc_paris', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_paris', 'name' => 'weather']]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]];

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

function denyOnlySession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Run one approved call, then record the host's step: two gated calls and one ungated, none of them offered by the harness. */
function denyOnlyHostStep(): void
{
    $id = denyOnlySession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    denyOnlySession()->approve($id);
    denyOnlySession()->thread()->record([new AssistantMessage('', [
        new ToolCall('h1', 'weather', ['city' => 'Rome'], 'h1'),
        new ToolCall('h2', 'weather', ['city' => 'Oslo'], 'h2'),
        new ToolCall('h3', 'clock', ['city' => 'Lima'], 'h3'),
    ], [], [new ToolApprovalRequest('apr_1', 'h1'), new ToolApprovalRequest('apr_2', 'h2')])]);
}

/** @return array{rows: list<list<string>>, outcomes: array<string, list<string>>} the host calls' outcomes, and the call ids each stored result row answers */
function denyOnlyOutcomes(): array
{
    $rows = [];
    $outcomes = [];
    foreach (denyOnlySession()->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        $ids = [];
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            if (in_array($result['tool_call_id'], ['h1', 'h2', 'h3'], true)) {
                $ids[] = $result['tool_call_id'];
                $outcomes[$result['tool_call_id']][] = $result['result'];
            }
        }
        if ($ids !== []) {
            $rows[] = $ids;
        }
    }

    return ['rows' => $rows, 'outcomes' => $outcomes];
}

it('runs no call of the step in any mix of decisions with a denial, and answers each open call once, in one write', function (array $decisions, array $expected, int $policy): void {
    denyOnlyHostStep();
    Event::fake([ToolApproved::class, ToolDenied::class]);

    denyOnlySession()->decide(array_map(static fn (array $d): ToolApprovalResponse => new ToolApprovalResponse(...$d), $decisions));

    $stored = denyOnlyOutcomes();
    expect($this->ran)->toBe(['Paris'])
        ->and($stored['outcomes'])->toBe([
            'h1' => [$expected[0]],
            'h2' => [$expected[1]],
            'h3' => [StepRows::INTERRUPTED_RESULT],
        ])
        ->and($stored['rows'])->toBe([['h1', 'h2', 'h3']])
        ->and(denyOnlySession()->thread()->pendingApprovalIds())->toBe([]);
    // Each request of the step is denied: an approval beside a denial by
    // policy, with its reason; none is announced approved.
    Event::assertNotDispatched(ToolApproved::class);
    Event::assertDispatchedTimes(ToolDenied::class, 2);
    expect(Event::dispatched(ToolDenied::class, fn (ToolDenied $event): bool => $event->decidedBy === 'policy'
        && $event->reason === Session::UNVERIFIABLE_OFFER_REASON))->toHaveCount($policy);
    // The step is closed: it can never be resumed into an approval, and a
    // later resume runs nothing.
    expect(fn () => denyOnlySession()->approve('apr_1'))->toThrow(ApprovalNotPending::class);
    denyOnlySession()->send('');
    expect($this->ran)->toBe(['Paris'])
        ->and(denyOnlyOutcomes()['rows'])->toBe([['h1', 'h2', 'h3']]);
})->with([
    'deny one, approve the other' => [[['apr_1', false, 'No.'], ['apr_2', true]], ['No.', Session::UNVERIFIABLE_OFFER_REASON], 1],
    'approve one, deny the other' => [[['apr_1', true], ['apr_2', false]], [Session::UNVERIFIABLE_OFFER_REASON, 'User denied tool execution'], 1],
    'deny one, leave the other undecided' => [[['apr_2', false, 'No.']], ['No approval response provided', 'No.'], 0],
    'deny both' => [[['apr_1', false], ['apr_2', false, 'No.']], ['User denied tool execution', 'No.'], 0],
]);

it('refuses an approval alone, or a resume with a call undecided, writing nothing', function (string $how): void {
    $act = match ($how) {
        'one' => fn () => denyOnlySession()->approve('apr_1'),
        'every' => fn () => denyOnlySession()->decide([new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)]),
        'streamed' => fn () => iterator_to_array(denyOnlySession()->streamDecision([new ToolApprovalResponse('apr_1', true)]), false),
        'recorded' => fn () => (fn () => $this->recordDecisions([new ToolApprovalResponse('apr_1', true)]))->call(denyOnlySession()),
        'resume' => fn () => denyOnlySession()->send(''),
    };
    denyOnlyHostStep();
    $rows = denyOnlySession()->thread()->storedMessages()->count();
    $sent = $this->requests;
    Event::fake([ToolApproved::class, ToolDenied::class]);

    expect(fn () => $act())->toThrow(RunNotPermitted::class, RunNotPermitted::OFFER_PROBE_REQUIRED);

    expect(denyOnlySession()->thread()->storedMessages()->count())->toBe($rows)
        ->and($this->requests)->toBe($sent)
        ->and($this->ran)->toBe(['Paris'])
        ->and(denyOnlySession()->thread()->pendingApprovalIds())->toBe(['apr_1', 'apr_2']);
    Event::assertNotDispatched(ToolApproved::class);
    Event::assertNotDispatched(ToolDenied::class);
})->with([
    'one approval' => 'one',
    'every approval' => 'every',
    'a streamed approval, the other undecided' => 'streamed',
    'an approval recorded with no resume' => 'recorded',
    'a resume with nothing decided' => 'resume',
]);

it('writes a denial of the step only under the session lock', function (): void {
    denyOnlyHostStep();
    $rows = denyOnlySession()->thread()->storedMessages()->count();
    $caught = null;
    denyOnlySession()->lock(function () use (&$caught): void {
        try {
            denyOnlySession()->decide([new ToolApprovalResponse('apr_1', false), new ToolApprovalResponse('apr_2', true)]);
        } catch (Throwable $failure) {
            $caught = $failure;
        }
    }, waitSeconds: 0);

    expect($caught)->toBeInstanceOf(SessionLocked::class)
        ->and(denyOnlySession()->thread()->storedMessages()->count())->toBe($rows)
        ->and(denyOnlySession()->thread()->pendingApprovalIds())->toBe(['apr_1', 'apr_2'])
        ->and($this->ran)->toBe(['Paris']);
});

it('takes no model step past a spent allowance when the step is denied, and moves on with one left', function (int $maxSteps, int $steps): void {
    // Two model steps before the host's step: Paris's request, and the answer after it.
    config()->set('prism-harness.agent.modes.chat.max_steps', $maxSteps);
    denyOnlyHostStep();
    $sent = $this->requests;

    try {
        denyOnlySession()->decide([new ToolApprovalResponse('apr_1', false), new ToolApprovalResponse('apr_2', true)]);
    } catch (RunNotPermitted) {
        // A spent run may end refused; it still takes no model step.
    }

    expect($this->requests - $sent)->toBe($steps)
        ->and($this->ran)->toBe(['Paris'])
        ->and(denyOnlyOutcomes()['rows'])->toBe([['h1', 'h2', 'h3']]);
})->with(['spent' => [2, 0], 'one step left' => [8, 1]]);

it('carries its coded reason for an approval a mixed batch denies, in the stored decision, on the wire and in the returned result', function (): void {
    denyOnlyHostStep();
    $before = count(Http::recorded());

    $response = denyOnlySession()->decide([new ToolApprovalResponse('apr_1', false, 'No.'), new ToolApprovalResponse('apr_2', true)]);

    // Stored: the approval is recorded denied, with the coded reason.
    $decisions = [];
    foreach (denyOnlySession()->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_approval_responses'] ?? [] as $stored) {
            $decisions[$stored['approval_id']] = [$stored['approved'], $stored['reason'] ?? null];
        }
    }
    expect($decisions)->toMatchArray(['apr_1' => [false, 'No.'], 'apr_2' => [false, Session::UNVERIFIABLE_OFFER_REASON]]);

    // On the wire: the request after the decision answers h2 with it.
    $sent = array_slice(Http::recorded()->all(), $before);
    expect($sent)->not->toBeEmpty();
    $outputs = [];
    foreach ($sent[0][0]->data()['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $outputs[$item['call_id']] = $item['output'];
        }
    }
    expect($outputs['h2'] ?? null)->toBe(Session::UNVERIFIABLE_OFFER_REASON)
        ->and($outputs['h1'] ?? null)->toBe('No.');

    // Returned: the result the call is answered with names it too.
    $returned = [];
    foreach ($response->response->messages as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $returned[$result->toolCallId] = $result->result;
            }
        }
    }
    expect($returned['h2'] ?? null)->toBe(Session::UNVERIFIABLE_OFFER_REASON);
});
