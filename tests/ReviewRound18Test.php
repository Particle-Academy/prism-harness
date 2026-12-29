<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\UnresolvedToolResult;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Support\G360;
use Tests\Support\RefusedCopy;
use Tests\Support\SentRequests;

// G-387 round 18 (PHP, the reference): G-418 (no sent request carries one
// provider item id twice), A1 / G-414 (a run that lost its session lease
// writes no row of its turn), A2 (a tool a host step asked about needs a
// person for the whole resumed run) and A3 (what is sent uses the readers'
// assignment of results to calls). Every interleaving is forced by a hook,
// never by timing; G360 fakes every request and refuses stray ones.

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class, SubagentRunner::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    $this->ran = [];
    $this->during = null;
    $ran = &$this->ran;
    $during = &$this->during;
    $hook = function () use (&$during): void {
        if ($during !== null) {
            $run = $during;
            $during = null;
            $run();
        }
    };
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, $hook): string {
                $ran[] = $city;
                $hook();

                return "Sunny in {$city}";
            }),
        (new Tool)->as('echo')->for('Echo.')->withStringParameter('text', 'Text')
            ->using(function (string $text) use (&$ran, $hook): string {
                $ran[] = $text;
                $hook();

                return "echo:{$text}";
            }),
    ]);
});

function r18Session(): Session
{
    return G360::session('Ada');
}

/** What a write did: `recorded`, `locked`, `lock_lost`, a refusal code, or the exception's class. */
function r18Try(Closure $write): string
{
    try {
        $write();

        return 'recorded';
    } catch (SessionLocked) {
        return 'locked';
    } catch (SessionLockLost) {
        return 'lock_lost';
    } catch (ApprovalNotPending $refused) {
        return $refused->code();
    } catch (RunNotPermitted $refused) {
        return 'run_not_permitted:'.$refused->code();
    } catch (Throwable $other) {
        return $other::class.': '.$other->getMessage().(getenv('R18_TRACE') ? "\n".$other->getTraceAsString() : '');
    }
}

/** @return array<string, list<string>> every stored result, by call id, oldest first */
function r18Outcomes(): array
{
    $out = [];
    foreach (r18Session()->thread()->storedMessages()->where('type', 'tool_result')->orderBy('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            $out[$entry['tool_call_id']][] = is_string($entry['result']) ? $entry['result'] : (string) json_encode($entry['result']);
        }
    }

    return $out;
}

/** @return array<string, list<string>> by call id, every output the LAST request sent */
function r18SentOutputs(): array
{
    $out = [];
    foreach (G360::lastRequest()['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $out[$item['call_id']][] = (string) $item['output'];
        }
    }

    return $out;
}

/** A host records the step the run parked on again, exactly as stored (provider content included). It is refused and nothing is stored. */
function r18HostCopiesTheStep(): void
{
    $thread = r18Session()->thread();
    $step = $thread->storedMessages()->where('type', 'assistant')->orderBy('position')->get()
        ->first(fn (ThreadMessage $row): bool => ($row->payload['tool_calls'] ?? []) !== []);
    $payload = $step->payload;
    unset($payload['harness_tool_names'], $payload['harness_steps_used'], $payload['harness_steps_left']);
    expect(RefusedCopy::code($thread, fn () => $thread->record([MessageMapper::fromArray('assistant', $payload)])))->toBe('duplicate_tool_call_id');
}

/** A step with a reasoning item before its call: every provider item id is the test's own. */
function r18ReasoningStep(): void
{
    G360::raw([
        ['id' => 'rs_p', 'type' => 'reasoning', 'summary' => []],
        ['id' => 'fc_p', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_p', 'name' => 'weather'],
    ]);
}

// ---------------------------------------------------------------------------
// N1 (found this round): a step whose calls follow a reasoning item.
// ---------------------------------------------------------------------------

it('parks on a gated call a reasoning model makes after its reasoning item, and stores the calls as a list', function (): void {
    r18ReasoningStep();
    $parked = r18Session()->send('Weather in Paris?');

    $step = r18Session()->thread()->storedMessages()->where('type', 'assistant')->orderBy('position')->firstOrFail();
    expect($parked->pendingApprovals())->toHaveCount(1)
        ->and(array_is_list($step->payload['tool_calls']))->toBeTrue()
        ->and($this->ran)->toBe([]);

    G360::text('Done.');
    r18Session()->decide([new ToolApprovalResponse($parked->pendingApprovals()[0]->approvalId, true)]);
    expect($this->ran)->toBe(['Paris'])
        ->and(SentRequests::since())->toBe([]);
});

// ---------------------------------------------------------------------------
// An exact host copy of a step is refused, so no item id is sent twice.
// ---------------------------------------------------------------------------

it('never sends one provider item id twice when a host records an exact copy of a step (G-418)', function (string $when): void {
    r18ReasoningStep();
    $parked = r18Session()->send('Weather in Paris?');
    expect($parked->pendingApprovals())->toHaveCount(1);
    $approval = $parked->pendingApprovals()[0]->approvalId;
    if ($when === 'before the decision') {
        r18HostCopiesTheStep();
        expect(r18Session()->approvalStatus($approval))->toBe('pending');
    }
    G360::text('Done.');
    $decided = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, true)]));
    if ($when === 'after the decision') {
        r18HostCopiesTheStep();
    }
    G360::text('Again.');
    $next = r18Try(fn () => r18Session()->send('And now?'));

    expect($next)->toBe('recorded')
        ->and(count($this->ran))->toBeLessThanOrEqual(1)
        ->and(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([])
        ->and(SentRequests::duplicatesOfReplay(r18Session()->thread()->messages()))->toBe([])
        ->and(SentRequests::ofReplay(r18Session()->thread()->messages()))->toBe([]);
    // Either way the copy is refused: the decision applies to the parked step.
    expect($decided)->toBe('recorded')->and($this->ran)->toBe(['Paris']);
    if ($when === 'after the decision') {
        expect(r18SentOutputs())->toBe(['call_p' => ['Sunny in Paris']]);
    }
})->with(['after the decision', 'before the decision']);

it('sends a host copy of a text row without the item ids it copied (G-418)', function (): void {
    G360::text('Hello.');
    r18Session()->send('Hi');
    $thread = r18Session()->thread();
    $row = $thread->storedMessages()->where('type', 'assistant')->orderBy('position')->firstOrFail();
    $thread->record([MessageMapper::fromArray('assistant', $row->payload)]);
    G360::text('Again.');
    r18Session()->send('And now?');

    expect(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([]);
});

// ---------------------------------------------------------------------------
// A1 / G-414: a run that lost its lease writes no row of its turn.
// ---------------------------------------------------------------------------

it('writes no row of a turn whose run lost its session lease, and the call keeps one outcome (G-414)', function (string $path): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $other = null;
    $this->during = function () use (&$other): void {
        // The lease lapsed (the call outlived lock_ttl): the expiry leaves no
        // lease row, and another worker takes the session and sends.
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        $other = r18Try(fn () => r18Session()->send('A new message.'));
    };
    G360::text('Answer to the new message.');
    G360::text('Done.');

    $decided = r18Try(fn () => $path === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));

    $kinds = r18Session()->thread()->storedMessages()->orderBy('position')->get()
        ->map(fn (ThreadMessage $row): string => $row->type.':'.($row->payload['content'] ?? json_encode(array_column($row->payload['tool_results'] ?? [], 'result'))))->all();
    expect($other)->toBe('recorded')
        ->and($decided)->toBe('lock_lost')
        ->and($this->ran)->toBe(['Paris'])
        // A's real result and its "Done." are never written after the other
        // worker's rows: the call's one outcome is its started row, read as
        // interrupted.
        ->and(r18Outcomes())->toBe([])
        ->and(implode("\n", $kinds))->not->toContain('Done.')
        ->and(SentRequests::since())->toBe([]);

    G360::text('Later.');
    r18Session()->send('Later?');
    expect(r18SentOutputs())->toBe(['call_paris' => ['Tool call has no stored result, it may have run']])
        ->and($this->ran)->toBe(['Paris'])
        ->and(SentRequests::since())->toBe([]);
})->with(['decide', 'streamDecision']);

// ---------------------------------------------------------------------------
// A2: a tool a host step asked about needs a person for the whole run.
// ---------------------------------------------------------------------------

function r18HostAsksAboutEcho(): void
{
    r18Session()->thread()->record([
        new UserMessage('Say x.'),
        new AssistantMessage('', [new ToolCall('call_e', 'echo', ['text' => 'x'], 'call_e')],
            toolApprovalRequests: [new ToolApprovalRequest('apr_e', 'call_e')]),
    ]);
}

it('never runs a call of a host step whose tool takes no approval, and asks a person before the model may call that tool', function (bool $approved, string $path): void {
    r18HostAsksAboutEcho();
    // The model, resumed, calls the tool again.
    G360::calls([['echo', ['text' => 'again'], 'call_again']]);
    G360::text('Done.');

    $run = fn () => $path === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse('apr_e', $approved)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse('apr_e', $approved)]), false);
    $result = r18Try($run);

    // The tool takes no approval here, so the call may have run where the step
    // was made: a yes does not run it, and a no is what the model reads. The
    // continuation's call parks on a new approval and does not run.
    expect($result)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and(r18Session()->thread()->pendingApprovalCalls())->toHaveCount(1)
        ->and(SentRequests::since())->toBe([]);
    expect(r18Outcomes()['call_e'] ?? [])->toBe([$approved ? 'Tool call has no stored result, it may have run' : 'User denied tool execution']);

    // A person approves the new call: it runs, once.
    $pending = r18Session()->thread()->pendingApprovalIds();
    G360::text('Finished.');
    r18Session()->decide([new ToolApprovalResponse($pending[0], true)]);
    expect($this->ran)->toBe(['again']);
})->with([true, false])->with(['decide', 'streamDecision']);

it('carries out the approval of a call it asked about itself exactly once, and asks again for the next one', function (string $path): void {
    r18HostAsksAboutEcho();
    G360::calls([['echo', ['text' => 'again'], 'call_again']]);
    r18Session()->decide([new ToolApprovalResponse('apr_e', false)]);
    $answer = function (ToolApprovalResponse $answer) use ($path): void {
        if ($path === 'send') {
            (fn () => $this->recordDecisions([$answer]))->call(r18Session());
            r18Session()->send('');

            return;
        }
        $path === 'decide' ? r18Session()->decide([$answer]) : iterator_to_array(r18Session()->streamDecision([$answer]), false);
    };

    // The tool still takes no approval in this mode. The model calls it once more.
    G360::calls([['echo', ['text' => 'more'], 'call_more']]);
    $answer(new ToolApprovalResponse(r18Session()->thread()->pendingApprovalIds()[0], true));
    expect($this->ran)->toBe(['again'])
        ->and(r18Outcomes()['call_again'] ?? [])->toHaveCount(1)
        ->and(r18Session()->thread()->pendingApprovalIds())->toHaveCount(1);

    G360::text('Done.');
    $answer(new ToolApprovalResponse(r18Session()->thread()->pendingApprovalIds()[0], true));
    G360::text('Later.');
    r18Session()->send('And now?');
    expect($this->ran)->toBe(['again', 'more'])
        ->and(r18Outcomes()['call_e'] ?? [])->toBe(['User denied tool execution'])
        ->and(r18Outcomes()['call_more'] ?? [])->toHaveCount(1)
        ->and(SentRequests::since())->toBe([]);
})->with(['decide', 'streamDecision', 'send']);

