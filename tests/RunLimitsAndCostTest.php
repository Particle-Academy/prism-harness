<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentOutcome;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';

// A limit that is no usable number is refused, not read as "no limit". A run
// whose cost is not known leaves the total unknown, so a cap on the same
// ledger refuses the next call. A time limit is asked before every model call
// and every approved call.

const LIMIT_STEPS = 'A step budget must be a whole, non-negative number of steps.';
const LIMIT_COST = 'A cost budget must be a finite, non-negative number of USD or null.';
const LIMIT_TIME = 'A time budget must be a finite, non-negative number of seconds or null.';
const LIMIT_OUTPUT = 'Output ceilings must be positive integers or null.';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism.providers.openrouter.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.max_cost_usd', null);
});

/** @param  list<mixed>  $replies  each a body, [body, status] or a Throwable, in order */
function limitReplies(string $shape, array $replies): void
{
    Http::fake(function () use ($shape, &$replies) {
        $reply = array_shift($replies);
        if ($reply instanceof Throwable) {
            throw $reply;
        }
        if (is_array($reply) && array_key_exists(1, $reply)) {
            return Http::response($reply[0], $reply[1]);
        }

        return Http::response($reply, 200, is_string($reply) && $shape === 'stream' ? ['Content-Type' => 'text/event-stream'] : []);
    });
}

function limitReply(string $shape, int $index, bool $final = false): array|string
{
    return $shape === 'stream' ? budgetSseReply($index, $final) : budgetHttpReply($index, $final);
}

/** @return array{class-string, string}|null */
function limitError(Closure $turn): ?array
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return [$failure::class, $failure->getMessage()];
    }

    return null;
}

