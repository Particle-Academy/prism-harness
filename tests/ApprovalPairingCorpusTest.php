<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\SentRequests;

// The cross-language approval-pairing corpus (harness-approval-pairing, G-392).
// Every row's `expected` was written by hand before any language ran. This
// runner drives the real runtime through Prism's OpenAI Responses handler over
// faked HTTP: the first reply is the row's calls, each with `id` and `call_id`
// equal to the row's id, and every later reply is the text `done`. `echo` is
// gated by mode and `free` is not. Each round decides the listed approvals with
// one decide() call, which resumes once with an empty prompt; a decision the
// harness refuses is swallowed, and the round still resumes once.

/** What the corpus tools did. Static because a tool closure outlives the test's scope. */
final class PairingCorpusRan
{
    /** @var list<int> */
    public static array $echo = [];

    public static int $free = 0;

    /** Run once inside the next echo call's body (0.6.0, round 17): a host writing while it runs. */
    public static ?Closure $during = null;

    /**
     * The G-493 negative control: a runtime that runs an approved call once
     * its tool is registered. Set only by the control test, never by a row.
     */
    public static bool $shim = false;

    /** @var list<string> the code of each resume the harness refused to start (0.10.0) */
    public static array $resumeRefusals = [];

    /** @var list<string> the code of each batch of decisions the harness refused to record (0.10.0) */
    public static array $decisionRefusals = [];

    /** The G-493 kinds (0.9.0): echo is supplied by no source while the step parks. */
    public const UNSUPPLIED = ['unsupplied_at_park_resume', 'unsupplied_at_park_new_message', 'unsupplied_after_copy_resume'];
}

/**
 * One resume (an empty-prompt send, or a new message): a resume the harness
 * refuses to start (0.10.0: a step with no offer the harness recorded,
 * `offer_probe_required`) is recorded by its code, in order, and the row
 * goes on.
 */
function approvalPairingResume(string $prompt = ''): void
{
    try {
        approvalPairingSession()->send($prompt);
    } catch (RunNotPermitted $refused) {
        PairingCorpusRan::$resumeRefusals[] = $refused->code();
    }
}

/**
 * Record a decision for every pending approval, with no resume: a batch the
 * harness refuses to record (0.10.0: an approval of a step with no offer the
 * harness recorded, `offer_probe_required`) is recorded by its code, in
 * order, and the row goes on.
 *
 * @param  list<ToolApprovalRequest>  $pending
 */
function approvalPairingRecord(array $pending, bool $approved): void
{
    $session = approvalPairingSession();
    try {
        (fn () => $this->recordDecisions(array_map(fn ($p): ToolApprovalResponse => new ToolApprovalResponse($p->approvalId, $approved), $pending)))->call($session);
    } catch (RunNotPermitted $refused) {
        PairingCorpusRan::$decisionRefusals[] = $refused->code();
    }
}

/** @return list<array<string, mixed>> */
function approvalPairingCorpus(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/Fixtures/harness-approval-pairing.json'), true)['cases'];
}

function approvalPairingSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('corpus');
}

/**
 * @param  array<string, mixed>  $row
 * @return array{approvals: int, free: int, ran: list<int>, decided: list<bool|null>, outcomes?: list<string|null>, later_outcomes?: list<string|null>, refusals?: list<string|null>, sent?: bool, turn?: array<string, mixed>}
 */