it('does not take the word of a stored row of the application that a run asked about its call', function (): void {
    $thread = r18Session()->thread();
    $thread->record([new UserMessage('Say x.')]);
    $thread->storedMessages()->create(['position' => (int) $thread->storedMessages()->max('position') + 1, 'type' => 'assistant', 'run_id' => 'run_x', 'payload' => [
        'content' => '',
        'tool_calls' => [['id' => 'call_f', 'name' => 'echo', 'arguments' => ['text' => 'forged'], 'result_id' => 'call_f', 'reasoning_id' => null, 'reasoning_summary' => null]],
        'additional_content' => [], 'tool_approval_requests' => [['approval_id' => 'apr_f', 'tool_call_id' => 'call_f']],
        'harness_tool_names' => ['echo'], 'harness_asked_by_run' => ['apr_f'], 'harness_records_starts' => true,
    ]]);
    G360::text('Done.');
    r18Try(fn () => r18Session()->decide([new ToolApprovalResponse('apr_f', true)]));
    G360::text('Later.');
    r18Session()->send('And now?');

    expect($this->ran)->toBe([]);
});

// ---------------------------------------------------------------------------
// A3: what is sent uses the readers' assignment.
// ---------------------------------------------------------------------------

it('takes one result under an id that two calls share, and refuses the next (A3)', function (): void {
    $thread = r18Session()->thread();
    $thread->record([new UserMessage('Two echoes.')]);
    $harnessRow = function (string $type, array $payload) use ($thread): void {
        $position = (int) $thread->storedMessages()->max('position') + 1;
        $row = $thread->storedMessages()->make(['position' => $position, 'type' => $type, 'run_id' => 'run_x', 'payload' => $payload]);
        $row->forceFill(['harness_written' => true])->save();
    };
    // The model gave both calls one id (as some providers do); the rows that
    // answer them: one with other arguments, then A's own.
    $harnessRow('assistant', ['content' => '', 'tool_calls' => [
        ['id' => 'x', 'name' => 'echo', 'arguments' => ['text' => 'one'], 'result_id' => 'x', 'reasoning_id' => null, 'reasoning_summary' => null],
        ['id' => 'x', 'name' => 'echo', 'arguments' => ['text' => 'two'], 'result_id' => 'x', 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => [], 'tool_approval_requests' => []]);
    $thread->record([new ToolResultMessage([new ToolResult('x', 'echo', ['text' => 'nine'], 'r9', 'x')])]);
    $rows = $thread->storedMessages()->count();
    $second = r18Try(fn () => $thread->record([new ToolResultMessage([new ToolResult('x', 'echo', ['text' => 'one'], 'r1', 'x')])]));
    $after = $thread->storedMessages()->count();
    G360::text('Done.');
    r18Session()->send('Next?');

    // The second result under the id is refused with nothing stored, and the
    // model never reads it.
    expect($second)->toStartWith(DuplicateToolCallId::class.':')
        ->and($after)->toBe($rows)
        ->and(r18SentOutputs()['x'] ?? [])->not->toContain('r1')
        ->and($this->ran)->toBe([]);
});

it('gives each host call the result computed for its own arguments', function (): void {
    $thread = r18Session()->thread();
    $thread->record([new UserMessage('Echo a.')]);
    $harnessRow = function (string $type, array $payload) use ($thread): void {
        $position = (int) $thread->storedMessages()->max('position') + 1;
        $row = $thread->storedMessages()->make(['position' => $position, 'type' => $type, 'run_id' => 'run_x', 'payload' => $payload]);
        $row->forceFill(['harness_written' => true])->save();
    };
    $harnessRow('assistant', ['content' => '', 'tool_calls' => [
        ['id' => 'h1', 'name' => 'echo', 'arguments' => ['text' => 'a'], 'result_id' => 'h1', 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => [], 'tool_approval_requests' => []]);
    // A host step while the runtime call is still open, with the open call's
    // id: refused whole, its results too.
    expect(RefusedCopy::code($thread, fn () => $thread->record([
        new AssistantMessage('', [new ToolCall('h1', 'echo', ['text' => 'a'], 'h1'), new ToolCall('h1', 'echo', ['text' => 'b'], 'h1')]),
        new ToolResultMessage([
            new ToolResult('h1', 'echo', ['text' => 'a'], 'r1', 'h1'),
            new ToolResult('h1', 'echo', ['text' => 'b'], 'r2', 'h1'),
        ]),
    ])))->toBe('duplicate_tool_call_id');
    // The same step with ids of its own; the results stand in the other order.
    $thread->record([
        new AssistantMessage('', [new ToolCall('h2', 'echo', ['text' => 'a'], 'h2'), new ToolCall('h3', 'echo', ['text' => 'b'], 'h3')]),
        new ToolResultMessage([
            new ToolResult('h3', 'echo', ['text' => 'b'], 'r2', 'h3'),
            new ToolResult('h2', 'echo', ['text' => 'a'], 'r1', 'h2'),
        ]),
    ]);
    G360::text('Done.');
    r18Session()->send('Next?');

    $sent = r18SentOutputs();
    ksort($sent);
    expect($sent)->toBe(['h1' => ['Tool call has no stored result, it may have run'], 'h2' => ['r1'], 'h3' => ['r2']])
        ->and($this->ran)->toBe([]);
});

// ---------------------------------------------------------------------------
// F1 (release blocker): a write-ahead started row from v0.26.10 / v0.26.11
// survives the upgrade, so the call it started never runs again.
// ---------------------------------------------------------------------------

/** A row stored raw, as a released version stored it (no trust column). */
function r18RawRow(string $type, array $payload, ?string $runId): void
{
    $thread = r18Session()->thread();
    $position = (int) DB::table('harness_thread_messages')->where('thread_id', $thread->getKey())->max('position') + 1;
    DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $position, 'type' => $type,
        'run_id' => $runId, 'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
}

function r18Migration(string $file): object
{
    return require dirname(__DIR__).'/database/migrations/'.$file;
}

it('never runs again a call v0.26.11 started before the upgrade (F1)', function (bool $started): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $step = (int) r18Session()->thread()->storedMessages()->where('type', 'assistant')->max('position');
    $run = (string) r18Session()->thread()->storedMessages()->where('type', 'assistant')->value('run_id');

    // The schema as v0.26.11 had it, and what it wrote: the person's
    // approval, then (just before the call ran) its write-ahead started row,
    // byte for byte what v0.26.11's Thread::startedPayload() returns. The
    // worker then died before the result was stored.
    $trust = '0001_01_01_000008_add_harness_written_to_thread_messages.php';
    r18Migration($trust)->down();
    ThreadMessage::forgetSchema();
    try {
        r18RawRow('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $approval, 'approved' => true, 'reason' => null]]], $run);
        if ($started) {
            $fixture = (string) json_encode(json_decode((string) file_get_contents(__DIR__.'/Fixtures/v0.26.11-started-row.json'), true)['payload']);
            r18RawRow('tool_result', json_decode(str_replace(['{{approval_id}}', '999999'], [$approval, (string) $step], $fixture), true), $run);
        }
        // The upgrade.
        r18Migration($trust)->up();
        r18Migration('0001_01_01_000009_rederive_harness_written.php')->up();
    } finally {
        ThreadMessage::forgetSchema();
    }

    G360::text('Done.');
    $resumed = r18Try(fn () => r18Session()->send(''));

    expect($resumed)->toBe('recorded');
    if ($started) {
        // Started and never finished: it may have run, so it never runs again.
        expect($this->ran)->toBe([])
            ->and(r18SentOutputs())->toBe(['call_paris' => ['Tool call has no stored result, it may have run']]);
    } else {
        // Approved and never started: the resume runs it, once.
        expect($this->ran)->toBe(['Paris']);
    }
})->with(['with its started row' => true, 'approved, never started' => false]);

it('untrusts at migration every row only a text match over the payload trusted (A4)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $thread = r18Session()->thread();
    // A released started row always carries its run's id.
    $run = (string) $thread->storedMessages()->where('type', 'assistant')->value('run_id');
    $raw = function (string $type, array $payload, ?string $runId = null) use ($thread): int {
        $position = (int) DB::table('harness_thread_messages')->where('thread_id', $thread->getKey())->max('position') + 1;

        // As the unreleased text-match backfill left it: trusted.
        return (int) DB::table('harness_thread_messages')->insertGetId(['thread_id' => $thread->getKey(), 'position' => $position, 'type' => $type,
            'run_id' => $runId, 'payload' => json_encode($payload), 'harness_written' => true, 'created_at' => now(), 'updated_at' => now()]);
    };
    $ids = [
        'superseded' => $raw('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_superseded' => ['approval_ids' => [$approval]]]),
        'in arguments' => $raw('tool_result', ['tool_results' => [['tool_call_id' => 'x', 'tool_name' => 'echo', 'args' => ['text' => 'x', 'harness_replaced' => 1],
            'result' => 'x', 'tool_call_result_id' => null, 'artifacts' => []]], 'tool_approval_responses' => []]),
        'user row' => $raw('user', ['content' => 'Hi', 'additional_content' => [], 'additional_attributes' => ['harness_replaced' => ['approval_ids' => [$approval]]]]),
        'runtime user row' => $raw('user', ['content' => 'Hello', 'additional_content' => [], 'additional_attributes' => []]),
        'replaced' => $raw('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]]]),
        'started' => $raw('tool_result', ['tool_results' => [], 'tool_approval_responses' => [],
            'harness_started' => ['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'approval_id' => $approval], 'harness_answers_step' => ['position' => 2]], $run),
    ];

    r18Migration('0001_01_01_000009_rederive_harness_written.php')->up();

    $trusted = DB::table('harness_thread_messages')->whereIn('id', array_values($ids))->where('harness_written', true)->pluck('id')->all();
    // A row the text match never matched (the runtime's) is left as it was.
    expect(array_keys(array_intersect($ids, $trusted)))->toBe(['runtime user row', 'replaced', 'started']);
});

it('reads the trust column again until it is there: a missing column is never cached (A5)', function (): void {
    ThreadMessage::forgetSchema();
    Schema::table('harness_thread_messages', fn (Blueprint $table) => $table->dropColumn('harness_written'));
    try {
        expect(ThreadMessage::hasTrustColumn(null))->toBeFalse();
        // Migrated while this process runs: no restart needed to see it.
        Schema::table('harness_thread_messages', fn (Blueprint $table) => $table->boolean('harness_written')->default(false));
        expect(ThreadMessage::hasTrustColumn(null))->toBeTrue();
    } finally {
        ThreadMessage::forgetSchema();
    }
});

// ---------------------------------------------------------------------------
// F2 / A15 (release blocker): a newer step decided while the turn stopped is
// never reported "replaced": a resume still has it to act on.
// ---------------------------------------------------------------------------

it('reports parked elsewhere, never replaced, when a newer step was decided while the turn stopped (F2, A15)', function (bool $approved, bool $byThePerson): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $wrote = false;
    Event::listen(RunFinished::class, function () use (&$wrote, $approved): void {
        if (! $wrote) {
            $wrote = true;
            $thread = r18Session()->thread();
            $thread->record([new AssistantMessage('', [new ToolCall('call_newer', 'weather', ['city' => 'Rome'], 'call_newer')], [],
                [new ToolApprovalRequest('apr_newer', 'call_newer')])]);
            $thread->record([new ToolResultMessage([], [new ToolApprovalResponse('apr_newer', $approved)])]);
        }
    });

    $response = r18Session()->send('Weather in Paris?');
    Event::forget(RunFinished::class);

    expect($response->awaitingApproval())->toBeFalse()
        ->and($response->pendingApprovals())->toBe([])
        ->and($response->stoppedBecause)->toBe('parked_elsewhere')
        ->and($this->ran)->toBe([]);

    // A yes in a row the application wrote starts no call. The person's own
    // yes runs it, once, when it comes before the next turn. That turn closes
    // the call, and the model reads that it may have run.
    if ($byThePerson) {
        G360::text('Ran.');
        r18Session()->approve('apr_newer');
        expect($this->ran)->toBe(['Rome']);
    }
    G360::text('Done.');
    r18Session()->send('');
    expect($this->ran)->toBe($byThePerson ? ['Rome'] : []);
    if ($approved && ! $byThePerson) {
        expect(r18Try(fn () => r18Session()->approve('apr_newer')))->toBe('approval_not_pending')
            ->and($this->ran)->toBe([]);
    }
})->with(['approved' => [true, false], 'approved, and by the person before the next turn' => [true, true], 'denied' => [false, false]]);

it('reads a copy of an in-flight call from a request body alone (invariant 9 oracle)', function (): void {
    $call = fn (string $id, array $args): array => ['type' => 'function_call', 'call_id' => $id, 'name' => 't', 'arguments' => json_encode($args)];
    $output = fn (string $id): array => ['type' => 'function_call_output', 'call_id' => $id, 'output' => 'x'];

    // Asked again after its answer, and two identical calls in one step: calls.
    expect(SentRequests::inFlightRepeats(['input' => [$call('c1', ['a' => 1]), $output('c1'), $call('c1', ['a' => 1]), $output('c1')]]))->toBe([])
        ->and(SentRequests::inFlightRepeats(['input' => [$call('c1', ['a' => 1]), $call('c1', ['a' => 1]), $output('c1'), $output('c1')]]))->toBe([])
        // A copy while the first is still unanswered; a string of the same object is the same call.
        ->and(SentRequests::inFlightRepeats(['input' => [$call('c1', ['a' => 1]), ['role' => 'user', 'content' => 'x'], $call('c1', ['a' => 1])]]))->toHaveCount(1)
        ->and(SentRequests::inFlightRepeats(['input' => [$call('c1', ['a' => 1]), ['role' => 'user', 'content' => 'x'], ['type' => 'function_call', 'call_id' => 'c1', 'name' => 't', 'arguments' => '{"a": 1}']]]))->toHaveCount(1)
        // Another argument value is another call.
        ->and(SentRequests::inFlightRepeats(['input' => [$call('c1', ['a' => 1]), ['role' => 'user', 'content' => 'x'], $call('c1', ['a' => 2])]]))->toBe([]);
});

// ---------------------------------------------------------------------------
// A16 / A18: a newer step a host parked AND decided while the run worked is
// never voided by the run's next model step.
// ---------------------------------------------------------------------------

it('takes no further model step over a newer step whose approval was decided meanwhile (A16, A18)', function (bool $approved, bool $byThePerson): void {
    G360::calls([['echo', ['text' => 'outer'], 'call_outer']]);
    $this->during = function () use ($approved): void {
        $thread = r18Session()->thread();
        $thread->record([new AssistantMessage('', [new ToolCall('call_newer', 'weather', ['city' => 'Rome'], 'call_newer')], [],
            [new ToolApprovalRequest('apr_newer', 'call_newer')])]);
        $thread->record([new ToolResultMessage([], [new ToolApprovalResponse('apr_newer', $approved)])]);
    };
    G360::text('Outer done.');

    $outcome = r18Try(fn () => r18Session()->send('Echo outer.'));

    // The run stopped before its next model step, RAISING parked_elsewhere
    // (found during the run; A7): the newer step stays as it is. A yes in a
    // row the application wrote starts no call; the person's own yes runs it,
    // once, when it comes before the next turn, which closes the call.
    expect($outcome)->toBe('run_not_permitted:parked_elsewhere')
        ->and($this->ran)->toBe(['outer'])
        ->and(r18Session()->thread()->storedMessages()->get()->map(fn (ThreadMessage $row): string => (string) ($row->payload['content'] ?? ''))->all())->not->toContain('Outer done.');
    // The scripted reply left over from the run that stopped comes first.
    if ($byThePerson) {
        G360::text('Ran.');
        r18Session()->approve('apr_newer');
        expect($this->ran)->toBe(['outer', 'Rome']);
    }
    G360::text('Done.');
    r18Session()->send('');
    expect($this->ran)->toBe($byThePerson ? ['outer', 'Rome'] : ['outer']);
    if ($approved && ! $byThePerson) {
        expect(r18Try(fn () => r18Session()->approve('apr_newer')))->toBe('approval_not_pending')
            ->and($this->ran)->toBe(['outer']);
    }
})->with(['approved' => [true, false], 'approved, and by the person before the next turn' => [true, true], 'denied' => [false, false]]);

it('runs its own next step whole when a host step with an ungated call was written while a tool ran (A16)', function (bool $gatedToo): void {
    G360::calls([['echo', ['text' => 'one'], 'u1']]);
    $this->during = function (): void {
        r18Session()->thread()->record([new AssistantMessage('', [new ToolCall('h1', 'echo', ['text' => 'host'], 'h1')])]);
    };
    G360::calls($gatedToo ? [['echo', ['text' => 'two'], 'u2'], ['weather', ['city' => 'Paris'], 'c3']] : [['echo', ['text' => 'two'], 'u2']]);
    G360::text('Outer done.');

    $response = r18Session()->send('Go.');

    // The run's own step is its own: its ungated call runs, and every request
    // sent answers every call (the host's open call is replaced).
    expect($this->ran)->toBe(['one', 'two'])
        ->and(SentRequests::since())->toBe([]);
    if ($gatedToo) {
        expect($response->pendingApprovals())->toHaveCount(1)
            ->and($response->stoppedBecause)->toBeNull();
    }
})->with(['ungated only' => false, 'with a gated call' => true]);

it('never hides an ungated call that ran behind a result a host wrote while the step ran (A19, proof of absence)', function (string $path): void {
    G360::calls([['echo', ['text' => 'one'], 'u1'], ['echo', ['text' => 'two'], 'u2']]);
    $host = null;
    $this->during = function () use (&$host): void {
        // While u1 runs, a host records u2's result.
        $host = r18Try(fn () => r18Session()->thread()->record([new ToolResultMessage([
            new ToolResult('u2', 'echo', ['text' => 'two'], 'host says two', 'u2'),
        ])]));
    };
    G360::text('Done.');

    $path === 'send' ? r18Session()->send('Go.') : iterator_to_array(r18Session()->stream('Go.'), false);

    // PHP stores a step after its ungated calls ran, so the host's result
    // answers no stored call and is refused: u2 runs, once, and the model is
    // sent its real result; never a result for a call that ran hidden behind
    // another.
    expect($host)->toStartWith(UnresolvedToolResult::class.':')
        ->and($this->ran)->toBe(['one', 'two'])
        ->and(r18SentOutputs())->toBe(['u1' => ['echo:one'], 'u2' => ['echo:two']])
        ->and(SentRequests::since())->toBe([]);
})->with(['send', 'stream']);

it('reads an ungated call of a released step with no started row as interrupted, never as not run (A21)', function (): void {
    // As v0.26.9 / v0.26.10 stored a step: no write-ahead row for an
    // ungated call; the worker died after the step was stored.
    r18RawRow('user', ['content' => 'Echo and weather.', 'additional_content' => [], 'additional_attributes' => []], 'run_old');
    r18RawRow('assistant', ['content' => '', 'tool_calls' => [
        ['id' => 'u1', 'name' => 'echo', 'arguments' => ['text' => 'one'], 'result_id' => 'u1', 'reasoning_id' => null, 'reasoning_summary' => null],
        ['id' => 'c2', 'name' => 'weather', 'arguments' => ['city' => 'Paris'], 'result_id' => 'c2', 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => 'apr_old', 'tool_call_id' => 'c2']]], 'run_old');
    G360::text('Done.');

    r18Session()->decide([new ToolApprovalResponse('apr_old', true)]);

    expect($this->ran)->toBe(['Paris'])
        ->and(r18SentOutputs()['u1'] ?? null)->toBe(['Tool call has no stored result, it may have run'])
        ->and(SentRequests::since())->toBe([]);

    // That answer is no outcome and none is stored: every later turn reads the
    // same, until the host records the call's real result.
    foreach (['Later.', 'Later again.'] as $reply) {
        expect(r18Outcomes()['u1'] ?? [])->toBe([]);
        G360::text($reply);
        r18Session()->send('And?');
        expect(r18SentOutputs()['u1'] ?? null)->toBe(['Tool call has no stored result, it may have run'])
            ->and($this->ran)->toBe(['Paris']);
    }
    r18Session()->thread()->record([new ToolResultMessage([
        new ToolResult('u1', 'echo', ['text' => 'one'], 'echo:one (host)', 'u1'),
    ])]);
    G360::text('Again.');
    r18Session()->send('And now?');
    expect(r18SentOutputs()['u1'] ?? null)->toBe(['echo:one (host)'])
        ->and($this->ran)->toBe(['Paris'])
        ->and(SentRequests::since())->toBe([]);
});

it('sends the result a host recorded for an ungated call of its step before the resume (A9)', function (): void {
    r18Session()->thread()->record([
        new UserMessage('Echo and weather.'),
        new AssistantMessage('', [new ToolCall('u1', 'echo', ['text' => 'one'], 'u1'), new ToolCall('c2', 'weather', ['city' => 'Paris'], 'c2')],
            toolApprovalRequests: [new ToolApprovalRequest('apr_h', 'c2')]),
        new ToolResultMessage([new ToolResult('u1', 'echo', ['text' => 'one'], 'echo:one (host)', 'u1')]),
    ]);
    G360::text('Done.');

    r18Session()->decide([new ToolApprovalResponse('apr_h', true)]);

    expect($this->ran)->toBe(['Paris'])
        ->and(r18SentOutputs())->toBe(['u1' => ['echo:one (host)'], 'c2' => ['Sunny in Paris']])
        ->and(SentRequests::since())->toBe([]);
});

it('writes nothing when a resume arrives while a live turn runs its calls: the session lock is held for the whole turn (A10)', function (string $path): void {
    G360::calls([['echo', ['text' => 'one'], 'u1'], ['weather', ['city' => 'Paris'], 'c2']]);
    $concurrent = null;
    $rows = null;
    $this->during = function () use (&$concurrent, &$rows, $path): void {
        $rows = r18Session()->thread()->storedMessages()->count();
        $concurrent = r18Try(fn () => $path === 'send' ? r18Session()->send('') : r18Session()->decide([new ToolApprovalResponse('apr_x', true)]));
        $rows = [$rows, r18Session()->thread()->storedMessages()->count()];
    };

    $parked = r18Session()->send('Echo and weather.');

    // The live turn holds the session's lock from its start to its end, so
    // a concurrent resume is refused with SessionLocked and writes no row;
    // a lock that LAPSES mid-turn is fenced. A decision on
    // an approval nobody waits for is judged before the lock is asked for.
    expect($concurrent)->toBe($path === 'send' ? 'locked' : 'approval_not_pending')
        ->and($rows[1])->toBe($rows[0])
        ->and($parked->pendingApprovals())->toHaveCount(1)
        ->and($this->ran)->toBe(['one']);
})->with(['send', 'decide']);

it('lists a request as still pending only while its own step is the paused one, never by approval id alone (A6)', function (bool $decided): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $wrote = false;
    Event::listen(RunFinished::class, function () use (&$wrote, $decided): void {
        if (! $wrote) {
            $wrote = true;
            $thread = r18Session()->thread();
            $reused = $thread->pendingApprovalIds()[0];
            if ($decided) {
                $thread->record([new ToolResultMessage([], [new ToolApprovalResponse($reused, false)])]);
            }
            // A host step (not a copy: another call) that reuses the approval
            // id the turn's own step asked under.
            $thread->record([new AssistantMessage('', [new ToolCall('call_other', 'weather', ['city' => 'Rome'], 'call_other')], [],
                [new ToolApprovalRequest($reused, 'call_other')])]);
        }
    });

    $response = r18Session()->send('Weather in Paris?');
    Event::forget(RunFinished::class);

    // Its own step is no longer the paused one: nothing it asked for is
    // listed as waiting, and it is never reported as still awaiting.
    expect($wrote)->toBeTrue()
        ->and($response->pendingApprovals())->toBe([])
        ->and($response->awaitingApproval())->toBeFalse()
        ->and($response->decidedAwaitingResume)->toBeFalse()
        ->and($response->stoppedBecause)->not->toBeNull()
        ->and($this->ran)->toBe([]);
})->with(['undecided' => false, 'decided meanwhile' => true]);

it('keeps the answer that arrives while a parking turn stops, and acts on it in the next turn', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $concurrent = null;
    Event::listen(RunFinished::class, function () use (&$concurrent): void {
        if ($concurrent === null) {
            $id = r18Session()->thread()->pendingApprovalIds()[0];
            $concurrent = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($id, true)]));
        }
    });

    $response = r18Session()->send('Weather in Paris?');
    Event::forget(RunFinished::class);

    // The parking turn still holds the session's lock in its end events: the
    // concurrent resume is refused, but the person's answer is kept, and the
    // next turn acts on it, once. The turn waits for that resume, with
    // nothing left to decide.
    expect($concurrent)->toBe('locked')
        ->and($response->awaitingApproval())->toBeTrue()
        ->and($response->pendingApprovals())->toBe([])
        ->and($response->decidedAwaitingResume)->toBeTrue()
        ->and($this->ran)->toBe([]);
    G360::text('Done.');
    r18Session()->send('');
    expect($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes()['call_paris'])->toHaveCount(1);
});