/** A later run on the same ledger, now with a cost cap far above what was spent. */
function limitCappedNext(RunContext $run, string $provider = 'anthropic'): ?string
{
    $capped = new RunContext($run->ledger, new RunBudget(30, 1000.0, maxOutputTokensPerCall: 10), pricing: [
        $provider => ['budget-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 286]],
    ]);
    $error = limitError(fn () => callBudgetSession('next')->usingProvider($provider)->send('go', context: $capped));

    return $error === null ? null : $error[1];
}

function limitUnknown(int $runs = 1): string
{
    return sprintf('cost budget cannot be enforced: %d run(s) reported no cost', $runs);
}

/*
|--------------------------------------------------------------------------
| Limits that are no usable number
|--------------------------------------------------------------------------
*/

it('refuses a configured limit that is no usable number before anything is sent', function (string $shape, string $key, mixed $value, string $text): void {
    config()->set('prism-harness.agent.'.$key, $value);
    $session = callBudgetSession('limits')->usingMaxSteps(3);
    limitReplies($shape, [limitReply($shape, 1, true)]);
    $error = limitError(fn () => callBudgetRun($shape, $session, null));

    expect([$error, $session->run()['status'] ?? null])->toBe([[InvalidArgumentException::class, $text], null]);
    Http::assertNothingSent();
})->with([
    'send, cost is a word' => ['send', 'max_cost_usd', 'abc', LIMIT_COST],
    'send, cost is negative' => ['send', 'max_cost_usd', -1, LIMIT_COST],
    'send, cost is NAN' => ['send', 'max_cost_usd', NAN, LIMIT_COST],
    'send, time with a unit' => ['send', 'max_seconds', '60s', LIMIT_TIME],
    'send, time is negative' => ['send', 'max_seconds', -1, LIMIT_TIME],
    'structured, time with a unit' => ['structured', 'max_seconds', '60s', LIMIT_TIME],
    'stream, time with a unit' => ['stream', 'max_seconds', '60s', LIMIT_TIME],
    'send, step ceiling is a word' => ['send', 'max_steps_ceiling', 'abc', LIMIT_STEPS],
    'send, step ceiling is a fraction' => ['send', 'max_steps_ceiling', 2.5, LIMIT_STEPS],
    'send, output ceiling with a unit' => ['send', 'max_output_tokens_per_call', '2k', LIMIT_OUTPUT],
]);

it('runs with a configured limit that is a number, a number as text, or not set', function (string $key, mixed $value): void {
    config()->set('prism-harness.agent.'.$key, $value);
    $session = callBudgetSession('limits');
    limitReplies('send', [limitReply('send', 1, true)]);

    expect(limitError(fn () => callBudgetRun('send', $session, null)))->toBeNull();
    Http::assertSentCount(1);
})->with([
    'time as text' => ['max_seconds', '60'],
    'time is an empty text' => ['max_seconds', ''],
    'cost is an empty text' => ['max_cost_usd', ''],
]);

it('refuses a declared limit that is no usable number', function (string $key, mixed $value, string $text): void {
    expect(limitError(fn () => RunBudget::fromArray([$key => $value])))->toBe([InvalidArgumentException::class, $text]);
})->with([
    'steps are a word' => ['max_steps', 'many', LIMIT_STEPS],
    'steps are a fraction' => ['max_steps', 2.5, LIMIT_STEPS],
    'cost with a unit' => ['max_cost_usd', '1 USD', LIMIT_COST],
    'time is a word' => ['max_seconds', 'soon', LIMIT_TIME],
    'output is a fraction' => ['max_output_tokens_per_call', 1.5, LIMIT_OUTPUT],
]);

it('refuses a budget built with a limit below zero or without a value', function (string $limit, string $text): void {
    expect(limitError(fn () => match ($limit) {
        'steps' => new RunBudget(-1),
        'cost' => new RunBudget(1, NAN),
        default => new RunBudget(1, maxSeconds: -1),
    }))->toBe([InvalidArgumentException::class, $text]);
})->with([
    'steps' => ['steps', LIMIT_STEPS],
    'cost' => ['cost', LIMIT_COST],
    'time' => ['time', LIMIT_TIME],
]);

it('reads a declared limit that is a number', function (string $form): void {
    $budget = RunBudget::fromArray(match ($form) {
        'as text' => ['max_steps' => '3', 'max_cost_usd' => '0.5', 'max_seconds' => '60'],
        'zero' => ['max_steps' => 0, 'max_cost_usd' => 0, 'max_seconds' => 0],
        default => ['max_steps' => null, 'max_cost_usd' => '', 'max_seconds' => null],
    });

    expect([$budget->maxSteps, $budget->maxCostUsd, $budget->maxSeconds])->toBe(match ($form) {
        'as text' => [3, 0.5, 60],
        'zero' => [0, 0.0, 0],
        default => [8, null, null],
    });
})->with(['as text', 'zero', 'not set']);

it('reads a declared output ceiling given as text', function (): void {
    expect(RunBudget::fromArray(['max_output_tokens_per_call' => '2048'])->maxOutputTokensPerCall)->toBe(2048);
});

/*
|--------------------------------------------------------------------------
| Costs that are not known
|--------------------------------------------------------------------------
*/

it('leaves the total unknown when one step reports no usable cost', function (string $shape, ?float $cost): void {
    $session = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    $fake = Prism::fake([...callBudgetResponses($shape, true, [0.04, $cost, 0.04]), ...callBudgetResponses('send', true, [0.04])]);
    callBudgetRun($shape, $session, $run);
    $fake->assertCallCount(3);

    expect($run->ledger->unmeteredRuns())->toBe(1)
        ->and(limitCappedNext($run))->toContain(limitUnknown());
    $fake->assertCallCount(3);
})->with([
    'send, none' => ['send', null],
    'send, NAN' => ['send', NAN],
    'send, negative' => ['send', -1.0],
    'send, INF' => ['send', INF],
    'structured, none' => ['structured', null],
    'stream, none' => ['stream', null],
]);

it('keeps the total when every step reports its cost', function (string $shape): void {
    $session = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    $fake = Prism::fake([...callBudgetResponses($shape, true, [0.04, 0.0, 0.04]), ...callBudgetResponses('send', true, [0.04])]);
    callBudgetRun($shape, $session, $run);

    expect($run->ledger->unmeteredRuns())->toBe(0)->and($run->ledger->costUsd())->toBe(0.08)
        ->and(limitCappedNext($run))->toBeNull();
    $fake->assertCallCount(4);
})->with(['send', 'structured', 'stream']);

it('charges the reserved cost under a cap when the reported one is no usable number', function (): void {
    $session = callBudgetSession();
    $run = callBudgetContext(1.0);
    Prism::fake(callBudgetResponses('send', true, [NAN]));
    callBudgetRun('send', $session, $run);

    expect($run->ledger->costUsd())->toBe(0.1)->and($run->ledger->reservedCostUsd())->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| Calls that failed
|--------------------------------------------------------------------------
*/

it('leaves the total unknown when a call was sent and failed', function (string $shape, int $status, ?string $type): void {
    $session = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies($shape, [
        $status === 0 ? new ConnectionException('synthetic') : [['error' => array_filter(['type' => $type, 'message' => 'synthetic'])], $status],
        limitReply('send', 2, true),
    ]);
    $error = limitError(fn () => callBudgetRun($shape, $session, $run));

    expect($error)->not->toBeNull()
        ->and($run->ledger->unmeteredRuns())->toBe(1)
        ->and(limitCappedNext($run))->toContain(limitUnknown());
    if ($status !== 0) {
        Http::assertSentCount(1);
    }
})->with([
    'send, overloaded' => ['send', 529, 'overloaded_error'],
    'send, server error' => ['send', 500, 'api_error'],
    'send, server error that names a refusal' => ['send', 500, 'invalid_request_error'],
    'send, bad request of another type' => ['send', 400, 'billing_error'],
    'send, unauthorized without a type' => ['send', 401, null],
    'send, no answer' => ['send', 0, null],
    'structured, overloaded' => ['structured', 529, 'overloaded_error'],
    'stream, overloaded' => ['stream', 529, 'overloaded_error'],
    'stream, bad request of another type' => ['stream', 400, 'billing_error'],
]);

it('counts a request the provider refused as free', function (string $shape, int $status, string $type): void {
    $session = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies($shape, [[['error' => ['type' => $type, 'message' => 'synthetic']], $status], limitReply('send', 2, true)]);
    $error = limitError(fn () => callBudgetRun($shape, $session, $run));

    expect($error)->not->toBeNull()
        ->and($run->ledger->unmeteredRuns())->toBe(0)->and($run->ledger->costUsd())->toBe(0.0)
        ->and(limitCappedNext($run))->toBeNull();
    Http::assertSentCount(2);
})->with([
    'send, bad request' => ['send', 400, 'invalid_request_error'],
    'send, unauthorized' => ['send', 401, 'authentication_error'],
    'send, forbidden' => ['send', 403, 'permission_error'],
    'send, not found' => ['send', 404, 'not_found_error'],
    'structured, unauthorized' => ['structured', 401, 'authentication_error'],
    'stream, unauthorized' => ['stream', 401, 'authentication_error'],
]);

function limitRouterReply(string $shape): array|string
{
    $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['index' => 0, 'id' => 'router-call', 'type' => 'function',
        'function' => ['name' => 'tick', 'arguments' => '{}']]]];
    $body = ['id' => 'router-reply', 'model' => 'budget-model',
        'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', $shape === 'stream' ? 'delta' : 'message' => $message]],
        'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5, 'is_byok' => false, 'cost' => 0.004]];

    return $shape === 'stream' ? 'data: '.json_encode($body)."\n\ndata: [DONE]\n\n" : $body;
}