function recordApprovalPairingRow(array $row): array
{
    PairingCorpusRan::$echo = [];
    PairingCorpusRan::$free = 0;
    PairingCorpusRan::$during = null;
    PairingCorpusRan::$resumeRefusals = [];
    PairingCorpusRan::$decisionRefusals = [];

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['echo', 'free']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['echo']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 6);

    // 0.9.0 (G-493): echo is listed and gated, and no source supplies it
    // while the step parks; it is registered only after the approval.
    $unsupplied = in_array($row['supersede'] ?? null, PairingCorpusRan::UNSUPPLIED, true);
    $echo = (new Tool)->as('echo')->for('Echo.')->withNumberParameter('n', 'A number')
        ->using(function (int|float $n): string {
            PairingCorpusRan::$echo[] = (int) $n;
            if (PairingCorpusRan::$during !== null) {
                $during = PairingCorpusRan::$during;
                PairingCorpusRan::$during = null;
                $during();
            }

            return 'ok';
        });
    app(ToolRegistry::class)->registerMany([
        ...($unsupplied ? [] : [$echo]),
        (new Tool)->as('free')->for('Free.')
            ->using(function (): string {
                PairingCorpusRan::$free++;

                return 'free ok';
            }),
    ]);

    $count = 0;
    $bodies = [];
    Http::fake(function (Request $request) use ($row, &$count, &$bodies, $unsupplied) {
        $count++;
        $bodies[] = json_decode((string) $request->body(), true);
        // 0.3.0 (G-404): the new message's own request fails, as a provider outage does.
        if (($row['supersede'] ?? null) === 'new_message_failed' && $count === 2) {
            throw new RuntimeException('provider down');
        }
        $output = $count === 1 && ! $unsupplied
            ? array_map(fn (array $call): array => [
                'id' => $call['id'], 'type' => 'function_call', 'status' => 'completed',
                'arguments' => json_encode((object) $call['args']), 'call_id' => $call['id'], 'name' => $call['name'],
            ], $row['calls'])
            : [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'done', 'refusal' => null]]]];

        return Http::response(['id' => 'resp_'.$count, 'object' => 'response', 'created_at' => 1741989983, 'status' => 'completed',
            'model' => 'gpt-4o-2024-08-06', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });

    // 0.7.0 (G-387 round 18, A20): a host records a decision of every
    // pending approval at RunFinished of the parking turn, before send()
    // returns; the turn's shape is read from that response.
    $window = in_array($row['supersede'] ?? null, ['approved_in_window', 'denied_in_window'], true);
    $windowIds = [];
    if ($window) {
        Event::listen(RunFinished::class, function () use (&$windowIds, $row): void {
            if ($windowIds !== []) {
                return;
            }
            $windowIds = approvalPairingSession()->thread()->pendingApprovalIds();
            approvalPairingSession()->thread()->record([new ToolResultMessage([], array_map(
                fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, $row['supersede'] === 'approved_in_window'), $windowIds))]);
        });
    }

    $parked = approvalPairingSession()->send('go');
    $pending = $parked->pendingApprovals();
    if ($unsupplied) {
        // The host's step, through the session's thread, while no source supplies echo.
        $pending = array_map(fn (array $call): ToolApprovalRequest => new ToolApprovalRequest('apr_'.$call['id'], $call['id']), $row['calls']);
        $copied = [];
        if ($row['supersede'] === 'unsupplied_after_copy_resume') {
            // An answered call first, then an exact copy of it ahead of the row's calls.
            $f1 = new ToolCall('f1', 'free', [], 'f1');
            approvalPairingSession()->thread()->record([new UserMessage('Free first.'), new AssistantMessage('', [$f1]),
                new ToolResultMessage([new ToolResult('f1', 'free', [], 'free ok', 'f1')]), new UserMessage('Now echo.')]);
            $copied = [new ToolCall('f1', 'free', [], 'f1')];
        }
        approvalPairingSession()->thread()->record([new AssistantMessage('', [...$copied, ...array_map(
            fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['args'], $call['id']), $row['calls'])], [], $pending)]);
    }
    $turn = null;
    if ($window) {
        Event::forget(RunFinished::class);
        $turn = ['awaiting_approval' => $parked->awaitingApproval(), 'pending' => count($pending),
            'decided_awaiting_resume' => $parked->decidedAwaitingResume, 'stopped_because' => $parked->stoppedBecause];
        $pending = array_map(fn (string $id): ToolApprovalRequest => new ToolApprovalRequest($id, ''), $windowIds);
    }

    // DECISION B (0.2.0): a row that supersedes the parked step, recorded by
    // a host (outside the run that owns the step), or a new message.
    match ($row['supersede'] ?? null) {
        null => null,
        'assistant_tool_step' => approvalPairingSession()->thread()->record([new AssistantMessage('', [new ToolCall('later', 'free', [])])]),
        'assistant_text' => approvalPairingSession()->thread()->record([new AssistantMessage('A later answer.')]),
        'user' => approvalPairingSession()->thread()->record([new UserMessage('A later message.')]),
        // A caller naming the step's OWN run id: still outside it.
        'user_owning_run_id' => approvalPairingSession()->thread()->record([new UserMessage('A later message.')], $parked->runId),
        'new_message' => approvalPairingSession()->send('Something else.'),
        // 0.4.0 (G-387 round 15): a host records a COPY of the parked step
        // that keeps its approval requests but alters each call's arguments
        // (n + 100), before any decision; or, `_after_approval`, after every
        // pending approval was recorded approved and before the resume.
        'altered_copy' => approvalPairingAlteredCopy($row, $pending),
        'altered_copy_after_approval' => (function () use ($row, $pending): void {
            approvalPairingRecord($pending, true);
            approvalPairingAlteredCopy($row, $pending);
            approvalPairingResume();
        })(),
        // 0.5.0 (G-387 round 16): a host records a result for the first
        // gated call before any decision: its approval is closed (item 2).
        'host_result' => (function () use ($row): void {
            $call = array_values(array_filter($row['calls'], fn (array $call): bool => $call['name'] === 'echo'))[0];
            approvalPairingSession()->thread()->record([new ToolResultMessage([new ToolResult($call['id'], $call['name'], $call['args'], 'host')])]);
        })(),
        // 0.5.0 (G-387 round 16): every pending approval recorded approved,
        // one resume runs them, then a host records a denial of each: it
        // never stood (item 1).
        'denial_after_run' => (function () use ($pending): void {
            approvalPairingRecord($pending, true);
            approvalPairingResume();
            approvalPairingSession()->thread()->record([new ToolResultMessage([], array_map(
                fn ($p): ToolApprovalResponse => new ToolApprovalResponse($p->approvalId, false, 'Too late.'), $pending))]);
        })(),
        // 0.8.0 (G-472, DENIAL WINS): every pending approval recorded
        // approved, then denied, both before any resume; then one resume.
        'denied_before_run' => (function () use ($pending): void {
            approvalPairingRecord($pending, true);
            approvalPairingRecord($pending, false);
            approvalPairingResume();
        })(),
        // 0.6.0 (G-387 round 17, item 1): every pending approval recorded
        // approved, and WHILE the resume runs the call a host records a user
        // row (or an assistant text row); then one more turn, `later`.
        'concurrent_user', 'concurrent_text' => (function () use ($row, $pending): void {
            approvalPairingRecord($pending, true);
            PairingCorpusRan::$during = fn () => approvalPairingSession()->thread()->record([$row['supersede'] === 'concurrent_user'
                ? new UserMessage('A host row while the call runs.') : new AssistantMessage('A host note while the call runs.')]);
            approvalPairingResume();
            approvalPairingResume('later');
        })(),
        // 0.9.0 (G-493): every pending approval recorded approved with no
        // resume, echo registered, then one empty resume or a new message.
        'unsupplied_at_park_resume', 'unsupplied_at_park_new_message', 'unsupplied_after_copy_resume' => (function () use ($row, $pending, $echo): void {
            if (($row['approval_route'] ?? 'decision') === 'host_row') {
                // The host writes each approval as approved in a thread row,
                // past the decision path.
                approvalPairingSession()->thread()->record([new ToolResultMessage([], array_map(
                    fn ($p): ToolApprovalResponse => new ToolApprovalResponse($p->approvalId, true), $pending))]);
            } else {
                approvalPairingRecord($pending, true);
            }
            app(ToolRegistry::class)->register($echo);
            if (PairingCorpusRan::$shim) {
                // The defect the row must catch: the approved call runs now
                // that its tool is registered, and its result is stored.
                approvalPairingSession()->thread()->record([new ToolResultMessage(array_map(
                    fn (array $call): ToolResult => new ToolResult($call['id'], $call['name'], $call['args'], (string) $echo->handle(...$call['args']), $call['id']), $row['calls']))]);
            }
            approvalPairingResume($row['supersede'] === 'unsupplied_at_park_new_message' ? 'Something else.' : '');
        })(),
        // 0.7.0: one resume acts on the decisions recorded in the window.
        'approved_in_window', 'denied_in_window' => approvalPairingResume(),
        // 0.3.0 (G-404): a new message whose turn then fails.
        'new_message_failed' => (function (): void {
            try {
                approvalPairingSession()->send('Something else.');
            } catch (RuntimeException) {
                // The turn failed; what it recorded before it stands.
            }
        })(),
    };

    // SEGMENT OWNERSHIP (0.2.0, round 13b): a later step a host records
    // after the park, each echo call asking its own approval
    // (`apr_later_<k>`, k counting the step's echo calls), then ONE result
    // row a host records right after it.
    $later = $row['later'] ?? null;
    $laterIds = [];
    if ($later !== null) {
        $requests = [];
        foreach ($later['calls'] as $call) {
            if ($call['name'] === 'echo') {
                $laterIds[] = $id = 'apr_later_'.count($laterIds);
                $requests[] = new ToolApprovalRequest($id, $call['id'], ToolApprovalRequest::ARGUMENTS_AS_SENT);
            }
        }
        approvalPairingSession()->thread()->record([new AssistantMessage('', array_map(
            fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['args']), $later['calls']), [], $requests)]);
        $result = $later['result'];
        approvalPairingSession()->thread()->record([new ToolResultMessage(
            [new ToolResult($result['id'], $result['name'], $result['args'], $result['result'])],
            array_map(fn (int $k): ToolApprovalResponse => new ToolApprovalResponse($laterIds[$k], true), $result['approved']),
        )]);
    }

    // A decision refused at record time comes first: every record is made
    // before the first round.
    $refusals = PairingCorpusRan::$decisionRefusals;
    // The later step's rounds first, while its approvals are pending, then
    // the row's rounds on the first step's approvals.
    $rounds = [
        ...array_map(fn (array $round): array => [$round, $laterIds], $later['rounds'] ?? []),
        ...array_map(fn (array $round): array => [$round, array_map(fn ($p): string => $p->approvalId, $pending)], $row['rounds']),
    ];
    foreach ($rounds as [$round, $ids]) {
        $decisions = array_map(
            fn (array $decision): ToolApprovalResponse => new ToolApprovalResponse($ids[$decision[0]], $decision[1]),
            $round,
        );
        try {
            approvalPairingSession()->decide($decisions);
            $refusals[] = null;
        } catch (ApprovalNotPending $refused) {
            // The code each round was refused with, or null (0.2.0).
            $refusals[] = $refused->code();
            approvalPairingResume();
        } catch (RunNotPermitted $refused) {
            // 0.10.0: decided, and the resume it starts refused to start.
            $refusals[] = null;
            PairingCorpusRan::$resumeRefusals[] = $refused->code();
        }
    }
    for ($i = 0; $i < ($later['resumes'] ?? 0); $i++) {
        approvalPairingResume();
    }

    $ran = PairingCorpusRan::$echo;
    sort($ran);
    // The decision the thread RECORDED for each approval, in issue order
    // (0.2.0): the first answer, or null when none was recorded. On a step
    // whose call ids repeat every recorded decision is a denial.
    $recorded = approvalPairingSession()->thread()->approvalDecisions();
    $decided = array_map(fn ($request): ?bool => $recorded[$request->approvalId] ?? null, $pending);

    $outcome = ['approvals' => count($pending), 'free' => PairingCorpusRan::$free, 'ran' => $ran, 'decided' => $decided];
    if (array_key_exists('supersede', $row) || $later !== null) {
        // The result each call of a step ended with, in call order: its
        // first result IN ITS STEP'S SEGMENT (the rows after the step and
        // before the next assistant row with tool calls), or null.
        $segments = approvalPairingSegments();
        // 0.9.0: the copy row's parked step is the second step with calls.
        $outcome['outcomes'] = approvalPairingSegmentOutcomes($row['calls'], $segments[($row['supersede'] ?? null) === 'unsupplied_after_copy_resume' ? 1 : 0] ?? []);
        if ($later !== null) {
            $outcome['later_outcomes'] = approvalPairingSegmentOutcomes($later['calls'], $segments[1] ?? []);
        }
        $outcome['refusals'] = $refusals;
    }
    if (in_array($row['supersede'] ?? null, ['concurrent_user', 'concurrent_text'], true)) {
        // 0.6.0: whether every request the fake model received answers every
        // call of every step it carries, exactly once, in that step's own
        // result run.
        $outcome['sent'] = SentRequests::since() === [];
    }
    if ($turn !== null) {
        $outcome['turn'] = $turn;
    }
    if (PairingCorpusRan::$decisionRefusals !== [] && ! array_key_exists('refusals', $outcome)) {
        // 0.10.0: a batch of decisions the harness refused to record is a
        // refused decision, read where every refused decision is.
        $outcome['refusals'] = $refusals;
    }
    if (PairingCorpusRan::$resumeRefusals !== []) {
        // 0.10.0: the code of each resume the harness refused to start, in order.
        $outcome['resume_refusals'] = PairingCorpusRan::$resumeRefusals;
    }
    if ($unsupplied) {
        // 0.9.0: what each call was given on the wire, in the last request
        // that carried an output for it.
        $outcome['wire_outcomes'] = approvalPairingWireOutcomes($row['calls'], $bodies);
    }

    return $outcome;
}

