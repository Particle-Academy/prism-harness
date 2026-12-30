<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\AgentTask;
use Prism\Harness\Contracts\AgentTaskSource;
use Prism\Harness\Enums\TaskOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Exceptions\InvalidTaskIdentifier;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\TaskNotReleasable;
use Prism\Harness\Exceptions\UnmappableTask;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentOutcome;
use Prism\Harness\Subagents\SubagentResult;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\TaskCompletionTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRefusals;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolError;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';

// The model reads the harness's own words about an error, a cancelled run and
// a held session. The words of an exception and of the application stay with
// the application.

const TOLD_PRIVATE = 'host-db.internal said no';
const TOLD_FAILED = 'The [worker] subagent failed. Calls it made may have run.';
const TOLD_BEFORE = 'The [worker] subagent failed before it made a call.';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agent.modes.child', ['system_prompt' => 'A child.', 'tools' => ['tick'], 'skills' => [], 'max_steps' => 5]);
    config()->set('prism-harness.agent.modes.careful', ['system_prompt' => 'Asks first.', 'tools' => ['tick'], 'skills' => [], 'max_steps' => 5, 'requires_approval' => ['tick']]);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'worker' => ['description' => 'Works.', 'mode' => 'child', 'max_steps' => 5],
        'careful' => ['description' => 'Asks first.', 'mode' => 'careful', 'max_steps' => 5],
    ]);
    $this->session = callBudgetSession('told');
    $this->ran = 0;
    // What the tool of the child does after it ran.
    $this->then = fn () => null;
    $test = $this;
    replaceCallBudgetTool((new Tool)->as('tick')->for('Counts')->using(function () use ($test): string {
        $test->ran++;
        ($test->then)();

        return 'ran';
    }));
});

// Some tests call a subagent's tool under this run id, and no run ends that would forget what was refused.
afterEach(function (): void {
    ToolRefusals::forget('parent-run');
});

/** @param  list<mixed>  $replies  each a body, [body, status] or a Throwable, in order */
function toldReplies(array $replies): void
{
    Http::fake(function () use (&$replies) {
        $reply = array_shift($replies);
        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return is_array($reply) && array_key_exists(1, $reply) ? Http::response($reply[0], $reply[1]) : Http::response($reply);
    });
}

/** @return array{array<string, mixed>, int} */
function toldFailure(int $status = 529, string $type = 'overloaded_error'): array
{
    return [['error' => ['type' => $type, 'message' => TOLD_PRIVATE]], $status];
}

/** The parent calls its subagent. @return array<string, mixed> */
function toldDelegates(string $id = 'parent-1', string $to = 'worker'): array
{
    return [...budgetHttpReply(1), 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => $to, 'input' => ['task' => 'look']]]];
}

/** What the model read as the result of one call, in the last request. */
function toldInRequest(string $callId): string
{
    [$request] = Http::recorded()->last();
    foreach ($request->data()['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result' && $block['tool_use_id'] === $callId) {
                return is_string($block['content']) ? $block['content'] : implode('', array_column($block['content'], 'text'));
            }
        }
    }

    return 'no result was sent';
}

/** The one error given to the application: of this class, or of one that extends it. */
function toldReported(string $class): Throwable
{
    $reported = Exceptions::reported();
    expect($reported)->toHaveCount(1)->and($reported[0])->toBeInstanceOf($class);

    return $reported[0];
}

