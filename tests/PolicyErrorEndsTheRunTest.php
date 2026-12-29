<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\AuthorizedTool;
use Prism\Harness\Tools\TaskCompletionTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismDuplicateToolCallId;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';

// The application's policies are asked once about each call, before its start
// is stored. One that cannot answer ends the run with its own error: nothing
// is stored about the call, an approval of it stays open, and the results of
// the calls that already ran are kept. What changed while they were asked, the
// mode, the run or a person's answer, counts for the call.

const POLICY_AWAY = 'The policy store is away.';

const POLICY_NOT_STARTED = 'Not run: this run was stopped before this call was started. Call the tool again if it is still needed.';

beforeEach(function (): void {
    paySetUp($this);
    $modes = config('prism-harness.agent.modes');
    config()->set('prism-harness.agent.modes', [...$modes, 'bare' => [...$modes['chat'], 'tools' => []], 'asking' => $modes['chat']]);
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    // What happens once while a policy is asked, by ability.
    $this->meanwhile = [];
    $this->may = [ToolAuthorizer::ABILITY => true, ToolAuthorizer::CALL_ABILITY => true];
    $this->asked = [ToolAuthorizer::ABILITY => 0, ToolAuthorizer::CALL_ABILITY => []];
    $test = $this;
    $answer = static function (string $ability) use ($test): bool {
        $meanwhile = $test->meanwhile[$ability] ?? null;
        if ($meanwhile !== null) {
            unset($test->meanwhile[$ability]);
            $meanwhile();
        }

        return $test->may[$ability] instanceof Throwable ? throw $test->may[$ability] : $test->may[$ability];
    };
    Gate::define(ToolAuthorizer::ABILITY, function (?Participant $user, Session $session, Tool $tool) use ($test, $answer): bool {
        $test->asked[ToolAuthorizer::ABILITY]++;

        return $answer(ToolAuthorizer::ABILITY);
    });
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (?Participant $user, Session $session, Tool $tool, array $arguments) use ($test, $answer): bool {
        $test->asked[ToolAuthorizer::CALL_ABILITY][] = $arguments['to'] ?? $arguments;

        return $answer(ToolAuthorizer::CALL_ABILITY);
    });
});

/** A tool class with a public method of its own. */
final class PolicyOwnTool extends Tool
{
    public function ownMethod(): string
    {
        return 'its own';
    }
}

/** An application's own wrapper around a tool. */
final class PolicyWrappedTool extends Tool
{
    public Tool $wrapped;

    public function handle(...$args): string|ToolOutput|ToolError
    {
        return $this->wrapped->handle(...$args);
    }
}

/** Registers "pay" as a tool of the kind the row names. */
function policyKind(string $kind): void
{
    $plain = app(ToolRegistry::class)->resolve(['pay'], paySession())['pay'];
    if ($kind === 'a class with methods of its own') {
        app(ToolRegistry::class)->register((new PolicyOwnTool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')
            ->using(static fn (string $to): string => (string) $plain->handle(to: $to)));
    }
    if ($kind === "the application's own wrapper") {
        $wrapper = (new PolicyWrappedTool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(static fn (string $to): string => 'not used');
        $wrapper->wrapped = $plain;
        app(ToolRegistry::class)->register($wrapper);
    }
}

dataset('policy kinds', ['a tool', 'a class with methods of its own', "the application's own wrapper"]);
dataset('policy abilities', [ToolAuthorizer::ABILITY, ToolAuthorizer::CALL_ABILITY]);
dataset('policy errors', [
    'an ordinary error' => [static fn (): Throwable => new RuntimeException(POLICY_AWAY)],
    'an error of Prism' => [static fn (): Throwable => new PrismException(POLICY_AWAY)],
    'an error of Prism with a code' => [static fn (): Throwable => new PrismDuplicateToolCallId],
    'an error of the harness' => [static fn (): Throwable => SessionLocked::forKey('another session', 0)],
]);

/** One turn in the form the row names; what the application is told. */
function policyTurn(string $form, string $prompt, ?RunContext $run = null): ?Throwable
{
    $run ??= str_ends_with($form, 'of a run') ? RunContext::root('policy', new RunBudget(6)) : null;
    if (str_ends_with($form, 'with a cap')) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
        app()->forgetInstance(AgentRuntime::class);
    }
    try {
        match (true) {
            str_starts_with($form, 'sendStructured()') => paySession()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']), context: $run),
            str_starts_with($form, 'send()') => paySession()->send($prompt, context: $run),
            default => iterator_to_array(paySession()->stream($prompt, context: $run), false),
        };
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

dataset('policy forms', ['send()', 'send() of a run', 'send() with a cap', 'sendStructured()', 'sendStructured() of a run', 'sendStructured() with a cap',
    'stream()', 'stream() of a run', 'stream() with a cap']);

/** Stores a yes to each of these questions, as decide() does before its run begins. */
function policyYes(string ...$ids): void
{
    $yes = new ToolResultMessage([], array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), array_values($ids)));
    $thread = paySession()->thread();
    method_exists($thread, 'recordDecisions') ? $thread->recordDecisions($yes) : $thread->record([$yes]);
}

/** The policy answers again. */
function policyBack(object $test): void
{
    $test->may = [ToolAuthorizer::ABILITY => true, ToolAuthorizer::CALL_ABILITY => true];
}

/** @return list<string> the calls whose start is stored, in order */
function policyStarts(): array
{
    $starts = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        $start = json_decode((string) $payload, true)[Thread::STARTED] ?? null;
        $start === null ?: $starts[] = $start['tool_call_id'];
    }

    return $starts;
}