/**
 * The host's copy of the parked step (0.4.0): every call again under its id
 * and tool, its `n` + 100, and every request kept, under the same approval id
 * and call id.
 *
 * @param  array<string, mixed>  $row
 * @param  list<ToolApprovalRequest>  $pending
 */
function approvalPairingAlteredCopy(array $row, array $pending): void
{
    approvalPairingSession()->thread()->record([new AssistantMessage('', array_map(
        fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], ['n' => ($call['args']['n'] ?? 0) + 100]), $row['calls']), [],
        array_map(fn (ToolApprovalRequest $p): ToolApprovalRequest => new ToolApprovalRequest($p->approvalId, $p->toolCallId, ToolApprovalRequest::ARGUMENTS_AS_SENT), $pending))],
        toolNames: ['echo', 'free']);
}

/**
 * For each call, the output the LAST request carrying an output for it gave
 * it, read from the request bodies the fake model received; null if none.
 *
 * @param  list<array<string, mixed>>  $calls
 * @param  list<mixed>  $bodies
 * @return list<string|null>
 */
function approvalPairingWireOutcomes(array $calls, array $bodies): array
{
    $sent = array_fill(0, count($calls), null);
    foreach ($bodies as $body) {
        foreach (is_array($body['input'] ?? null) ? $body['input'] : [] as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'function_call_output') {
                continue;
            }
            foreach ($calls as $at => $call) {
                if (($item['call_id'] ?? null) === $call['id']) {
                    $sent[$at] = is_string($item['output'] ?? null) ? $item['output'] : (string) json_encode($item['output'] ?? null);
                }
            }
        }
    }

    return $sent;
}