it('keeps the cost of the calls before one that failed', function (string $shape, int $status, string $type, array $total): void {
    $session = callBudgetSession()->usingProvider('openrouter');
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies($shape, [limitRouterReply($shape), [['error' => ['type' => $type, 'message' => 'synthetic']], $status]]);
    $error = limitError(fn () => callBudgetRun($shape, $session, $run));
    Http::assertSentCount(2);

    expect($error)->not->toBeNull()
        ->and([$run->ledger->costUsd(), $run->ledger->unmeteredRuns()])->toBe($total);
})->with([
    'send, refused' => ['send', 401, 'authentication_error', [0.004, 0]],
    'structured, refused' => ['structured', 401, 'authentication_error', [0.004, 0]],
    'stream, refused' => ['stream', 401, 'authentication_error', [0.004, 0]],
    'send, overloaded' => ['send', 529, 'overloaded_error', [0.0, 1]],
]);

it('does not take an error of a tool for a refusal of the provider', function (string $shape): void {
    $session = callBudgetSession();
    replaceCallBudgetTool((new Tool)->as('tick')->for('Fails')->withoutErrorHandling()->using(function (): string {
        throw new RequestException(new Response(new GuzzleHttp\Psr7\Response(401, [], '{"error":{"type":"authentication_error"}}')));
    }));
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies($shape, [limitReply($shape, 1), limitReply($shape, 2, true)]);
    $error = limitError(fn () => callBudgetRun($shape, $session, $run));
    Http::assertSentCount(1);

    expect($error)->not->toBeNull()->and($run->ledger->unmeteredRuns())->toBe(1);
})->with(['send', 'stream']);