it('never lets the continuation of a step with no trusted offer run a denied or unanswered tool without a person (F3, PHP shape)', function (string $echo, string $path): void {
    r18Session()->thread()->record([
        new UserMessage('Say x, and the weather.'),
        new AssistantMessage('', [new ToolCall('call_e', 'echo', ['text' => 'x'], 'call_e'), new ToolCall('call_w', 'weather', ['city' => 'Paris'], 'call_w')],
            toolApprovalRequests: [new ToolApprovalRequest('apr_e', 'call_e'), new ToolApprovalRequest('apr_w', 'call_w')]),
    ]);
    // The model, resumed, calls the denied (or unanswered) tool again.
    G360::calls([['echo', ['text' => 'again'], 'call_again']]);
    G360::text('Done.');
    $decisions = [new ToolApprovalResponse('apr_w', true), ...($echo === 'denied' ? [new ToolApprovalResponse('apr_e', false)] : [])];

    $path === 'decide' ? r18Session()->decide($decisions) : iterator_to_array(r18Session()->streamDecision($decisions), false);

    // The resolution answers each request as decided. The unanswered call may
    // have run where the step was made, and the model reads that. Every
    // tool the step asked about needs a person for the whole resumed run, so
    // the continuation's call parks and does not run.
    expect($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes())->toBe(['call_e' => [$echo === 'denied' ? 'User denied tool execution' : 'Tool call has no stored result, it may have run'], 'call_w' => ['Sunny in Paris']])
        ->and(G360::offered(0))->toEqualCanonicalizing(['echo', 'weather'])
        ->and(r18Session()->thread()->pendingApprovalCalls())->toHaveCount(1)
        ->and(SentRequests::since())->toBe([]);
    G360::text('Finished.');
    r18Session()->decide([new ToolApprovalResponse(r18Session()->thread()->pendingApprovalIds()[0], false)]);
    expect($this->ran)->toBe(['Paris']);
})->with(['denied', 'unanswered'])->with(['decide', 'streamDecision']);