/** Everything stored and everything sent, as one text. */
function policySeen(object $test): string
{
    return json_encode([DB::table('harness_thread_messages')->pluck('payload')->all(), $test->requests], JSON_THROW_ON_ERROR);
}

/** @return list<string> the messages of the person that are stored */
function policyMessages(): array
{
    return DB::table('harness_thread_messages')->where('type', 'user')->orderBy('position')->pluck('payload')
        ->map(static fn (mixed $payload): string => (string) json_decode((string) $payload, true)['content'])->all();
}

it('ends a run whose later step asks a policy that cannot answer, and keeps the result of the step before', function (string $form, string $ability): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->names = ['ALICE'];
    $error = new RuntimeException(POLICY_AWAY);
    $this->during = function () use ($ability, $error): void {
        $this->names = [1 => 'BOB'];
        $this->may[$ability] = $error;
    };
    $failed = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed): void {
        $failed[] = $event->exception;
    });

    expect(policyTurn($form, 'go'))->toBe($error)
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(2)
        ->and($failed)->toBe([RuntimeException::class])
        ->and(policyMessages())->toBe(['go']);
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and(policyMessages())->toBe(['go', 'last'])
        ->and(policySeen($this))->not->toContain(POLICY_AWAY);
})->with('policy forms')->with('policy abilities');

it('ends a run at a call whose policy cannot answer: the call before it keeps its result, the calls after it do not run', function (string $form, string $ability): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->names = ['ALICE', 'BOB', 'CAROL'];
    $error = new RuntimeException(POLICY_AWAY);
    $this->during = function () use ($ability, $error): void {
        $this->may[$ability] = $error;
    };

    expect(policyTurn($form, 'go'))->toBe($error)
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->asked[ToolAuthorizer::CALL_ABILITY])->toBe($ability === ToolAuthorizer::CALL_ABILITY ? ['ALICE', 'BOB'] : ['ALICE']);
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => POLICY_NOT_STARTED, 'call_3' => POLICY_NOT_STARTED])
        ->and(policyMessages())->toBe(['go', 'last'])
        ->and(policySeen($this))->not->toContain(POLICY_AWAY);
})->with(['send()', 'send() of a run', 'send() with a cap', 'sendStructured()', 'sendStructured() of a run', 'sendStructured() with a cap'])->with('policy abilities');