/**
 * The tool_results entries of each step's segment, oldest first: one list
 * per assistant row with tool calls, in thread order.
 *
 * @return list<list<array<string, mixed>>>
 */
function approvalPairingSegments(): array
{
    $segments = [];
    foreach (approvalPairingSession()->thread()->storedMessages()->orderBy('position')->get() as $stored) {
        if ($stored->type === 'assistant' && ($stored->payload['tool_calls'] ?? []) !== []) {
            $segments[] = [];

            continue;
        }
        if ($segments !== [] && $stored->type === 'tool_result') {
            foreach ($stored->payload['tool_results'] ?? [] as $entry) {
                $segments[count($segments) - 1][] = $entry;
            }
        }
    }

    return $segments;
}

/**
 * The first result each call got in its segment, in call order, or null. An
 * entry is a call's by exact arguments, then id and tool name, then id: the
 * first call so matched with no result yet; an entry whose match already has
 * one is a repeat, and an entry that matches no call counts for nothing.
 *
 * @param  list<array<string, mixed>>  $calls
 * @param  list<array<string, mixed>>  $entries
 * @return list<string|null>
 */
function approvalPairingSegmentOutcomes(array $calls, array $entries): array
{
    $first = array_fill(0, count($calls), null);
    foreach ($entries as $entry) {
        $args = is_array($entry['args'] ?? null) ? $entry['args'] : [];
        foreach ([
            fn (array $call): bool => $call['id'] === $entry['tool_call_id'] && $call['name'] === $entry['tool_name'] && $call['args'] == $args,
            fn (array $call): bool => $call['id'] === $entry['tool_call_id'] && $call['name'] === $entry['tool_name'],
            fn (array $call): bool => $call['id'] === $entry['tool_call_id'],
        ] as $matches) {
            $matched = array_keys(array_filter($calls, $matches));
            if ($matched === []) {
                continue;
            }
            $open = array_values(array_filter($matched, fn (int $at): bool => $first[$at] === null));
            if ($open !== []) {
                $first[$open[0]] = (string) $entry['result'];
            }

            break;
        }
    }

    return $first;
}