function toldStored(): string
{
    return ThreadMessage::query()->get()->map(fn ($row): string => json_encode($row->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->implode("\n");
}

/** What a tool gives the model when it is called as core calls it. */
function toldByTool(Tool $tool, mixed ...$arguments): string
{
    $result = $tool->handle(...$arguments);

    return $result instanceof ToolError ? $result->message : (string) $result;
}

function toldByChild(Session $parent, RunContext $run): string
{
    return toldByTool(app(SubagentRunner::class)->tool(new Subagent('worker', 'Works.', 'child', new RunBudget(5)), $parent, $run, 'parent-run'), task: 'look');
}

/** @return array{mixed, mixed, mixed} outcome, reason and retryable of a subagent's result */
function toldEnding(string $result): array
{
    $told = json_decode($result, true);

    return [$told['outcome'] ?? null, $told['reason'] ?? $result, $told['retryable'] ?? null];
}

/*
|--------------------------------------------------------------------------
| A subagent that failed
|--------------------------------------------------------------------------
*/

it('says that a subagent failed before it made a call', function (string $how, bool $capped): void {
    Exceptions::fake();
    toldReplies([toldDelegates(), match ($how) {
        'refused' => toldFailure(401, 'authentication_error'),
        'overloaded' => toldFailure(),
        default => new ConnectionException(TOLD_PRIVATE),
    }, budgetHttpReply(3, true)]);
    callBudgetRun('send', $this->session, $capped ? callBudgetContext(10.0) : null);

    expect(toldEnding(toldInRequest('parent-1')))->toBe(['failed', TOLD_BEFORE, true])
        ->and(json_encode(Http::recorded()->last()[0]->data(), JSON_UNESCAPED_SLASHES))->not->toContain(TOLD_PRIVATE)
        ->and(toldStored())->not->toContain(TOLD_PRIVATE)->and(toldStored())->not->toContain('Exception')
        ->and($this->ran)->toBe(0);
    // The application is given the error itself.
    toldReported($how === 'no answer' ? ConnectionException::class : PrismException::class);
})->with([
    'the provider refused it' => ['refused', false],
    'the provider was overloaded' => ['overloaded', false],
    'no answer came' => ['no answer', false],
    'the provider was overloaded, capped' => ['overloaded', true],
]);

it('says that calls of a failed subagent may have run once it made one', function (bool $capped): void {
    toldReplies([toldDelegates(), budgetHttpReply(2), toldFailure(), budgetHttpReply(4, true)]);
    callBudgetRun('send', $this->session, $capped ? callBudgetContext(10.0) : null);

    expect($this->ran)->toBe(1)
        ->and(toldEnding(toldInRequest('parent-1')))->toBe(['failed', TOLD_FAILED, false])
        ->and(toldStored())->not->toContain(TOLD_PRIVATE);
})->with(['uncapped' => [false], 'capped' => [true]]);

it('says so too when the call was one a person had approved', function (): void {
    $thread = app(PrismHarness::class)->for($this->session->participant())->session('told::sub::careful')->thread();
    $thread->record([new AssistantMessage('', [new ToolCall('call_1', 'tick', [])], toolApprovalRequests: [new ToolApprovalRequest('apr_1', 'call_1')])]);
    $answer = new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_1', true)]);
    method_exists($thread, 'recordDecisions') ? $thread->recordDecisions($answer) : $thread->record([$answer]);
    toldReplies([toldDelegates(to: 'careful'), toldFailure(), budgetHttpReply(3, true)]);
    $this->session->send('go');

    // The call began, by its stored row, and its result is stored.
    $rows = $thread->storedMessages()->orderBy('position')->get()->map(fn ($row): array => $row->payload);

    expect($this->ran)->toBe(1)
        ->and($rows->pluck('harness_started.tool_call_id')->filter()->values()->all())->toBe(['call_1'])
        ->and($rows->pluck('tool_results')->filter()->flatten(1)->pluck('result', 'tool_call_id')->all())->toBe(['call_1' => 'ran'])
        ->and(toldEnding(toldInRequest('parent-1')))->toBe(['failed', 'The [careful] subagent failed. Calls it made may have run.', false]);
});

it('asks for each subagent whether it made a call, not for the run tree', function (): void {
    toldReplies([toldDelegates(), budgetHttpReply(2), budgetHttpReply(3, true), toldDelegates('parent-2'), toldFailure(), budgetHttpReply(6, true)]);
    $this->session->send('go');

    expect($this->ran)->toBe(1)
        ->and(toldEnding(toldInRequest('parent-1')))->toBe(['completed', toldInRequest('parent-1'), false])
        ->and(toldEnding(toldInRequest('parent-2')))->toBe(['failed', TOLD_BEFORE, true]);
});

it('gives the parent the answer of a subagent that did not fail', function (): void {
    toldReplies([toldDelegates(), budgetHttpReply(2, true), budgetHttpReply(3, true)]);
    $this->session->send('go');

    expect(json_decode(toldInRequest('parent-1'), true))->toMatchArray(['outcome' => 'completed', 'succeeded' => true, 'reason' => null, 'content' => '{"ok":true}']);
});

it('says the same when the conversation of the parent could not be read', function (): void {
    Exceptions::fake();
    $parent = app(PrismHarness::class)->for($this->session->participant())->session('unread');
    Thread::creating(fn () => throw new RuntimeException(TOLD_PRIVATE));

    expect(toldEnding(toldByChild($parent, RunContext::root('root', new RunBudget(8)))))->toBe(['failed', TOLD_BEFORE, true]);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => $failure->getMessage() === TOLD_PRIVATE);
});

it('does not call a failed subagent retryable when nothing says that it made no call', function (): void {
    expect(SubagentResult::failed('worker', 'run', 'parent-run', 'why')->toArray()['retryable'])->toBeFalse()
        ->and((new SubagentResult('worker', 'run', 'parent-run', SubagentOutcome::Failed))->toArray()['retryable'])->toBeFalse();
});

it('says only that an answer could not be encoded', function (): void {
    $result = new SubagentResult('worker', 'run', 'parent-run', SubagentOutcome::Completed, "\xB1\x31");

    expect(toldEnding($result->toToolResult()))->toBe(['failed', 'The subagent produced output that could not be encoded.', false]);
});

/*
|--------------------------------------------------------------------------
| A run the application cancelled
|--------------------------------------------------------------------------
*/

it('keeps the reason for cancelling a run from the model and gives it to the application', function (bool $begun): void {
    $run = RunContext::root('root', new RunBudget(8));
    $cancel = fn () => $run->ledger->cancel(TOLD_PRIVATE);
    $begun ? $this->then = $cancel : $cancel();
    toldReplies([budgetHttpReply(1), budgetHttpReply(2, true)]);
    $told = toldByChild($this->session, $run);

    expect($this->ran)->toBe($begun ? 1 : 0)
        ->and(toldEnding($told))->toBe(['cancelled', 'its run was cancelled', false])
        ->and($run->ledger->cancelReason())->toBe(TOLD_PRIVATE)
        ->and(app(SubagentRunner::class)->run(new Subagent('worker', 'Works.', 'child', new RunBudget(5)), $this->session, $run, 'parent-run', 'look')->reason)->toBe(TOLD_PRIVATE);
})->with(['before the subagent began' => [false], 'while the subagent worked' => [true]]);

/*
|--------------------------------------------------------------------------
| A session another worker holds
|--------------------------------------------------------------------------
*/

it('names no session key in the errors about its lock', function (): void {
    expect(SessionLocked::forKey('told-key', 3)->getMessage())->toBe('Timed out after 3s waiting for the harness session lock. Another worker is holding it, so nothing was done under the lock.')
        ->and(SessionLocked::forKey('told-key', 3)->withDenied(['apr_1'])->getMessage())->toBe('Timed out after 3s waiting for the harness session lock. Another worker is holding it, so nothing was done under the lock. The denials given were recorded.')
        ->and(SessionLockLost::forKey('told-key')->getMessage())->toBe('session_lock_lost: the harness run no longer owns the session lock.')
        ->and(SessionLockLost::afterRejectedWrite('told-key')->getMessage())->toBe('session_lock_lost: the harness run no longer owns the session lock.');
});

it('gives the model no session key when a tool meets a held session', function (): void {
    $held = app(PrismHarness::class)->for($this->session->participant())->session('held');
    $this->then = fn () => $held->lock(fn (): string => 'both', waitSeconds: 0);
    toldReplies([budgetHttpReply(1), budgetHttpReply(2, true)]);
    $held->lock(fn () => $this->session->send('go'));

    expect(toldInRequest('call-1'))->toContain('waiting for the harness session lock')
        ->and(toldInRequest('call-1'))->not->toContain($held->key())
        ->and(toldStored())->not->toContain($held->key());
});

/*
|--------------------------------------------------------------------------
| A task the agent closes itself
|--------------------------------------------------------------------------
*/

/** A task list whose reading or storing fails, before or after the outcome is stored. */
function toldCompletes(?Throwable $find = null, ?Throwable $release = null, bool $stored = false): string
{
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => true);
    $tasks = app(PrismHarness::class)->tasks('work');
    $tasks->add('do the thing', 't-1');
    $tasks->claim('worker-a');
    $source = new class($tasks, $find, $release, $stored) implements AgentTaskSource
    {
        public function __construct(private AgentTaskSource $tasks, private ?Throwable $find, private ?Throwable $release, private bool $stored) {}

        public function claim(string $worker, ?int $leaseSeconds = null): ?AgentTask
        {
            return $this->tasks->claim($worker, $leaseSeconds);
        }

        public function release(AgentTask $task, string $worker, TaskOutcome $outcome): void
        {
            if (! $this->release instanceof Throwable || $this->stored) {
                $this->tasks->release($task, $worker, $outcome);
            }
            if ($this->release instanceof Throwable) {
                throw $this->release;
            }
        }

        public function pending(): int
        {
            return $this->tasks->pending();
        }

        public function find(string $id): ?AgentTask
        {
            return $this->find instanceof Throwable ? throw $this->find : $this->tasks->find($id);
        }
    };

    return toldByTool(TaskCompletionTool::for($source, test()->session, new ToolAuthorizer(app(GateContract::class), true), 'worker-a'), task_id: 't-1', outcome: 'done');
}