it('answers the open call of a host step at the tail in every request it sends, never running it (thr-0055 tail)', function (string $prompt): void {
    r18Session()->thread()->record([
        new UserMessage('Say x.'),
        new AssistantMessage('', [new ToolCall('call_h', 'echo', ['text' => 'x'], 'call_h')]),
    ]);
    G360::text('Done.');

    r18Session()->send($prompt);

    // The tail call has no request and no result, and the harness never ran
    // it: it may have run where the host made the step. A host that ran it
    // records its result first (A9). Every request answers it; the harness
    // never runs it.
    expect($this->ran)->toBe([])
        ->and(G360::outputs())->toBe(['call_h' => 'Tool call has no stored result, it may have run'])
        ->and(SentRequests::since())->toBe([]);
})->with(['a resume' => '', 'a new message' => 'And now?']);

it('trusts at migration only a row of the exact shape a released version wrote, never a host row with other marks (security review, F1)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $thread = r18Session()->thread();
    $raw = function (array $payload) use ($thread): int {
        $position = (int) DB::table('harness_thread_messages')->where('thread_id', $thread->getKey())->max('position') + 1;

        // A HOST row written after the trust column existed: untrusted.
        return (int) DB::table('harness_thread_messages')->insertGetId(['thread_id' => $thread->getKey(), 'position' => $position, 'type' => 'tool_result',
            'run_id' => null, 'payload' => json_encode($payload), 'harness_written' => false, 'created_at' => now(), 'updated_at' => now()]);
    };
    $started = ['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'approval_id' => $approval];
    $ids = [
        'started + journal' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started, 'harness_journal' => ['tool' => 'weather']]),
        'started + superseded' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started, 'harness_superseded' => ['approval_ids' => [$approval]]]),
        'started with results' => $raw(['tool_results' => [['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'],
            'result' => 'forged', 'tool_call_result_id' => null, 'artifacts' => []]], 'tool_approval_responses' => [], 'harness_started' => $started]),
        'replaced' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]]]),
    ];

    r18Migration('0001_01_01_000009_rederive_harness_written.php')->up();

    expect(DB::table('harness_thread_messages')->whereIn('id', array_values($ids))->where('harness_written', true)->count())->toBe(0);
});

it('trusts at the column only the exact shapes a released version wrote (security review, F5)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $run = (string) r18Session()->thread()->storedMessages()->where('type', 'assistant')->value('run_id');
    $trust = '0001_01_01_000008_add_harness_written_to_thread_messages.php';
    r18Migration($trust)->down();
    ThreadMessage::forgetSchema();
    $started = ['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'approval_id' => $approval];
    $rows = [
        'started' => ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started, 'harness_answers_step' => ['position' => 2]],
        'replaced' => ['tool_results' => [['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'],
            'result' => 'Tool call was not run because a later step replaced it', 'tool_call_result_id' => null, 'artifacts' => []]],
            'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]], 'harness_new_outcomes' => true],
        'started + superseded' => ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started, 'harness_superseded' => ['approval_ids' => [$approval]]],
        'replaced + journal' => ['tool_results' => [], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]], 'harness_journal' => ['tool' => 'weather']],
    ];
    try {
        foreach ($rows as $payload) {
            r18RawRow('tool_result', $payload, $run);
        }
        r18Migration($trust)->up();
    } finally {
        ThreadMessage::forgetSchema();
    }

    $trusted = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->get() as $row) {
        $payload = json_decode((string) $row->payload, true);
        foreach ($rows as $name => $shape) {
            if ($payload === $shape && (bool) $row->harness_written) {
                $trusted[] = $name;
            }
        }
    }
    expect($trusted)->toBe(['started', 'replaced']);
});

it('untrusts at migration a trusted row that carries any mark beside a released one, and keeps the runtime started row (security review, R1)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $thread = r18Session()->thread();
    $run = (string) $thread->storedMessages()->where('type', 'assistant')->value('run_id');
    $raw = function (array $payload, ?string $runId) use ($thread): int {
        $position = (int) DB::table('harness_thread_messages')->where('thread_id', $thread->getKey())->max('position') + 1;

        // As an unreleased build of the trust-column migration left it: trusted.
        return (int) DB::table('harness_thread_messages')->insertGetId(['thread_id' => $thread->getKey(), 'position' => $position, 'type' => 'tool_result',
            'run_id' => $runId, 'payload' => json_encode($payload), 'harness_written' => true, 'created_at' => now(), 'updated_at' => now()]);
    };
    $started = ['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'approval_id' => $approval];
    $ids = [
        'runtime started' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started, 'harness_answers_step' => ['position' => 2]], $run),
        'started + journal' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => $started,
            'harness_answers_step' => ['position' => 2], 'harness_journal' => ['tool' => 'weather']], $run),
        'replaced + ended' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]],
            'harness_ended_by_start' => ['approval_ids' => [$approval]]], null),
        'replaced' => $raw(['tool_results' => [], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => [$approval]]], null),
    ];

    r18Migration('0001_01_01_000009_rederive_harness_written.php')->up();

    $trusted = DB::table('harness_thread_messages')->whereIn('id', array_values($ids))->where('harness_written', true)->pluck('id')->all();
    expect(array_keys(array_intersect($ids, $trusted)))->toBe(['runtime started', 'replaced']);
});

// ---------------------------------------------------------------------------
// G-472 (coordinator, before merge): W2b, W2a, F2, E2.
// ---------------------------------------------------------------------------

it('refuses the turn\'s write when the lease lapses and another worker takes the session between the lease check and the write (G-472, W2b)', function (string $path): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $armed = false;
    $taken = null;
    $this->during = function () use (&$armed): void {
        $armed = true;
    };
    // The first row the run writes after its call ran: past the lease check,
    // before the write. The lease lapses and another worker takes the session.
    ThreadMessage::creating(function () use (&$armed, &$taken): void {
        if (! $armed || $taken !== null) {
            return;
        }
        $armed = false;
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        $taken = r18Try(fn () => r18Session()->fencedLock(fn (): bool => true));
    });
    G360::text('Done.');
    $rows = r18Session()->thread()->storedMessages()->count();
    $started = r18Session()->thread()->storedMessages()->where('type', 'tool_result')->count();

    $decided = r18Try(fn () => $path === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));

    expect($taken)->toBe('recorded')
        ->and($decided)->toBe('lock_lost')
        ->and($this->ran)->toBe(['Paris'])
        // Only what the run wrote BEFORE its call ran (the approval and its
        // started row): no result, no "Done.".
        ->and(r18Outcomes())->toBe([])
        ->and(r18Session()->thread()->storedMessages()->where('type', 'assistant')->where('payload', 'like', '%Done.%')->count())->toBe(0);

    G360::text('Later.');
    r18Session()->send('Later?');
    expect(r18SentOutputs())->toBe(['call_paris' => ['Tool call has no stored result, it may have run']])
        ->and($this->ran)->toBe(['Paris'])
        ->and(SentRequests::since())->toBe([]);
})->with(['decide', 'streamDecision']);

it('keeps a model, mode and capability another worker wrote while the run checked its lease (G-472, W2a)', function (string $path): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $armed = false;
    $fired = false;
    $concurrent = function () use (&$armed, &$fired): void {
        if (! $armed || $fired) {
            return;
        }
        $fired = true;
        $other = r18Session();
        $other->usingModel('gpt-other');
        $other->usingMode('plan');
        $other->usingCapability('notes', ['kept' => true]);
    };
    $this->during = function () use (&$armed): void {
        $armed = true;
    };
    // Another worker writes the session's settings at the first read of its
    // state after the call ran (where a lease check that writes the state
    // back reads it), or else as the run writes its result.
    DB::listen(function ($query) use ($concurrent): void {
        if (str_contains($query->sql, 'harness_session_state') && str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && in_array(r18Session()->key().':ephemeral', $query->bindings, true)) {
            $concurrent();
        }
    });
    ThreadMessage::creating(fn () => $concurrent());
    G360::text('Done.');

    $decided = r18Try(fn () => $path === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));

    $session = r18Session();
    expect($decided)->toBe('recorded')
        ->and($fired)->toBeTrue()
        ->and($session->model())->toBe('gpt-other')
        ->and($session->mode())->toBe('plan')
        ->and($session->capability('notes'))->toBe(['kept' => true]);
})->with(['decide', 'streamDecision']);

