<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';

// A run that is cancelled or out of time starts no approved call. The call
// keeps its approval, the new message is not stored behind it, and a later
// run starts the call once. The tool counts its own runs.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['tick']);
    $this->session = callBudgetSession('stopped');
    $this->ran = [];
    // What the first call does after it ran.
    $this->first = fn () => null;
    $test = $this;
    replaceCallBudgetTool((new Tool)->as('tick')->for('Approved')->withNumberParameter('n', 'Which')->using(function (int $n) use ($test): string {
        $test->ran[] = $n;
        if ($n === 1) {
            ($test->first)();
        }

        return 'ran '.$n;
    }));
});

function stoppedContext(string $turn, ?int $seconds = null): RunContext
{
    return RunContext::root('stopped', new RunBudget(6, str_contains($turn, 'capped') ? 1000.0 : null, $seconds, 10), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 286]],
    ]);
}

/** @param  list<bool>  $answers  what a person said about each call, in order */
function stoppedTurn(string $turn, RunContext $run, array $answers): void
{
    $calls = array_map(fn (int $n): ToolCall => new ToolCall('call_'.$n, 'tick', ['n' => $n]), range(1, count($answers)));
    $decisions = array_map(fn (int $n): ToolApprovalResponse => new ToolApprovalResponse('apr_'.$n, $answers[$n - 1], $answers[$n - 1] ? null : 'not this one'), range(1, count($answers)));
    $given = in_array($turn, ['decide', 'streamDecision'], true);
    test()->session->thread()->record([
        new AssistantMessage('', $calls, toolApprovalRequests: array_map(fn (ToolCall $call): ToolApprovalRequest => new ToolApprovalRequest('apr_'.$call->arguments()['n'], $call->id), $calls)),
    ]);
    if (! $given) {
        // As decide() stores the answers, before the run begins.
        $stored = new ToolResultMessage(toolApprovalResponses: $decisions);
        $thread = test()->session->thread();
        method_exists($thread, 'recordDecisions') ? $thread->recordDecisions($stored) : $thread->record([$stored]);
    }
    if ($turn === 'decide') {
        test()->session->decide($decisions, $run);
    } elseif ($turn === 'streamDecision') {
        iterator_to_array(test()->session->streamDecision($decisions, $run), false);
    } else {
        callBudgetRun(explode(',', $turn)[0], test()->session, $run);
    }
}

function stoppedError(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return $failure::class;
    }

    return null;
}

/** @return list<string> the texts of the stored user messages */
function stoppedMessages(): array
{
    return stoppedSession()->thread()->storedMessages()->where('type', 'user')->orderBy('position')->get()
        ->map(fn ($row): string => $row->payload['content'] ?? '')->all();
}

function stoppedSession(): Session
{
    return app(PrismHarness::class)->for(test()->session->participant())->session('stopped');
}

function stoppedReply(string $turn): void
{
    $streams = str_starts_with($turn, 'stream');
    Http::fakeSequence()->push($streams ? budgetSseReply(1, true) : budgetHttpReply(1, true), 200, $streams ? ['Content-Type' => 'text/event-stream'] : [])
        ->push(budgetHttpReply(2, true));
}

dataset('stopped turns', ['send', 'send, capped', 'structured', 'structured, capped', 'stream', 'stream, capped', 'decide', 'streamDecision']);

it('starts no further approved call once the first one cancelled the run, and a later run starts it once', function (string $turn): void {
    $run = stoppedContext($turn);
    $this->first = fn () => $run->ledger->cancel('the person closed the window');
    Http::fakeSequence()->push(budgetHttpReply(1, true));
    $error = stoppedError(fn () => stoppedTurn($turn, $run, [true, true]));

    expect($this->ran)->toBe([1])->and($error)->toBe(RunNotPermitted::class)
        ->and(stoppedMessages())->toBe([]);
    Http::assertNothingSent();

    stoppedSession()->send('again');

    expect($this->ran)->toBe([1, 2])->and(stoppedMessages())->toBe(['again']);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => str_contains($request->body(), 'ran 1') && str_contains($request->body(), 'ran 2'));
})->with('stopped turns');

it('starts no further approved call once the time of the run is over', function (string $turn): void {
    $run = stoppedContext($turn, 3);
    $this->first = function () use ($run): void {
        while ($run->ledger->elapsedSeconds() < 3) {
            usleep(50_000);
        }
    };
    Http::fakeSequence()->push(budgetHttpReply(1, true));
    $error = stoppedError(fn () => stoppedTurn($turn, $run, [true, true]));

    expect($this->ran)->toBe([1])->and($error)->toBe(RunNotPermitted::class)
        ->and(stoppedMessages())->toBe([]);

    stoppedSession()->send('again');

    expect($this->ran)->toBe([1, 2])->and(stoppedMessages())->toBe(['again']);
})->with(['send', 'stream, capped']);

it('keeps a denial between two approved calls when the run stops', function (string $turn): void {
    $run = stoppedContext($turn);
    $this->first = fn () => $run->ledger->cancel();
    Http::fakeSequence()->push(budgetHttpReply(1, true));
    stoppedError(fn () => stoppedTurn($turn, $run, [true, false, true]));

    expect($this->ran)->toBe([1]);

    stoppedSession()->send('again');

    expect($this->ran)->toBe([1, 3]);
    Http::assertSent(fn ($request): bool => str_contains($request->body(), 'not this one') && str_contains($request->body(), 'ran 3'));
})->with(['send', 'stream, capped']);

it('starts every approved call of a run that goes on, and stores the message', function (string $turn): void {
    stoppedReply($turn);
    $error = stoppedError(fn () => stoppedTurn($turn, stoppedContext($turn), [true, true]));

    expect($error)->toBeNull()->and($this->ran)->toBe([1, 2])
        ->and(stoppedMessages())->toBe(in_array($turn, ['decide', 'streamDecision'], true) ? [] : ['go']);
    Http::assertSentCount(1);
})->with('stopped turns');

it('starts no approved call of a run that was cancelled before', function (string $turn): void {
    $run = stoppedContext($turn);
    $run->ledger->cancel();
    Http::fakeSequence()->push(budgetHttpReply(1, true));
    $error = stoppedError(fn () => stoppedTurn($turn, $run, [true, true]));

    expect($this->ran)->toBe([])->and($error)->toBe(RunNotPermitted::class)
        ->and(stoppedMessages())->toBe([]);
    Http::assertNothingSent();

    stoppedSession()->send('again');

    // An answer given to a run that is cancelled already is refused, and not kept.
    expect($this->ran)->toBe(in_array($turn, ['decide', 'streamDecision'], true) ? [] : [1, 2])
        ->and(stoppedMessages())->toBe(['again']);
})->with('stopped turns');