it('gives the application the very error of the policy, and the model nothing of it', function (string $way, Closure $make): void {
    $error = $make();
    $this->during = function () use ($error): void {
        $this->may[ToolAuthorizer::CALL_ABILITY] = $error;
    };
    if (in_array($way, ['send()', 'sendStructured()', 'stream()'], true)) {
        config()->set('prism-harness.agent.modes.chat.requires_approval', []);
        $this->names = ['ALICE'];
        $during = $this->during;
        $this->during = function () use ($during): void {
            $this->names = [1 => 'BOB'];
            $during();
        };
        $told = policyTurn($way, 'go');
    } else {
        [$alice, $bob] = payAsk();
        $told = payAnswer($way, [[$alice, true], [$bob, true]]);
    }
    policyBack($this);
    paySession()->send('last');

    expect($told)->toBe($error)
        ->and(policySeen($this))->not->toContain($error->getMessage())
        ->and($this->paid)->toBe(in_array($way, ['decide()', 'streamDecision()'], true) ? ['ALICE', 'BOB'] : ['ALICE']);
})->with(['send()', 'sendStructured()', 'stream()', 'decide()', 'streamDecision()'])->with('policy errors');

it('keeps the approval of a call whose policy cannot answer, and a later run starts it', function (string $form, string $ability): void {
    [$alice, $bob] = payAsk();
    policyYes($alice, $bob);
    $error = new RuntimeException(POLICY_AWAY);
    $this->during = function () use ($ability, $error): void {
        $this->may[$ability] = $error;
    };

    expect(policyTurn($form, 'next'))->toBe($error)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(policyStarts())->toBe(['fc_1'])
        ->and(policyMessages())->toBe(['go'])
        ->and($this->requests)->toHaveCount(1);
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB'])
        ->and(policyMessages())->toBe(['go', 'last']);
    paySession()->send('again');

    expect($this->paid)->toBe(['ALICE', 'BOB'])->and(policySeen($this))->not->toContain(POLICY_AWAY);
})->with('policy forms')->with('policy abilities');

it('keeps the approval for a tool of every kind', function (string $kind, string $ability): void {
    policyKind($kind);
    [$alice, $bob] = payAsk();
    Exceptions::fake();
    $error = new RuntimeException(POLICY_AWAY);
    $this->during = function () use ($ability, $error): void {
        $this->may[$ability] = $error;
    };

    expect(payAnswer('decide()', [[$alice, true], [$bob, true]]))->toBe($error)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(policyStarts())->toBe(['fc_1']);
    Exceptions::assertNothingReported();
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])->and(payTold($this)['call_2'])->toBe('PAID BOB');
})->with('policy kinds')->with('policy abilities');

it('ends a call whose policy never answers with a denial given after the approval', function (string $way): void {
    [$alice, $bob] = payAsk();
    $error = new RuntimeException(POLICY_AWAY);
    $this->during = function () use ($error): void {
        $this->may[ToolAuthorizer::CALL_ABILITY] = $error;
    };
    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect(policyTurn('send()', 'next'))->toBe($error)->and($this->requests)->toHaveCount(1);
    $no = [new ToolApprovalResponse($bob, false, 'We do not pay Bob.')];
    $way === 'decide()' ? paySession()->decide($no) : iterator_to_array(paySession()->streamDecision($no), false);

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and(payTold($this)['call_2'])->toContain('We do not pay Bob.')
        ->and($this->asked[ToolAuthorizer::CALL_ABILITY])->toBe(['ALICE', 'BOB', 'BOB']);
})->with(['decide()', 'streamDecision()']);

it('sends nothing when the policy for the offer cannot answer as a run begins', function (string $form, bool $approved): void {
    $asked = 0;
    if ($approved) {
        [$alice] = payAsk();
        policyYes($alice);
        $asked = 1;
    }
    $this->may[ToolAuthorizer::ABILITY] = $error = new RuntimeException(POLICY_AWAY);

    expect(policyTurn($form, 'next'))->toBe($error)
        ->and($this->requests)->toHaveCount($asked)
        ->and($this->paid)->toBe([])
        ->and(policyStarts())->toBe([]);
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe($approved ? ['ALICE'] : []);
})->with(['send()', 'sendStructured()', 'stream()', 'send() with a cap'])->with(['an approved call waits' => [true], 'nothing waits' => [false]]);