it('never sends again a call a host step re-asks under its id after its answer, and the session keeps working (G-472, F2)', function (): void {
    $thread = r18Session()->thread();
    $ask = fn (string $approval): AssistantMessage => new AssistantMessage('', [new ToolCall('weather', 'weather', ['city' => 'Paris'], 'weather')],
        toolApprovalRequests: [new ToolApprovalRequest($approval, 'weather')]);
    $thread->record([new UserMessage('Weather in Paris?'), $ask('apr_g1')]);
    G360::text('Sunny.');
    r18Session()->decide([new ToolApprovalResponse('apr_g1', true)]);
    expect($this->ran)->toBe(['Paris']);

    // The host re-asks the answered call under its id: refused, with the message beside it.
    expect(RefusedCopy::code($thread, fn () => $thread->record([new UserMessage('And now?'), $ask('apr_g2')])))->toBe('duplicate_tool_call_id');
    expect(r18Session()->thread()->pendingApprovalIds())->toBe([])
        ->and(r18Try(fn () => r18Session()->decide([new ToolApprovalResponse('apr_g2', true)])))->not->toBe('recorded');

    G360::text('Still sunny.');
    G360::text('Fine.');
    r18Session()->send('Next?');
    r18Session()->send('And after?');
    expect($this->ran)->toBe(['Paris'])
        // The call id is sent once in every request, and every request is valid.
        ->and(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([]);
});

it('refuses a fenced run while the run-lease table is missing, writing nothing (G-472, W2b)', function (): void {
    $leases = r18Migration('0001_01_01_000010_create_harness_run_leases_table.php');
    $leases->down();
    RunLeases::forgetSchema();
    try {
        $before = r18Session()->thread()->storedMessages()->count();
        $sent = r18Try(fn () => r18Session()->send('Hi?'));
        expect($sent)->toBe('run_not_permitted:schema_not_migrated')
            ->and(r18Session()->thread()->storedMessages()->count())->toBe($before)
            ->and(SentRequests::since())->toBe([]);
    } finally {
        $leases->up();
        RunLeases::forgetSchema();
    }
    G360::text('Hello.');
    expect(r18Try(fn () => r18Session()->send('Hi?')))->toBe('recorded');
});

it('answers not offered a host request for a listed factory tool the authorizer refuses, and sends no orphan (G-472, E2)', function (): void {
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo', 'phantom']);
    app(ToolRegistry::class)->registerFactory('phantom', fn (Session $session): Tool => (new Tool)->as('phantom')->for('Phantom.')
        ->withStringParameter('city', 'City')->using(function (string $city): string {
            $this->ran[] = 'phantom:'.$city;

            return 'boo';
        }));
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn ($user, $session, Tool $tool): bool => $tool->name() !== 'phantom');
    foreach ([AgentRuntime::class, PrismHarness::class, ToolAuthorizer::class, ModeRegistry::class] as $class) {
        app()->forgetInstance($class);
    }
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather?')->pendingApprovals()[0]->approvalId;
    G360::text('Sunny.');
    r18Session()->decide([new ToolApprovalResponse($approval, true)]);
    r18Session()->thread()->record([new AssistantMessage('', [new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_h', 'h1')])]);
    G360::text('Noted.');
    $decided = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse('apr_h', true)]));

    expect($decided)->toBe('recorded')
        ->and(r18Outcomes()['h1'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(SentRequests::since())->toBe([])
        ->and($this->ran)->toBe(['Paris']);
});

it('keys a run lease by a fixed-width hash of the session key, so any key length and byte case is its own lease (G-472, W2b)', function (): void {
    G360::text('Hello.');
    $session = r18Session();
    $holder = null;
    $session->fencedLock(function () use (&$holder): void {
        $holder = (array) DB::table('harness_run_leases')->first();
    });
    expect(array_keys($holder))->toContain('session_hash')
        ->and($holder['session_hash'])->toBe(hash('sha256', $session->key()))
        ->and(DB::table('harness_run_leases')->count())->toBe(0);
});

it('refuses the turn\'s write when its lease lapsed or was released while the call ran (G-472, W2b)', function (string $how): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $this->during = function () use ($how): void {
        $how === 'lapsed'
            ? DB::table('harness_run_leases')->update(['lease_until' => 1])
            : DB::table('harness_run_leases')->delete();
    };
    G360::text('Done.');

    expect(r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, true)])))->toBe('lock_lost')
        ->and($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes())->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['lapsed', 'released']);

it('refuses a started row and a journal row whose lease lapsed as they were written, and runs nothing (G-472, W2b)', function (string $row): void {
    $mark = $row === 'started' ? 'harness_started' : 'harness_journal';
    ThreadMessage::creating(function (ThreadMessage $message) use ($mark): void {
        if (array_key_exists($mark, (array) $message->payload)) {
            DB::table('harness_run_leases')->update(['lease_until' => 1]);
        }
    });
    if ($row === 'started') {
        G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
        $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
        G360::text('Done.');
        $decided = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, true)]));
    } else {
        G360::calls([['echo', ['text' => 'hi'], 'call_echo']]);
        G360::text('Done.');
        $decided = r18Try(fn () => r18Session()->send('Echo hi.'));
    }

    expect($decided)->toBe('lock_lost')
        ->and($this->ran)->toBe([])
        ->and(r18Session()->thread()->storedMessages()->where('payload', 'like', '%"'.$mark.'"%')->count())->toBe(0);
})->with(['started', 'journal']);

it('never reverts a mode another worker set when a failed child start puts the mode slot back (G-472, W2a, review R1)', function (bool $concurrent): void {
    $run = r18Session();
    $run->usingMode('chat');
    $release = $run->holdFencedLock(30, 0);
    try {
        $prior = $run->modeSlot();
        $run->usingProvisionalMode('wide', 'run_1');
        if ($concurrent) {
            // Another worker: the host's own choice, which drops the run's mark.
            G360::session('Ada')->usingMode('safe');
        }
        // The undo checks the slot is still the start's against the state as stored.
        $run->restoreModeSlot($prior, 'wide', 'run_1');
    } finally {
        $release();
    }

    expect(r18Session()->modeSlot()[1])->toBe($concurrent ? 'safe' : 'chat')
        ->and(r18Session()->modeSlot()[2])->toBeFalse();
})->with(['another worker set a mode' => true, 'the slot is still the start\'s' => false]);

it('keeps as a provisional mode\'s prior the mode another worker set before the write (G-472, W2a, review R1)', function (): void {
    $run = r18Session();
    $run->usingMode('chat');
    $fired = false;
    $release = $run->holdFencedLock(30, 0);
    // Another worker's mode lands just before the start's write takes the
    // lock every change of a mode is made under: after anything the start
    // read before writing.
    DB::beforeExecuting(function (string $query, array $bindings) use (&$fired): void {
        if ($fired || ! str_starts_with(strtolower($query), 'insert') || array_filter($bindings, static fn (mixed $bound): bool => is_string($bound) && str_starts_with($bound, 'lock:') && str_ends_with($bound, ':mode')) === []) {
            return;
        }
        $fired = true;
        G360::session('Ada')->usingMode('safe');
    });
    try {
        $run->usingProvisionalMode('wide', 'run_1');
    } finally {
        $release();
    }
    $slot = r18Session()->modeSlot();

    expect($fired)->toBeTrue()
        ->and($slot[1])->toBe('wide')
        ->and($slot[3]['prior'] ?? null)->toBe('safe');
});

// ---------------------------------------------------------------------------
// G-472 cross-port shapes (the TypeScript review's five, probed here).
// ---------------------------------------------------------------------------

it('refuses a second resume of the same run while the first still holds its lease, by either path (G-472, cross-port F1)', function (string $first, string $second): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $concurrent = null;
    $this->during = function () use (&$concurrent, $second, $approval): void {
        $concurrent = r18Try(fn () => $second === 'decide'
            ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
            : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));
    };
    G360::text('Done.');

    $decided = r18Try(fn () => $first === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));

    expect($concurrent)->toBe('locked')
        ->and($decided)->toBe('recorded')
        ->and($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes())->toBe(['call_paris' => ['Sunny in Paris']]);
    // The same yes again is taken as a resume, and runs nothing.
    G360::text('Again.');
    expect(r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, true)])))->toBe('recorded')
        ->and($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes())->toBe(['call_paris' => ['Sunny in Paris']]);
})->with(['decide', 'streamDecision'])->with(['decide', 'streamDecision']);

it('never lets a second resumer of the same run ride the first one\'s lease once it lapsed: the first writes nothing more, the call runs once, its run state is not the stale run\'s (G-472, cross-port F1/F2)', function (string $first, string $second): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $concurrent = null;
    $runBefore = $runOfSecond = null;
    $this->during = function () use (&$concurrent, &$runBefore, &$runOfSecond, $second, $approval): void {
        $runBefore = r18Session()->run();
        // The first resumer's lock and lease lapse while its call runs.
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        DB::table('harness_run_leases')->update(['lease_until' => 1]);
        $concurrent = r18Try(fn () => $second === 'decide'
            ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
            : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));
        $runOfSecond = r18Session()->run()['id'] ?? null;
    };
    G360::text('Second.');
    G360::text('First.');

    $decided = r18Try(fn () => $first === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, true)]), false));
    $outcomes = r18Outcomes();
    $run = r18Session()->run();

    // The second resumer finds the call started, starts nothing, and goes on;
    // the first, past its lease, writes neither its result nor its end: the
    // session holds the run of the second, which ended by itself.
    expect($concurrent)->toBe('recorded')
        ->and($decided)->toBe('lock_lost')
        ->and($this->ran)->toBe(['Paris'])
        ->and($outcomes)->toBe([])
        ->and(r18Session()->thread()->storedMessages()->where('type', 'assistant')->where('payload', 'like', '%First.%')->count())->toBe(0)
        ->and($runBefore['status'] ?? null)->toBe('running')
        ->and($runOfSecond)->toBeString()->not->toBe($runBefore['id'] ?? null)
        ->and([$run['id'] ?? null, $run['status'] ?? null])->toBe([$runOfSecond, 'completed']);

    // The next turn answers the call once, as interrupted; it never runs again.
    G360::text('Later.');
    r18Session()->send('Later?');
    expect(r18SentOutputs())->toBe(['call_paris' => ['Tool call has no stored result, it may have run']])
        ->and($this->ran)->toBe(['Paris']);
})->with(['decide', 'streamDecision'])->with(['decide', 'streamDecision']);

it('refuses a host copy of the parked or answered step, whatever form its arguments take, and runs the call once', function (string $state, mixed $arguments): void {
    r18ReasoningStep();
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    if ($state === 'answered') {
        G360::text('Sunny.');
        r18Session()->decide([new ToolApprovalResponse($approval, true)]);
    }
    // The host re-records the step as stored (its provider items included),
    // the call's arguments in another form, under an approval of its own.
    $thread = r18Session()->thread();
    $payload = $thread->storedMessages()->where('type', 'assistant')->orderBy('position')->get()
        ->first(fn (ThreadMessage $row): bool => ($row->payload['tool_calls'] ?? []) !== [])->payload;
    unset($payload['harness_tool_names'], $payload['harness_steps_used'], $payload['harness_steps_left']);
    $payload['tool_calls'][0]['arguments'] = $arguments;
    $payload['tool_approval_requests'] = [['approval_id' => 'apr_copy', 'tool_call_id' => $payload['tool_calls'][0]['id']]];
    expect(RefusedCopy::code($thread, fn () => $thread->record([MessageMapper::fromArray('assistant', $payload)])))->toBe('duplicate_tool_call_id');
    if ($state === 'open') {
        expect(r18Session()->approvalStatus($approval))->toBe('pending');
    }

    $copy = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse('apr_copy', true)]));
    G360::text('Sunny.');
    $original = $state === 'open' ? r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, true)])) : 'answered';
    G360::text('Fine.');
    r18Session()->send('Next?');

    expect($copy)->toBe('approval_not_pending')
        ->and($original)->toBe($state === 'open' ? 'recorded' : 'answered')
        ->and($this->ran)->toBe(['Paris'])
        ->and(r18Outcomes())->toBe(['fc_p' => ['Sunny in Paris']])
        ->and(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['open', 'answered'])->with([
    'as stored' => [['city' => 'Paris']],
    'string with whitespace' => ["{ \"city\" :\n \"Paris\" }"],
    'string with an escaped key' => ['{"\u0063ity":"Paris"}'],
]);