it('has rows', function (): void {
    expect(approvalPairingCorpus())->not->toBeEmpty();
});

it('records the corpus row', function (array $row): void {
    expect(recordApprovalPairingRow($row))->toBe($row['expected']);
})->with(function (): array {
    $rows = [];
    foreach (approvalPairingCorpus() as $row) {
        $rows[$row['id'].': '.$row['title']] = [$row];
    }

    return $rows;
});

// G-493 (d): the negative control. A runner whose runtime runs the approved
// call once its tool is registered must fail both unsupplied-at-park rows,
// or the rows do not pin the rule.
it('fails both unsupplied-at-park rows for a runtime that runs the approved call once its tool is registered (G-493, negative control)', function (array $row): void {
    PairingCorpusRan::$shim = true;
    try {
        $shimmed = recordApprovalPairingRow($row);
    } finally {
        PairingCorpusRan::$shim = false;
    }

    expect($shimmed)->not->toBe($row['expected'])
        ->and($shimmed['ran'])->toBe([1]);
})->with(function (): array {
    $rows = [];
    foreach (approvalPairingCorpus() as $row) {
        if (in_array($row['supersede'] ?? null, PairingCorpusRan::UNSUPPLIED, true)) {
            $rows[$row['id']] = [$row];
        }
    }

    return $rows;
});