it('stores no start of an approved call a policy refuses, and the model reads the refusal', function (string $kind, string $way, string $ability, bool $refused): void {
    policyKind($kind);
    [$alice, $bob] = payAsk();
    $this->during = function () use ($ability, $refused): void {
        $this->may[$ability] = ! $refused;
    };

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe($refused ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(policyStarts())->toBe($refused ? ['fc_1'] : ['fc_1', 'fc_2'])
        ->and(payTold($this)['call_2'])->toContain(match (true) {
            ! $refused => 'PAID BOB',
            $ability === ToolAuthorizer::ABILITY => 'Tool call was not run because its tool is not offered',
            default => 'The host application refused this call with these arguments.',
        });
    policyBack($this);
    paySession()->send('last');

    expect($this->paid)->toBe($refused ? ['ALICE'] : ['ALICE', 'BOB']);
})->with('policy kinds')->with(['decide()', 'streamDecision()'])->with('policy abilities')->with(['refused' => [true], 'allowed' => [false]]);

it('does not run a free call of a tool of every kind when a policy refuses it during the run', function (string $kind, string $ability): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    policyKind($kind);
    $this->during = function () use ($ability): void {
        $this->may[$ability] = false;
    };
    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_2'])->not->toBe('PAID BOB')
        ->and(policyStarts())->toBe([]);
})->with('policy kinds')->with('policy abilities');

it('asks each policy once about each call', function (string $kind, bool $approved, bool $allowed): void {
    $approved ?: config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    policyKind($kind);
    if ($approved) {
        [$alice, $bob] = payAsk();
    }
    $this->asked[ToolAuthorizer::ABILITY] = 0;
    $this->may[ToolAuthorizer::CALL_ABILITY] = $allowed;
    $approved ? payAnswer('decide()', [[$alice, true], [$bob, true]]) : paySession()->send('go');

    // The policy for the offer is asked once more, as the run begins.
    expect($this->paid)->toBe($allowed ? ['ALICE', 'BOB'] : [])
        ->and($this->asked)->toBe([ToolAuthorizer::ABILITY => 3, ToolAuthorizer::CALL_ABILITY => ['ALICE', 'BOB']]);
})->with('policy kinds')->with(['approved' => [true], 'free' => [false]])->with(['allowed' => [true], 'refused' => [false]]);

/** "pay" calls a guarded tool, which no mode offers, inside its own handler. */
function policyNested(object $test, string $kind, ?Closure $before = null): void
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    app()->forgetInstance(AgentRuntime::class);
    $test->names = ['ALICE'];
    $test->shipped = [];
    $test->nestedTold = null;
    $guarded = AuthorizedTool::wrap(($kind === 'a tool' ? new Tool : new PolicyOwnTool)->as('ship')->for('Ship.')->withStringParameter('item', 'What')
        ->using(static function (string $item) use ($test): string {
            $test->shipped[] = $item;

            return 'SHIPPED '.$item;
        }), paySession(), app(ToolAuthorizer::class));
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(static function (string $to) use ($test, $guarded, $before): string {
        $before === null ?: $before();
        try {
            return (string) $guarded->handle(item: $to);
        } catch (Throwable $told) {
            $test->nestedTold = $told;

            return 'CAUGHT';
        }
    }));
}

it('asks both policies about a guarded tool that a tool calls itself, and not the mode', function (string $kind): void {
    $before = 0;
    policyNested($this, $kind, function () use (&$before): void {
        $before = $this->asked[ToolAuthorizer::ABILITY];
    });

    expect(policyTurn('send()', 'go'))->toBeNull()
        ->and($this->shipped)->toBe(['ALICE'])
        ->and($this->asked[ToolAuthorizer::ABILITY])->toBe($before + 1)
        ->and($this->asked[ToolAuthorizer::CALL_ABILITY])->toBe(['ALICE', ['item' => 'ALICE']])
        ->and(payTold($this))->toBe(['call_1' => 'SHIPPED ALICE']);
})->with(['a tool', 'a class with methods of its own']);

it('does not end the run when a policy cannot answer about a guarded tool that a tool calls itself', function (string $kind, string $ability): void {
    $error = new RuntimeException(POLICY_AWAY);
    policyNested($this, $kind, function () use ($ability, $error): void {
        $this->may[$ability] = $error;
    });

    expect(policyTurn('send()', 'go'))->toBeNull()
        ->and($this->shipped)->toBe([])
        ->and($this->nestedTold)->toBe($kind === 'a tool' ? $error : null)
        ->and(payTold($this))->toBe(['call_1' => $kind === 'a tool' ? 'CAUGHT' : Thread::NOT_OFFERED_RESULT])
        ->and(policySeen($this))->not->toContain(POLICY_AWAY);
})->with(['a tool', 'a class with methods of its own'])->with('policy abilities');