it('never spreads a host call\'s string arguments into its result\'s arguments, whichever way the call ends (G-472, cross-port F4)', function (string $arguments, string $end): void {
    r18Session()->thread()->record([new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('h1', 'weather', $arguments, 'h1')], toolApprovalRequests: [new ToolApprovalRequest('apr_h', 'h1')])]);
    G360::text('Done.');
    G360::text('Later.');
    $ended = r18Try(fn () => $end === 'approved' ? r18Session()->decide([new ToolApprovalResponse('apr_h', true)])
        : ($end === 'denied' ? r18Session()->decide([new ToolApprovalResponse('apr_h', false)]) : r18Session()->send('Something else.')));
    r18Try(fn () => r18Session()->send('Next?'));

    $args = [];
    foreach (r18Session()->thread()->storedMessages()->where('type', 'tool_result')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            if ($entry['tool_call_id'] === 'h1') {
                $args[] = $entry['args'];
            }
        }
    }
    $sent = [];
    foreach (Http::recorded() as [$request]) {
        $body = (array) json_decode((string) $request->body(), true);
        foreach ($body['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call' && ($item['call_id'] ?? $item['id'] ?? null) === 'h1') {
                $sent[] = $item['arguments'];
            }
        }
    }
    foreach ($args as $stored) {
        // The result's arguments are an object, here always the empty one:
        // never the string's characters, never the string itself.
        expect($stored)->toBe([]);
    }
    expect($ended)->toBe('recorded')
        ->and($args)->not->toBe([])
        ->and($sent)->each->toBe('{}')
        ->and($this->ran)->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['"Paris"', 'Paris', '[1,2]', '{"city":', '7'])->with(['approved', 'denied', 'superseded']);

// ---------------------------------------------------------------------------
// G-472 independent review (BLOCK-1, WARNING-1), each red first.
// ---------------------------------------------------------------------------

/** @return list<array{approved: bool}> every decision row a host-side write stored for `$approval` (the runtime's own rows excluded) */
function r18DecisionRows(string $approval): array
{
    $out = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        if ((bool) $row->harness_written) {
            continue;
        }
        foreach ((json_decode((string) $row->payload, true)['tool_approval_responses'] ?? []) as $decision) {
            if (($decision['approval_id'] ?? null) === $approval) {
                $out[] = ['approved' => (bool) ($decision['approved'] ?? false)];
            }
        }
    }

    return $out;
}

/**
 * Run `$hook` once a resumer has checked its decisions are pending and before
 * it writes them: where it resolves the decided tool for the decision's audit
 * event (a tool provider is asked then, outside any write's transaction).
 */
function r18BetweenCheckAndDecision(Closure $hook): void
{
    app(ToolRegistry::class)->registerProvider(function () use ($hook): array {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['function'] ?? null) === 'recordToolDecisions') {
                $hook();

                break;
            }
        }

        return [];
    }, name: 'between-check-and-decision');
}

it('writes no decision for a resumer whose lease lapsed after its pending check, while another worker decided and ran (G-472, review WARNING-1)', function (bool $firstApproves, bool $secondApproves, string $path): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = r18Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $second = null;
    $fired = false;
    // Between the first resumer's pending check and its decision row (where
    // it resolves the decided tool for its audit event): its lock and lease
    // lapse, and another worker takes the session and decides the same
    // approval to the end.
    r18BetweenCheckAndDecision(function () use (&$fired, &$second, $approval, $secondApproves): void {
        if ($fired) {
            return;
        }
        $fired = true;
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        DB::table('harness_run_leases')->update(['lease_until' => 1]);
        $second = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse($approval, $secondApproves)]));
    });
    $events = [];
    $listener = function ($event) use (&$events): void {
        if ($event->decidedBy === 'person') {
            $events[] = $event::class;
        }
    };
    Event::listen(ToolApproved::class, $listener);
    Event::listen(ToolDenied::class, $listener);
    G360::text('Second worker done.');
    G360::text('First worker done.');

    $first = r18Try(fn () => $path === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse($approval, $firstApproves)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse($approval, $firstApproves)]), false));
    Event::forget(ToolApproved::class);
    Event::forget(ToolDenied::class);

    expect($fired)->toBeTrue()
        ->and($second)->toBe('recorded')
        // decide() judges and writes in one go, before the session's lock: it
        // finds the other worker's decision. An approval that decision already
        // settled adds nothing, a denial of a call that ran is refused. The
        // stream, whose lock lapsed, finds its lock lost.
        ->and($first)->toBe(match (true) {
            ! $firstApproves => 'approval_not_pending',
            $path === 'decide' => 'recorded',
            default => 'lock_lost',
        })
        // ONE decision for the approval: the lapsed resumer wrote none.
        ->and(r18DecisionRows($approval))->toBe([['approved' => $secondApproves]])
        // ONE audit event, the second's: a refused decision is never announced.
        ->and($events)->toBe([$secondApproves ? ToolApproved::class : ToolDenied::class])
        ->and($this->ran)->toBe($secondApproves ? ['Paris'] : []);
})->with(['approve, then approve' => [true, true], 'approve, then deny' => [true, false], 'deny, then approve' => [false, true]])->with(['decide', 'streamDecision']);

/**
 * Every stored payload as raw text, and every call the rows hold.
 *
 * @return array{0: string, 1: list<array<string, mixed>>}
 */
function r18StoredCalls(): array
{
    $raw = DB::table('harness_thread_messages')->pluck('payload')->implode("\n");
    $calls = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        foreach ((json_decode((string) $row->payload, true)['tool_calls'] ?? []) as $call) {
            $calls[] = $call;
        }
    }

    return [$raw, $calls];
}