function toldTaskState(): ?TaskState
{
    return app(PrismHarness::class)->tasks('work')->find('t-1')?->state();
}

it('says that a task could not be read, and gives the error to the application', function (): void {
    Exceptions::fake();

    expect(toldCompletes(find: new RuntimeException(TOLD_PRIVATE)))->toBe('The task could not be read. No outcome was recorded.')
        ->and(toldTaskState())->toBe(TaskState::Claimed);
    Exceptions::assertReported(fn (RuntimeException $failure): bool => $failure->getMessage() === TOLD_PRIVATE);
});

it('says that an outcome could not be stored for certain, stored or not', function (string $error, bool $stored): void {
    Exceptions::fake();
    $failure = $error === 'locked' ? SessionLocked::forKey('told-key', 0) : new RuntimeException(TOLD_PRIVATE);

    expect(toldCompletes(release: $failure, stored: $stored))->toBe('The outcome could not be stored for certain. Check the task before you report it again.')
        ->and(toldTaskState())->toBe($stored ? TaskState::Done : TaskState::Claimed);
    expect(toldReported(RuntimeException::class))->toBe($failure);
})->with([
    'not stored' => ['store', false],
    'stored' => ['store', true],
    'the list is held' => ['locked', false],
]);

it('gives an error about a task to the application and the model its own sentence', function (string $at, string $text): void {
    Exceptions::fake();
    $failure = $at === 'find' ? UnmappableTask::corruptRecord('work', 'a row is no list') : InvalidTaskIdentifier::blank('worker');

    expect($at === 'find' ? toldCompletes(find: $failure) : toldCompletes(release: $failure))->toBe($text)
        ->and(toldReported($failure::class))->toBe($failure);
})->with([
    'find' => ['find', 'The task could not be read. No outcome was recorded.'],
    'release' => ['release', 'The outcome could not be stored for certain. Check the task before you report it again.'],
]);

it('refuses a task that was closed meanwhile, and closes one that is held', function (): void {
    expect(json_decode(toldCompletes(release: TaskNotReleasable::alreadyResolved('t-1', TaskState::Done)), true)['reason'])->toStartWith('You do not hold that task')
        ->and(app(PrismHarness::class)->tasks('work')->find('t-1')?->state())->toBe(TaskState::Claimed);
});

it('closes a task when nothing fails', function (): void {
    expect(json_decode(toldCompletes(), true))->toBe(['task_id' => 't-1', 'state' => 'done'])
        ->and(toldTaskState())->toBe(TaskState::Done);
});

/*
|--------------------------------------------------------------------------
| An output ceiling built in code
|--------------------------------------------------------------------------
*/

it('refuses a budget built with an output ceiling that is not positive', function (int $ceiling): void {
    try {
        new RunBudget(3, maxOutputTokensPerCall: $ceiling);
        $error = null;
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
    }

    expect($error)->toBe('Output ceilings must be positive integers or null.');
})->with(['zero' => [0], 'negative' => [-1]]);