it('asks once about arguments core decodes for a class with methods of its own', function (): void {
    $seen = null;
    $tool = (new PolicyOwnTool)->as('list')->for('List.')->withArrayParameter('names', 'Names', new StringSchema('name', 'Name'))
        ->using(static function (array $names) use (&$seen): string {
            $seen = $names;

            return 'listed';
        });
    $guarded = AuthorizedTool::wrap($tool, paySession(), app(ToolAuthorizer::class));

    expect(AuthorizedTool::ask($guarded, ['names' => '["ALICE"]']))->toBeNull()
        ->and($guarded->handle(names: '["ALICE"]'))->toBe('listed')
        ->and($seen)->toBe(['ALICE'])
        ->and($this->asked[ToolAuthorizer::CALL_ABILITY])->toBe([['names' => ['ALICE']]]);
});

it('asks the policy for a call once about a task an agent completes', function (?string $outcome, bool $allowed): void {
    $tasks = app(PrismHarness::class)->tasks('work');
    $tasks->add('do the thing', 't-1');
    $tasks->claim('worker-a');
    $this->may[ToolAuthorizer::CALL_ABILITY] = $allowed;
    $session = paySession();
    $tool = AuthorizedTool::wrap(TaskCompletionTool::for($tasks, $session, app(ToolAuthorizer::class), 'worker-a'), $session, app(ToolAuthorizer::class));
    $arguments = ['task_id' => 't-1', ...($outcome === null ? [] : ['outcome' => $outcome])];
    $tool->handle(...$arguments);

    expect($this->asked[ToolAuthorizer::CALL_ABILITY])->toBe([$arguments])
        ->and($tasks->find('t-1')?->state)->toBe($allowed && $outcome === 'done' ? TaskState::Done : TaskState::Claimed);
})->with(['done' => ['done'], 'no outcome' => [null]])->with(['allowed' => [true], 'refused' => [false]]);

it('asks the policy about a task when nobody asked it about that one', function (string $by): void {
    $tasks = app(PrismHarness::class)->tasks('work');
    $tasks->add('do the thing', 't-1');
    $tasks->claim('worker-a');
    $complete = TaskCompletionTool::for($tasks, paySession(), new ToolAuthorizer(app(GateContract::class), true), 'worker-a');
    if ($by === 'a tool that names another task') {
        $wrapper = (new PolicyWrappedTool)->as(TaskCompletionTool::NAME)->for('Complete.')->withStringParameter('task_id', 'Id')->using(static fn (string $task_id): string => 'not used');
        $wrapper->wrapped = (new Tool)->as('inner')->for('Inner.')->withStringParameter('task_id', 'Id')
            ->using(function (string $task_id) use ($complete): string {
                $this->may[ToolAuthorizer::CALL_ABILITY] = false;

                return (string) $complete->handle(task_id: 't-1', outcome: 'done');
            });
        AuthorizedTool::wrap($wrapper, paySession(), app(ToolAuthorizer::class))->handle(task_id: 't-2');
    } else {
        $this->may[ToolAuthorizer::CALL_ABILITY] = false;
        $complete->handle(task_id: 't-1', outcome: 'done');
    }

    expect(array_slice($this->asked[ToolAuthorizer::CALL_ABILITY], -1))->toBe([['task_id' => 't-1', 'outcome' => 'done']])
        ->and($tasks->find('t-1')?->state)->toBe(TaskState::Claimed);
})->with(['a tool that names another task', 'a call without a run']);