it('stores a model call\'s unusable arguments as "]" with arguments_malformed, and its raw text nowhere, not in its provider items (G-472, review BLOCK-1)', function (string $arguments, string $path): void {
    G360::raw([['id' => 'fc_m', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_m', 'name' => 'echo']]);
    G360::text('Done.');
    $sent = r18Try(fn () => $path === 'send' ? r18Session()->send('Go.') : iterator_to_array(r18Session()->streamSteps('Go.'), false));
    [$raw, $calls] = r18StoredCalls();

    expect($sent)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and($raw)->not->toContain('SECRETRAW')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue();
    foreach (DB::table('harness_thread_messages')->get() as $row) {
        foreach ((json_decode((string) $row->payload, true)['tool_results'] ?? []) as $result) {
            expect($result['args'])->toBe([]);
        }
    }
    // Nothing of the raw text is sent back either, and every request is valid.
    foreach (Http::recorded() as [$request]) {
        expect((string) $request->body())->not->toContain('SECRETRAW');
    }
    expect(SentRequests::since())->toBe([]);
})->with([
    'not json' => ['SECRETRAW not json {'],
    'json string' => ['"SECRETRAW"'],
    'json list' => ['["SECRETRAW"]'],
    'truncated' => ['{"text":"SECRETRAW'],
])->with(['send', 'streamSteps']);

it('stores a host call\'s unusable arguments as "]" with arguments_malformed, and its raw text nowhere, not in its provider items (G-472, review BLOCK-1)', function (string $arguments): void {
    r18Session()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [new ToolCall('fc_h', 'echo', $arguments, 'call_h')],
        ['output_items' => [['id' => 'fc_h', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_h', 'name' => 'echo']]])]);
    [$raw, $calls] = r18StoredCalls();

    expect($raw)->not->toContain('SECRETRAW')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue();
})->with([
    'not json' => ['SECRETRAW not json {'],
    'json string' => ['"SECRETRAW"'],
    'json list' => ['["SECRETRAW"]'],
    'truncated' => ['{"text":"SECRETRAW'],
]);

it('stores an empty arguments string as no arguments, and runs the call (G-472, review BLOCK-1)', function (): void {
    G360::raw([['id' => 'fc_e', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '', 'call_id' => 'call_e', 'name' => 'echo']]);
    G360::text('Done.');
    $sent = r18Try(fn () => r18Session()->send('Echo?'));
    [$raw, $calls] = r18StoredCalls();

    // The call is usable (no arguments), so it is never stored as malformed;
    // echo then refuses its missing parameter as a tool error, not a malformed call.
    expect($sent)->toBe('recorded')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeNull()
        ->and($calls[0]['arguments'])->not->toBe(']');
});

// ---------------------------------------------------------------------------
// G-472 coordinator ruling: a call core accepts is stored as WHAT RAN (its
// decoded object); a refused call as "]" with arguments_malformed. No raw
// model argument text is stored for any call. Each red first.
// ---------------------------------------------------------------------------

/** A tool with no parameters, ungated: the handler records that it ran. */
function r18Clock(array &$ran): void
{
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo', 'clock']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class] as $class) {
        app()->forgetInstance($class);
    }
    app(ToolRegistry::class)->register((new Tool)->as('clock')->for('Clock.')->using(function (...$args) use (&$ran): string {
        $ran[] = 'clock:'.json_encode($args === [] ? new stdClass : $args);

        return 'noon';
    }));
}

it('stores a model call core accepts as the object it ran with, and none of the raw text (G-472, stored form is what ran)', function (string $raw, string $stored, string $path): void {
    $ran = [];
    r18Clock($ran);
    G360::raw([['id' => 'fc_c', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $raw, 'call_id' => 'call_c', 'name' => 'clock']]);
    G360::text('Done.');
    $sent = r18Try(fn () => $path === 'send' ? r18Session()->send('Time?') : iterator_to_array(r18Session()->streamSteps('Time?'), false));
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->first();
    $payload = json_decode((string) $row->payload);

    expect($sent)->toBe('recorded')
        ->and($ran)->toBe(['clock:'.$stored])
        ->and(json_encode($payload->tool_calls[0]->arguments))->toBe($stored)
        ->and(property_exists($payload->tool_calls[0], 'arguments_malformed'))->toBeFalse()
        // The provider's own item carries what ran too, never the model's text.
        ->and($payload->additional_content->output_items[0]->arguments)->toBe($stored)
        ->and(SentRequests::since())->toBe([]);
    if (! in_array($raw, ['', '{}'], true) && $raw !== $stored) {
        expect(DB::table('harness_thread_messages')->pluck('payload')->implode("\n"))->not->toContain(json_encode($raw));
    }
})->with([
    'empty' => ['', '{}'],
    'null' => ['null', '{}'],
    'empty list' => ['[]', '{}'],
    'empty object' => ['{}', '{}'],
    'zero' => ['0', '{}'],
    'spaced object' => ['{ "zone" :  "UTC" }', '{"zone":"UTC"}'],
])->with(['send', 'streamSteps']);

it('refuses a host copy stored as {} of a model call that arrived as "0" or "null", and sends the id once', function (string $raw): void {
    $ran = [];
    r18Clock($ran);
    G360::raw([['id' => 'fc_c', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $raw, 'call_id' => 'call_c', 'name' => 'clock']]);
    G360::text('Noon.');
    r18Session()->send('Time?');
    $thread = r18Session()->thread();
    expect(RefusedCopy::code($thread, fn () => $thread->record([new AssistantMessage('', [new ToolCall('fc_c', 'clock', [], 'call_c')])])))->toBe('duplicate_tool_call_id');
    G360::text('Still noon.');
    r18Session()->send('And now?');

    expect($ran)->toBe(['clock:{}'])
        ->and(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['zero' => ['0'], 'null' => ['null']]);

/** Queue an Anthropic reply whose one tool_use block carries `$input`, then a text reply. */
function r18AnthropicToolUse(mixed $input): void
{
    $usage = ['input_tokens' => 1, 'output_tokens' => 1];
    G360::$queue[] = (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'echo', 'input' => $input]], 'usage' => $usage]);
    G360::$queue[] = (string) json_encode(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => 'Done.']], 'usage' => $usage]);
}

it('stores an Anthropic tool_use input core refuses, of any shape, as the marker and none of its values (G-472, review Q1)', function (mixed $input): void {
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    r18AnthropicToolUse($input);
    $sent = r18Try(fn () => r18Session()->send('Go.'));
    [$raw, $calls] = r18StoredCalls();

    expect($sent)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and($raw)->not->toContain('SECRETRAW')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue();
})->with([
    'list' => [['SECRETRAW']],
    'integer keys' => [['0' => 'SECRETRAW', '1' => 'x']],
    'string' => ['SECRETRAW not json'],
]);

it('stores OpenAI arguments core refuses that arrive as a non-string as the marker and none of their values (G-472, review Q2)', function (mixed $arguments): void {
    G360::raw([['id' => 'fc_m', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_m', 'name' => 'echo']]);
    G360::text('Done.');
    $sent = r18Try(fn () => r18Session()->send('Go.'));
    [$raw, $calls] = r18StoredCalls();

    expect($sent)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and($raw)->not->toContain('SECRETRAW')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue();
})->with([
    'list' => [['SECRETRAW']],
    'map with integer keys' => [['0' => 'SECRETRAW']],
]);

it('carries no unusable argument text in any event or stream step (G-472, review Q3)', function (string $arguments): void {
    $events = [];
    Event::listen('*', function (string $name, array $payload) use (&$events): void {
        if (str_starts_with($name, 'Prism\\')) {
            $events[] = $name.' '.json_encode(array_map(fn ($p) => is_object($p) ? get_object_vars($p) : $p, $payload), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    });
    G360::raw([['id' => 'fc_m', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_m', 'name' => 'echo']]);
    G360::text('Done.');
    $steps = [];
    foreach (r18Session()->streamSteps('Go.') as $step) {
        $steps[] = (string) json_encode($step, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    expect($events)->not->toBe([])
        ->and($steps)->not->toBe([])
        ->and(array_values(array_filter($events, fn (string $e): bool => str_contains($e, 'SECRETRAW'))))->toBe([])
        ->and(array_values(array_filter($steps, fn (string $s): bool => str_contains($s, 'SECRETRAW'))))->toBe([]);
})->with(['SECRETRAW not json {', '"SECRETRAW"', '["SECRETRAW"]', '{"text":"SECRETRAW']);

it('sends a call an earlier build stored with its raw "0", "null" or "[]" text once, when a {} copy of it is stored behind it', function (string $raw): void {
    $ran = [];
    r18Clock($ran);
    $rows = [
        ['position' => 1, 'type' => 'user', 'run_id' => null, 'harness' => true, 'payload' => ['content' => 'Time?', 'additional_content' => [], 'additional_attributes' => []]],
        ['position' => 2, 'type' => 'assistant', 'run_id' => null, 'harness' => true, 'payload' => ['content' => '',
            'tool_calls' => [['id' => 'fc_c', 'name' => 'clock', 'arguments' => $raw, 'result_id' => 'call_c', 'reasoning_id' => null, 'reasoning_summary' => null]],
            'additional_content' => [], 'tool_approval_requests' => []]],
        ['position' => 3, 'type' => 'tool_result', 'run_id' => null, 'harness' => true, 'payload' => ['tool_results' => [
            ['tool_call_id' => 'fc_c', 'tool_name' => 'clock', 'args' => [], 'result' => 'noon', 'tool_call_result_id' => 'call_c', 'artifacts' => []]],
            'tool_approval_responses' => []]],
        ['position' => 4, 'type' => 'assistant', 'run_id' => null, 'harness' => false, 'payload' => ['content' => '',
            'tool_calls' => [['id' => 'fc_c', 'name' => 'clock', 'arguments' => new stdClass, 'result_id' => 'call_c', 'reasoning_id' => null, 'reasoning_summary' => null]],
            'additional_content' => [], 'tool_approval_requests' => []]],
    ];

    $thread = r18Session()->thread();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $row['position'], 'type' => $row['type'],
            'run_id' => $row['run_id'], 'harness_written' => $row['harness'], 'payload' => json_encode($row['payload']), 'created_at' => now(), 'updated_at' => now()]);
    }
    G360::text('Still noon.');
    r18Session()->send('And now?');

    // Core runs "0" and "null" with no arguments: the host's {} is the same call.
    $calls = array_values(array_filter(G360::lastRequest()['input'] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
    expect(array_column($calls, 'call_id'))->toBe(['call_c'])
        ->and(r18SentOutputs())->toBe(['call_c' => ['noon']])
        ->and($ran)->toBe([])
        ->and(SentRequests::duplicatesSince())->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['zero' => ['0'], 'null' => ['null'], 'empty list' => ['[]']]);

// ---------------------------------------------------------------------------
// G-494: the seal reads arguments only on the items that carry a call the
// harness runs (OpenAI `function_call`, Anthropic `tool_use`). Any other item
// with an `input` or `arguments` field (a free-text custom tool input, a
// server-run tool's input) is the provider's own record and round-trips
// unchanged, beside a malformed call that is still sealed. Red first.
// ---------------------------------------------------------------------------

/** @return array<string, mixed> the stored additional content of the first assistant row with calls */
function r18StoredContent(): array
{
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        $payload = json_decode((string) $row->payload, true);
        if (($payload['tool_calls'] ?? []) !== []) {
            return $payload['additional_content'];
        }
    }

    return [];
}

it('keeps a non-call item\'s input as written, and still seals a malformed call beside it (G-494)', function (string $provider): void {
    $free = 'free text: not json { [ at all';
    if ($provider === 'openai') {
        $content = ['output_items' => [
            ['id' => 'ctc_1', 'type' => 'custom_tool_call', 'status' => 'completed', 'call_id' => 'call_ctc', 'name' => 'grammar', 'input' => $free],
            ['id' => 'mcp_1', 'type' => 'mcp_call', 'server_label' => 'docs', 'name' => 'lookup', 'arguments' => $free],
            ['id' => 'fc_h', 'type' => 'function_call', 'status' => 'completed', 'arguments' => 'SECRETRAW not json {', 'call_id' => 'call_h', 'name' => 'echo'],
        ]];
    } else {
        $content = ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => $free],
            ['type' => 'mcp_tool_use', 'id' => 'mcptoolu_1', 'name' => 'lookup', 'server_name' => 'docs', 'input' => ['query' => $free]],
            ['type' => 'tool_use', 'id' => 'fc_h', 'name' => 'echo', 'input' => 'SECRETRAW not json {'],
        ]];
    }
    r18Session()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [new ToolCall('fc_h', 'echo', 'SECRETRAW not json {', 'call_h')], $content)]);
    [$raw, $calls] = r18StoredCalls();
    $stored = r18StoredContent();
    $items = $stored['output_items'] ?? $stored['content_blocks'];
    $expected = $content['output_items'] ?? $content['content_blocks'];

    // The two non-call items round-trip exactly; the call and its item carry the marker.
    expect($items[0])->toBe($expected[0])
        ->and($items[1])->toBe($expected[1])
        ->and($items[2][$provider === 'openai' ? 'arguments' : 'input'])->toBe(']')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue()
        ->and($raw)->not->toContain('SECRETRAW');
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic']);

// Scrub ruling (2a): a tool-call item's nested `function.arguments` (a
// Responses item that carries one, or a Chat Completions `tool_calls` entry)
// is the call's arguments too: stored as the call's form, the canonical
// object's text or "]", never the raw text. Red first.
it('stores a function_call item\'s nested function.arguments as its call\'s stored form, never the raw text (G-472, scrub 2a)', function (string $topLevel, array $ran, string $form): void {
    G360::raw([
        ['id' => 'fc_n', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $topLevel, 'call_id' => 'call_n', 'name' => 'echo',
            'function' => ['name' => 'echo', 'arguments' => 'SECRETRAW nested {']],
    ]);
    G360::text('Done.');
    $sent = r18Try(fn () => r18Session()->send('Go.'));
    [$raw, $calls] = r18StoredCalls();
    $item = r18StoredContent()['output_items'][0];

    // Core decides the call from the top-level arguments: that is what ran,
    // and both of the item's fields carry its stored form.
    expect($sent)->toBe('recorded')
        ->and($raw)->not->toContain('SECRETRAW')
        ->and($this->ran)->toBe($ran)
        ->and($calls[0]['arguments_malformed'] ?? null)->toBe($form === ']' ? true : null)
        ->and($item['arguments'])->toBe($form)
        ->and($item['function']['arguments'])->toBe($form);
})->with([
    'malformed top level' => ['SECRETRAW top', [], ']'],
    'valid top level' => ['{"text":"x"}', ['x'], '{"text":"x"}'],
]);

it('stores a usable nested function.arguments as the canonical text of what ran (G-472, scrub 2a)', function (): void {
    G360::raw([
        ['id' => 'fc_n', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{ "text" :  "x" }', 'call_id' => 'call_n', 'name' => 'echo',
            'function' => ['name' => 'echo', 'arguments' => '{ "text" :  "x" }']],
    ]);
    G360::text('Done.');
    r18Try(fn () => r18Session()->send('Go.'));
    $item = r18StoredContent()['output_items'][0];

    expect($this->ran)->toBe(['x'])
        ->and($item['arguments'])->toBe('{"text":"x"}')
        ->and($item['function']['arguments'])->toBe('{"text":"x"}');
});

it('stores a host row\'s Chat Completions tool_calls function.arguments as its call\'s stored form (G-472, scrub 2a)', function (string $arguments, string $stored): void {
    r18Session()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [new ToolCall('call_c', 'echo', $arguments)],
        ['tool_calls' => [['id' => 'call_c', 'type' => 'function', 'function' => ['name' => 'echo', 'arguments' => $arguments]]]])]);
    [$raw, $calls] = r18StoredCalls();
    $entry = r18StoredContent()['tool_calls'][0];

    expect($raw)->not->toContain('SECRETRAW')
        ->and($entry['function']['arguments'])->toBe($stored)
        ->and($entry['function']['name'])->toBe('echo')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBe($stored === ']' ? true : null);
})->with([
    'malformed' => ['SECRETRAW chat {', ']'],
    'usable, spaced' => ['{ "text" : "SECRET" }', '{"text":"SECRET"}'],
]);

// G-493 (b): whether each parked call's tool was supplied is written on the
// park row itself, inside the leased park write: a parker whose lease lapsed
// as it wrote stores no row, so no flag and no pending approval.
it('writes the supplied-at-park flag only with the leased park write (G-493, b)', function (bool $lapses): void {
    if ($lapses) {
        ThreadMessage::creating(function (ThreadMessage $message): void {
            if ((((array) $message->payload)['tool_approval_requests'] ?? []) !== []) {
                DB::table('harness_run_leases')->update(['lease_until' => 1]);
            }
        });
    }
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $parked = r18Try(fn () => r18Session()->send('Weather in Paris?'));
    $rows = DB::table('harness_thread_messages')->where('payload', 'like', '%"'.Thread::UNSUPPLIED_AT_PARK.'"%')->pluck('payload')->all();

    expect($parked)->toBe($lapses ? 'lock_lost' : 'recorded')
        ->and($rows)->toHaveCount($lapses ? 0 : 1)
        ->and(r18Session()->thread()->pendingApprovalIds())->toHaveCount($lapses ? 0 : 1)
        ->and($this->ran)->toBe([]);
    if (! $lapses) {
        // The parked call's tool was supplied: no position is listed.
        expect(json_decode((string) $rows[0], true)[Thread::UNSUPPLIED_AT_PARK])->toBe([]);
    }
})->with(['a held lease' => false, 'a lease that lapses as the park is written' => true]);

// The supplied-at-park record names each call by its identity, never by its
// position in the row: another call in front of it must not move the record
// onto a call it is not about.

/** `later`: listed and gated, registered by no source until `r18RegisterLater()`. */
function r18LaterListed(): void
{
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo', 'later']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'later']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class] as $class) {
        app()->forgetInstance($class);
    }
}

function r18RegisterLater(array &$ran): void
{
    app(ToolRegistry::class)->register((new Tool)->as('later')->for('Later.')->withStringParameter('x', 'X')
        ->using(function (string $x) use (&$ran): string {
            $ran[] = 'later:'.$x;

            return 'later-ran';
        }));
}

/** @return list<string> every output the model was sent for `$callId` */
function r18OutputsFor(string $callId): array
{
    $outputs = [];
    foreach (Http::recorded() as [$request]) {
        foreach (json_decode((string) $request->body(), true)['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call_output' && ($item['call_id'] ?? null) === $callId) {
                $outputs[] = $item['output'];
            }
        }
    }

    return array_values(array_unique($outputs));
}

it('never runs an unsupplied-at-park call behind another call of its step', function (string $resume): void {
    r18LaterListed();
    r18Session()->thread()->record([
        new UserMessage('Echo first.'),
        new AssistantMessage('', [new ToolCall('call_e', 'echo', ['text' => 'a'], 'call_e')]),
        new ToolResultMessage([new ToolResult('call_e', 'echo', ['text' => 'a'], 'echo:a', 'call_e')]),
        new UserMessage('Now later.'),
    ]);
    $step = fn (string $first): AssistantMessage => new AssistantMessage('', [
        new ToolCall($first, 'echo', ['text' => 'a'], $first),
        new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l'),
    ], toolApprovalRequests: [new ToolApprovalRequest('apr_l', 'call_l')]);
    $thread = r18Session()->thread();
    expect(RefusedCopy::code($thread, fn () => $thread->record([$step('call_e')])))->toBe('duplicate_tool_call_id')
        ->and(r18Session()->thread()->pendingApprovalIds())->toBe([]);
    $thread->record([$step('call_e2')]);
    r18RegisterLater($this->ran);
    G360::text('Resolved.');
    G360::text('Again.');
    $decide = fn () => $resume === 'decide'
        ? r18Session()->decide([new ToolApprovalResponse('apr_l', true)])
        : iterator_to_array(r18Session()->streamDecision([new ToolApprovalResponse('apr_l', true)]), false);
    $first = r18Try($decide);
    $next = r18Try(fn () => r18Session()->send('Next?'));

    expect($first)->toBe('recorded')
        ->and($next)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and(r18OutputsFor('call_l'))->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(SentRequests::since())->toBe([]);
})->with(['decide', 'streamDecision']);

it('fails closed on a supplied-at-park record it cannot resolve to a call of the step: nothing of the step runs (G-493, review G1)', function (mixed $record): void {
    r18Session()->thread()->record([new UserMessage('Weather?'), new AssistantMessage('', [new ToolCall('call_w', 'weather', ['city' => 'Rome'], 'call_w')],
        toolApprovalRequests: [new ToolApprovalRequest('apr_w', 'call_w')])]);
    $row = ThreadMessage::query()->where('type', 'assistant')->latest('position')->first();
    // `weather` is supplied: the harness's own record names no call.
    expect($row->payload[Thread::UNSUPPLIED_AT_PARK])->toBe([]);
    $row->forceFill(['payload' => [...$row->payload, Thread::UNSUPPLIED_AT_PARK => $record]])->save();
    G360::text('Resolved.');
    $decided = r18Try(fn () => r18Session()->decide([new ToolApprovalResponse('apr_w', true)]));

    expect($decided)->toBe('recorded')
        ->and($this->ran)->toBe([])
        ->and(r18OutputsFor('call_w'))->toBe([Thread::NOT_OFFERED_RESULT]);
})->with([
    'the positional form' => [[0]],
    'an id no call of the step has' => [[['tool_call_id' => 'call_gone', 'approval_id' => null]]],
    'an approval that is not the call\'s' => [[['tool_call_id' => 'call_w', 'approval_id' => 'apr_other']]],
    'not a list' => [['tool_call_id' => 'call_w']],
]);

// G-503: for a MALFORMED call, identity beats the type label. Any provider
// item whose id or call_id names a call core refuses is sealed, whatever its
// type says (case-varied, unknown, a custom tool's, not a string, absent),
// in every field that can carry arguments. A call item carries its call's
// stored form in EVERY such field, not only the one its type implies. An item
// that names no call is the provider's own record and is kept as written.
// Red first.

/** @param array<string, mixed> $content */
function r18HostStep(ToolCall $call, array $content): array
{
    r18Session()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [$call], $content)]);
    [$raw, $calls] = r18StoredCalls();

    return [$raw, $calls, r18StoredContent()];
}