// The position-reader negative control for apr-0035 (G-493, review round 5)
// is retired with 0.10.0: the row's step is a host step, and its resume is
// refused (offer_probe_required) before any reader of the supplied-at-park
// record runs, so no reader can make the row fail. The record is read only
// on a step the runtime wrote.

// A decision the harness refuses to record is reported where the corpus
// reads every refused decision: in `refusals`, in the order it was refused.
it('reports a decision refused at record time in refusals, in the corpus shape', function (string $supersede): void {
    $outcome = recordApprovalPairingRow([
        'id' => 'record-refusal-shape', 'approval_route' => 'decision', 'supersede' => $supersede,
        'calls' => [['id' => 'c1', 'name' => 'echo', 'args' => ['n' => 1]]], 'rounds' => [],
    ]);

    expect($outcome['refusals'] ?? null)->toBe(['offer_probe_required'])
        ->and($outcome)->not->toHaveKey('decision_refusals')
        ->and($outcome['ran'])->toBe([])
        ->and($outcome['decided'])->toBe([null]);
})->with(PairingCorpusRan::UNSUPPLIED);

// An approval a host writes as a thread row, past the decision path, is
// recorded as written. A step parked with no offer the harness recorded is
// resumed by no route: the resume is refused and the call never runs.
it('records a host row approval as written, past the decision path', function (string $supersede, ?string $outcome): void {
    $got = recordApprovalPairingRow([
        'id' => 'host-row-route', 'approval_route' => 'host_row', 'supersede' => $supersede,
        'calls' => [['id' => 'c1', 'name' => 'echo', 'args' => ['n' => 1]]], 'rounds' => [],
    ]);

    $expected = ['approvals' => 1, 'free' => 0, 'ran' => [], 'decided' => [true], 'outcomes' => [$outcome], 'refusals' => []];
    if ($outcome === null) {
        $expected['resume_refusals'] = ['offer_probe_required'];
    }
    expect($got)->toBe([...$expected, 'wire_outcomes' => [$outcome]]);
})->with([
    'resume' => ['unsupplied_at_park_resume', null],
    'new message' => ['unsupplied_at_park_new_message', 'Tool call was not run because a later step replaced it'],
    'after a copy' => ['unsupplied_after_copy_resume', null],
]);