it('asks the policy of the tool that completes a task when the run asked another one', function (string $run): void {
    $tasks = app(PrismHarness::class)->tasks('work');
    $tasks->add('do the thing', 't-1');
    $tasks->claim('worker-a');
    $own = paySession();
    $asked = [];
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (?Participant $user, Session $session) use ($own, &$asked): bool {
        $asked[] = $session->key() === $own->key();

        return $session->key() !== $own->key();
    });
    Gate::define('another.call', static fn (): bool => true);
    $authorizer = app(ToolAuthorizer::class);
    $complete = TaskCompletionTool::for($tasks, $own, $authorizer, 'worker-a');
    $guarded = match ($run) {
        'another ability' => AuthorizedTool::wrap($complete, $own, new ToolAuthorizer(app(GateContract::class), true, callAbility: 'another.call')),
        'an ability nobody defined' => AuthorizedTool::wrap($complete, $own, new ToolAuthorizer(app(GateContract::class), true, callAbility: 'missing.call')),
        'another session' => AuthorizedTool::wrap($complete, app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('other'), $authorizer),
    };
    $told = (string) $guarded->handle(task_id: 't-1', outcome: 'done');

    expect($told)->toContain('The host application refused this completion.')
        ->and(array_sum($asked))->toBe(1)
        ->and($tasks->find('t-1')?->state)->toBe(TaskState::Claimed);
})->with(['another ability', 'an ability nobody defined', 'another session']);

it('gives the application the very error of the policy for the offer as a run begins', function (string $form): void {
    $error = new PrismDuplicateToolCallId;
    $failed = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed): void {
        $failed[] = $event->exception;
    });
    $this->may[ToolAuthorizer::ABILITY] = $error;

    expect(policyTurn($form, 'go'))->toBe($error)
        ->and($failed)->toBe([PrismDuplicateToolCallId::class])
        ->and($this->requests)->toBe([])
        ->and($this->paid)->toBe([]);
})->with(['send()', 'sendStructured()', 'stream()', 'send() with a cap', 'stream() of a run']);

it('gives the application the very error of the policy for the offer as a run of a named agent begins', function (string $form): void {
    config()->set('prism-harness.agents.support', ['owner' => 'support', 'modes' => config('prism-harness.agent.modes'), 'default' => 'chat', 'provider' => 'openai', 'model' => 'gpt-4o']);
    app(ToolRegistry::class)->forAgent('support')->register(app(ToolRegistry::class)->resolve(['pay'], paySession())['pay'], 'support');
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->forAgent('support')->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $this->may[ToolAuthorizer::ABILITY] = $error = new PrismDuplicateToolCallId;
    $told = null;
    try {
        $form === 'send()' ? $session->send('go') : iterator_to_array($session->stream('go'), false);
    } catch (Throwable $thrown) {
        $told = $thrown;
    }

    expect($told)->toBe($error)->and($this->requests)->toBe([])->and($this->paid)->toBe([]);
})->with(['send()', 'stream()']);

/** Approves both calls and goes on in the way the row names. */
function policyApprove(string $way, string $alice, string $bob, ?RunContext $run = null): ?Throwable
{
    if (in_array($way, ['decide()', 'streamDecision()'], true)) {
        return payAnswer($way, [[$alice, true], [$bob, true]]);
    }
    policyYes($alice, $bob);

    return policyTurn($way, 'next', $run);
}

dataset('policy ways', ['decide()', 'streamDecision()', 'send() with a cap', 'sendStructured() of a run']);

/** Whether the turn ran to its end. The text reply is no document, which core tells a structured turn then. */
function policyFinished(string $way, ?Throwable $told): bool
{
    return str_starts_with($way, 'sendStructured()') ? $told instanceof PrismStructuredDecodingException : $told === null;
}