it('leaves the total unknown when a stream is not read to its end', function (): void {
    $session = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies('stream', [limitReply('stream', 1)]);
    $stream = $session->stream('go', context: $run);
    while ($stream->valid() && ! $stream->current() instanceof TextDeltaEvent) {
        $stream->next();
    }
    unset($stream);

    expect($run->ledger->unmeteredRuns())->toBe(1);
});

function limitChild(Session $parent, RunContext $run): SubagentOutcome
{
    return app(SubagentRunner::class)->run(new Subagent('worker', 'Works.', 'child', new RunBudget(5)), $parent, $run, 'parent-run', 'go')->outcome;
}

it('charges a failed subagent its reserved cost, also when it is started again', function (): void {
    config()->set('prism-harness.agent.modes.child', ['system_prompt' => 'A child.', 'tools' => [], 'skills' => [], 'max_steps' => 5]);
    $parent = callBudgetSession();
    // Each call reserves $0.10: a third one cannot fit.
    $run = callBudgetContext(0.25);
    $failure = [['error' => ['type' => 'overloaded_error', 'message' => 'synthetic']], 529];
    limitReplies('send', [$failure, $failure, limitReply('send', 3, true)]);
    $outcomes = [limitChild($parent, $run), limitChild($parent, $run), limitChild($parent, $run)];

    expect($outcomes)->toBe([SubagentOutcome::Failed, SubagentOutcome::Failed, SubagentOutcome::Exhausted])
        ->and($run->ledger->costUsd())->toBe(0.2)->and($run->ledger->unmeteredRuns())->toBe(0);
    Http::assertSentCount(2);
});

it('leaves the total of the tree unknown when a subagent failed without a cap', function (): void {
    config()->set('prism-harness.agent.modes.child', ['system_prompt' => 'A child.', 'tools' => [], 'skills' => [], 'max_steps' => 5]);
    $parent = callBudgetSession();
    $run = RunContext::root('uncapped', new RunBudget(10));
    limitReplies('send', [[['error' => ['type' => 'overloaded_error', 'message' => 'synthetic']], 529], limitReply('send', 2, true)]);

    expect(limitChild($parent, $run))->toBe(SubagentOutcome::Failed)
        ->and($run->ledger->unmeteredRuns())->toBe(1)
        ->and(limitCappedNext($run))->toContain(limitUnknown());
    Http::assertSentCount(1);
});