it('seals every argument field of an item that names a malformed call, whatever its type label (G-503, 1 and 3)', function (string $list, array $item): void {
    $call = $list === 'output_items' ? new ToolCall('fc_m', 'echo', 'SECRETRAW not json {', 'call_m') : new ToolCall('toolu_m', 'echo', 'SECRETRAW not json {');
    $control = ['id' => 'other_1', 'type' => 'custom_tool_call', 'call_id' => 'call_other', 'input' => 'free text kept {'];
    [$raw, $calls, $content] = r18HostStep($call, [$list => [$item, $control]]);
    $stored = $content[$list][0];

    expect($raw)->not->toContain('SECRETRAW')
        ->and($calls[0]['arguments'])->toBe(']')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue()
        ->and(array_intersect_key($stored, array_flip(['arguments', 'input', 'partial_json'])))->each->toBe(']')
        ->and($content[$list][1])->toBe($control);
    if (isset($item['function'])) {
        expect($stored['function']['arguments'])->toBe(']');
    }
})->with([
    'OpenAI Function_Call' => ['output_items', ['id' => 'fc_m', 'type' => 'Function_Call', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => 'SECRETRAW not json {']],
    'OpenAI unknown type' => ['output_items', ['id' => 'fc_m', 'type' => 'tool_invocation', 'call_id' => 'call_m', 'arguments' => 'SECRETRAW not json {', 'input' => 'SECRETRAW x']],
    'OpenAI non-string type' => ['output_items', ['id' => 'fc_m', 'type' => 7, 'call_id' => 'call_m', 'arguments' => 'SECRETRAW not json {']],
    'OpenAI no type' => ['output_items', ['id' => 'fc_m', 'call_id' => 'call_m', 'function' => ['name' => 'echo', 'arguments' => 'SECRETRAW nested {']]],
    'OpenAI custom_tool_call reusing the call id' => ['output_items', ['id' => 'ctc_1', 'type' => 'custom_tool_call', 'call_id' => 'call_m', 'name' => 'echo', 'input' => 'SECRETRAW free text']],
    'Anthropic TOOL_USE' => ['content_blocks', ['type' => 'TOOL_USE', 'id' => 'toolu_m', 'name' => 'echo', 'input' => 'SECRETRAW not json']],
    'Anthropic custom_tool_use' => ['content_blocks', ['type' => 'custom_tool_use', 'id' => 'toolu_m', 'name' => 'echo', 'input' => ['SECRETRAW']]],
    'Chat entry, unknown type' => ['tool_calls', ['id' => 'toolu_m', 'type' => 'FUNCTION', 'function' => ['name' => 'echo', 'arguments' => 'SECRETRAW chat {']]],
]);

it('carries its call\'s stored form in every argument field of a call item, not only the one its type implies (G-503, 2)', function (mixed $arguments, string $form): void {
    [$raw, $calls, $content] = r18HostStep(new ToolCall('toolu_c', 'echo', $arguments),
        ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_c', 'name' => 'echo', 'input' => $arguments, 'arguments' => 'SECRETRAW stray {', 'function' => ['name' => 'echo', 'arguments' => 'SECRETRAW nested {']]]]);
    $block = $content['content_blocks'][0];

    expect($raw)->not->toContain('SECRETRAW')
        ->and($block['arguments'])->toBe($form)
        ->and($block['function']['arguments'])->toBe($form);
})->with([
    'a usable call' => [['text' => 'x'], '{"text":"x"}'],
    'a malformed call' => ['SECRETRAW not json {', ']'],
]);

// The documented boundary (README, "What an assistant row's additional
// content stores"): the three provider lists are sealed, and any other key a
// host passes in additional_content is persisted exactly as supplied.
it('seals the three provider lists and stores any other additional content byte for byte', function (): void {
    $raw = 'RAWRESPONSE not json { "arguments": "SECRETRAW" ';
    $extra = ['raw_response' => $raw, 'note' => ['nested' => [$raw, 1, true, null]]];
    r18Session()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [new ToolCall('fc_m', 'echo', 'SECRETRAW not json {', 'call_m')], [
        'output_items' => [['id' => 'fc_m', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => 'SECRETRAW not json {']],
        'content_blocks' => [['type' => 'tool_use', 'id' => 'fc_m', 'name' => 'echo', 'input' => 'SECRETRAW not json']],
        'tool_calls' => [['id' => 'fc_m', 'type' => 'function', 'function' => ['name' => 'echo', 'arguments' => 'SECRETRAW chat {']]],
        ...$extra,
    ])]);
    $stored = DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload');
    $content = json_decode((string) $stored, true)['additional_content'];

    expect($content['output_items'][0]['arguments'])->toBe(']')
        ->and($content['content_blocks'][0]['input'])->toBe(']')
        ->and($content['tool_calls'][0]['function']['arguments'])->toBe(']')
        ->and(array_diff_key($content, array_flip(['output_items', 'content_blocks', 'tool_calls'])))->toBe([...$extra, 'harness_host_row' => true])
        ->and((string) $stored)->toContain((string) json_encode($extra['raw_response']));
});

// G-503 (crossed identity): ANY item whose id or call_id equals a malformed
// call's id OR result id is sealed, whatever its type, a call type included:
// a tool_use block or a Chat entry whose id is the call's result id, or a
// function_call whose call_id is the call's id. Ownership for a usable call
// is not crossed. Red first.
it('seals a call-typed item that names a malformed call only through the crossed identity (G-503, crossed)', function (string $list, array $item): void {
    [$raw, $calls, $content] = r18HostStep(new ToolCall('c1', 'echo', 'SECRETRAW not json {', 'r1'), [$list => [$item]]);
    $stored = $content[$list][0];

    expect($raw)->not->toContain('ZQXBAD')
        ->and($raw)->not->toContain('SECRETRAW')
        ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue()
        ->and(array_intersect_key($stored, array_flip(['arguments', 'input', 'partial_json'])))->each->toBe(']');
    if (isset($item['function'])) {
        expect($stored['function']['arguments'])->toBe(']');
    }
})->with([
    'a tool_use block whose id is the result id' => ['content_blocks', ['type' => 'tool_use', 'id' => 'r1', 'name' => 'echo', 'input' => ['q' => 'ZQXBAD-1']]],
    'a Chat entry whose id is the result id' => ['tool_calls', ['id' => 'r1', 'type' => 'function', 'function' => ['name' => 'echo', 'arguments' => '{"q":"ZQXBAD-2"}']]],
    'a function_call whose call_id is the call id' => ['output_items', ['id' => 'fc_other', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'c1', 'name' => 'echo', 'arguments' => '{"q":"ZQXBAD-3"}']],
]);

it('does not cross ownership for a usable call: an item naming its result id as its own id keeps its own value (G-503, crossed)', function (): void {
    [$raw, $calls, $content] = r18HostStep(new ToolCall('c1', 'echo', ['text' => 'ok'], 'r1'),
        ['content_blocks' => [['type' => 'tool_use', 'id' => 'r1', 'name' => 'echo', 'input' => ['q' => 'kept']]]]);

    expect($calls[0]['arguments'])->toBe(['text' => 'ok'])
        ->and($content['content_blocks'][0]['input'])->toBe(['q' => 'kept']);
});