it('stores no start of an approved call whose tool the mode switched to while a policy is asked does not offer', function (string $way, string $ability, bool $switched): void {
    [$alice, $bob] = payAsk();
    $happened = 0;
    $this->during = function () use ($ability, $switched, &$happened): void {
        $this->meanwhile = [$ability => function () use ($switched, &$happened): void {
            $happened++;
            $switched ? paySession()->usingMode('bare') : null;
        }];
    };

    expect(policyFinished($way, policyApprove($way, $alice, $bob)))->toBeTrue()
        ->and($happened)->toBe(1)
        ->and($this->paid)->toBe($switched ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(policyStarts())->toBe($switched ? ['fc_1'] : ['fc_1', 'fc_2'])
        ->and(payTold($this)['call_2'])->toBe($switched ? 'Tool call was not run because its tool is not offered' : 'PAID BOB');
    paySession()->usingMode('chat');
    paySession()->send('last');

    expect($this->paid)->toBe($switched ? ['ALICE'] : ['ALICE', 'BOB']);
})->with('policy ways')->with('policy abilities')->with(['switched' => [true], 'not switched' => [false]]);

it('runs an approved call when the mode switched to while a policy is asked asks about its tool', function (string $ability): void {
    [$alice, $bob] = payAsk();
    $this->during = function () use ($ability): void {
        $this->meanwhile = [$ability => fn () => paySession()->usingMode('asking')];
    };

    expect(policyApprove('decide()', $alice, $bob))->toBeNull()
        ->and($this->meanwhile)->toBe([])
        ->and($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(policyStarts())->toBe(['fc_1', 'fc_2']);
})->with('policy abilities');

it('runs a free call under the mode switched to while a policy is asked', function (string $form, string $ability, ?string $to, string $reads): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->names = ['ALICE'];
    $happened = 0;
    $this->during = function () use ($ability, $to, &$happened): void {
        $this->names = [1 => 'BOB'];
        $this->meanwhile = [$ability => function () use ($to, &$happened): void {
            $happened++;
            $to === null ? null : paySession()->usingMode($to);
        }];
    };

    expect(policyFinished($form, policyTurn($form, 'go')))->toBeTrue()
        ->and($happened)->toBe(1)
        ->and($this->paid)->toBe($to === null ? ['ALICE', 'BOB'] : ['ALICE'])
        ->and(payTold($this)['call_2'])->toBe($reads);
})->with(['send()', 'sendStructured()', 'stream() of a run'])->with('policy abilities')->with([
    'no switch' => [null, 'PAID BOB'],
    'a mode without the tool' => ['bare', 'Tool call was not run because its tool is not offered'],
    'a mode that asks' => ['asking', "Not run: pay now needs a person's approval. Call the tool again if it is still needed, and the person will be asked."],
]);

it('stores no start of an approved call when the run is cancelled while a policy is asked, and keeps the approval', function (string $form, string $ability): void {
    [$alice, $bob] = payAsk();
    $run = RunContext::root('policy', new RunBudget(6));
    $this->during = function () use ($ability, $run): void {
        $this->meanwhile = [$ability => fn () => $run->ledger->cancel()];
    };

    expect(policyApprove($form, $alice, $bob, $run))->toBeInstanceOf(RunNotPermitted::class)
        ->and($run->ledger->cancelled())->toBeTrue()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(policyStarts())->toBe(['fc_1'])
        ->and($this->requests)->toHaveCount(1);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB']);
})->with(['send()', 'sendStructured()', 'stream()'])->with('policy abilities');

it('gives the model the denial a person stored while a policy is asked', function (string $way, string $ability, ?string $reason): void {
    [$alice, $bob] = payAsk();
    $this->during = function () use ($ability, $bob, $reason): void {
        $this->meanwhile = [$ability => fn () => paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($bob, false, $reason)])])];
    };

    expect(policyFinished($way, policyApprove($way, $alice, $bob)))->toBeTrue()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(policyStarts())->toBe(['fc_1'])
        ->and(payStored())->toContain([$bob, false])
        ->and(payTold($this)['call_2'])->toBe($reason ?? 'User denied tool execution');
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])->and(payTold($this)['call_2'])->toBe($reason ?? 'User denied tool execution');
})->with(['decide()', 'streamDecision()', 'send() with a cap'])->with('policy abilities')->with(['a reason' => ['We do not pay Bob.'], 'no reason' => [null]]);

it('makes the error again when a tool runs in another process', function (string $class, string $made): void {
    $sent = new PolicyCheckFailed(new RuntimeException('not used'));
    $error = PolicyCheckFailed::unwrapped(new PolicyCheckFailed(...['class' => $class, 'text' => POLICY_AWAY]));

    expect($sent->class)->toBe(RuntimeException::class)
        ->and($sent->text)->toBe('not used')
        ->and($sent->getMessage())->not->toContain('not used')
        ->and($error::class)->toBe($made)
        ->and($error->getMessage())->toBe(POLICY_AWAY);
})->with([
    'an error made from its message' => [PrismException::class, PrismException::class],
    'an error made from something else' => [ErrorException::class.'Missing', RuntimeException::class],
]);