/*
|--------------------------------------------------------------------------
| The time of a run without a context
|--------------------------------------------------------------------------
*/

/** @param  array<string, mixed>  $extra */
function limitTimedSession(int $seconds, array $extra = []): Session
{
    config()->set('prism-harness.agent.max_seconds', $seconds);
    config()->set($extra);
    $session = callBudgetSession('timed');
    test()->ran = 0;
    $test = test();
    replaceCallBudgetTool((new Tool)->as('tick')->for('Takes time')->using(function () use ($test): string {
        if (++$test->ran === 1) {
            usleep(1_100_000);
        }

        return 'ran '.$test->ran;
    }));

    return $session;
}

it('makes no further model call once the configured time is over', function (string $shape): void {
    $session = limitTimedSession(1);
    limitReplies($shape, [limitReply($shape, 1), limitReply($shape, 2, true)]);
    $error = limitError(fn () => callBudgetRun($shape, $session, null));
    Http::assertSentCount(1);

    expect($error[0] ?? null)->toBe(RunNotPermitted::class)->and($error[1] ?? '')->toContain('time budget exhausted')
        ->and($this->ran)->toBe(1)->and($session->run()['status'])->toBe('failed')
        // What the first step did is kept.
        ->and(json_encode($session->thread()->storedMessages()->get()->pluck('payload')->all()))->toContain('ran 1');
})->with(['send', 'structured', 'stream']);

it('makes every model call when the configured time is not over', function (string $shape): void {
    $session = limitTimedSession(60);
    limitReplies($shape, [limitReply($shape, 1), limitReply($shape, 2, true)]);

    expect(limitError(fn () => callBudgetRun($shape, $session, null)))->toBeNull()
        ->and($this->ran)->toBe(1)->and($session->run()['status'])->toBe('completed');
    Http::assertSentCount(2);
})->with(['send', 'structured', 'stream']);

/** Two approved calls: the first takes longer than one second. */
function limitApproved(string $turn, int $seconds): ?array
{
    $session = limitTimedSession($seconds, ['prism-harness.agent.modes.chat.requires_approval' => ['tick']]);
    $shape = in_array($turn, ['stream', 'streamDecision'], true) ? 'stream' : $turn;
    limitReplies($shape, [limitReply($shape, 1, true)]);
    $session->thread()->record([new AssistantMessage('', [new ToolCall('call_1', 'tick', []), new ToolCall('call_2', 'tick', [])],
        toolApprovalRequests: [new ToolApprovalRequest('apr_1', 'call_1'), new ToolApprovalRequest('apr_2', 'call_2')])]);
    $answers = [new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)];
    if (! in_array($turn, ['decide', 'streamDecision'], true)) {
        // As decide() stores the answers, before the run begins.
        $stored = new ToolResultMessage(toolApprovalResponses: $answers);
        $thread = $session->thread();
        method_exists($thread, 'recordDecisions') ? $thread->recordDecisions($stored) : $thread->record([$stored]);
    }

    return limitError(fn () => match ($turn) {
        'decide' => $session->decide($answers),
        'streamDecision' => iterator_to_array($session->streamDecision($answers), false),
        default => callBudgetRun($turn, $session, null),
    });
}

it('starts no further approved call once the configured time is over', function (string $turn): void {
    $error = limitApproved($turn, 1);

    expect($this->ran)->toBe(1)->and($error[0] ?? null)->toBe(RunNotPermitted::class);
    Http::assertNothingSent();
})->with(['send', 'structured', 'stream', 'decide', 'streamDecision']);

it('starts every approved call when the configured time is not over', function (string $turn): void {
    expect(limitApproved($turn, 60))->toBeNull()->and($this->ran)->toBe(2);
    Http::assertSentCount(1);
})->with(['send', 'structured', 'stream', 'decide', 'streamDecision']);
