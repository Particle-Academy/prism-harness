<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\CostObserver;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';

// Some servers send no token counts with a streamed reply. A reply that ends
// on its tool calls is whole all the same: a question in it stands, and an
// approval runs the call. What the reply cost is not known.

beforeEach(function (): void {
    Http::preventStrayRequests();
    Event::fake([RunFailed::class]);
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->paid = [];
    $this->requests = 0;
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid[] = $to;

        return "PAID {$to}";
    }));
});

function uncountedSession(string $scope = 'chat'): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session($scope);
}

/** Streamed replies without token counts: a call of pay per name, then a text. @param list<string> $names */
function uncountedReplies(object $test, string $format, array $names): void
{
    config()->set('prism.providers.openai.api_format', $format);
    Http::fake(function (Request $request) use ($test, $format, $names) {
        $n = ++$test->requests;
        $name = $names[$n - 1] ?? null;
        $line = static fn (array $data): string => (isset($data['type']) ? "event: {$data['type']}\n" : '').'data: '.json_encode($data)."\n\n";
        $arguments = json_encode(['to' => $name]);
        if ($format === 'chat_completions') {
            $delta = $name === null ? ['content' => 'done'] : ['tool_calls' => [['index' => 0, 'id' => "call_{$n}", 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => $arguments]]]];
            $chunk = static fn (array|object $delta, ?string $finish): string => $line(['id' => "chat_{$n}", 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'gpt-4o',
                'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]);
            $body = $chunk(['role' => 'assistant', ...$delta], null).$chunk((object) [], $name === null ? 'stop' : 'tool_calls')."data: [DONE]\n\n";
        } else {
            $item = $name === null
                ? ['id' => "msg_{$n}", 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]
                : ['id' => "fc_{$n}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$n}", 'name' => 'pay', 'arguments' => $arguments];
            $reply = ['id' => "resp_{$n}", 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item]];
            $body = implode('', array_map($line, [
                ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', ...($name === null ? ['content' => []] : ['arguments' => ''])]],
                $name === null
                    ? ['type' => 'response.output_text.delta', 'output_index' => 0, 'content_index' => 0, 'item_id' => $item['id'], 'delta' => 'done']
                    : ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => $item['id'], 'arguments' => $arguments],
                ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
                ['type' => 'response.completed', 'response' => $reply],
            ]));
        }

        return Http::response($body, 200, ['Content-Type' => 'text/event-stream']);
    });
}

/** @param iterable<mixed> $events @return list<string> the approval ids the application is shown */
function uncountedQuestions(iterable $events): array
{
    $asked = [];
    foreach ($events as $event) {
        if ($event instanceof ToolApprovalRequestEvent) {
            $asked[] = $event->approvalId;
        } elseif ($event instanceof RunStep && $event->type === RunStep::APPROVAL_REQUEST) {
            $asked[] = $event->data['approvalId'];
        }
    }

    return $asked;
}

/** $0.10 is reserved for the output of each call: 10 tokens at $10,000 per million. */
function uncountedCap(CostObserver $observer): RunContext
{
    return RunContext::root('capped', new RunBudget(10, 5.0, maxOutputTokensPerCall: 10), [
        'openai' => ['gpt-4o' => ['inputPerMTok' => 1, 'outputPerMTok' => 10000, 'toolOverheadTokens' => 286]],
    ], observer: $observer);
}

it('keeps each question of a streamed reply without token counts, and an approval runs its call', function (string $format, string $way): void {
    uncountedReplies($this, $format, ['ALICE', 'BOB']);
    if ($way === 'with a time limit') {
        config()->set('prism-harness.agent.max_seconds', 60);
    }
    $context = static fn (): ?RunContext => match ($way) {
        'with a run context' => RunContext::root('own', new RunBudget(10)),
        'with a cost cap' => uncountedCap(new CostObserver),
        default => null,
    };

    $asked = uncountedQuestions(uncountedSession()->stream('go', context: $context()));
    $runs = [uncountedSession()->run()];

    expect($asked)->toHaveCount(1)
        ->and($this->paid)->toBe([]);

    // Each question is approved as it is shown. A refused approval is kept
    // here, so that a call that did not run is told by what was paid.
    $refused = [];
    while ($asked !== [] && $refused === [] && $this->requests < 3) {
        try {
            $asked = uncountedQuestions(uncountedSession()->streamDecision([new ToolApprovalResponse($asked[0], true)], $context()));
        } catch (Throwable $refusal) {
            $refused[] = $refusal::class;
        }
        $runs[] = uncountedSession()->run();
    }

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and($refused)->toBe([])
        ->and($asked)->toBe([])
        ->and($this->requests)->toBe(3)
        ->and(array_column($runs, 'status'))->toBe(['completed', 'completed', 'completed'])
        ->and(array_column($runs, 'finish_reason'))->toBe(['tool-calls', 'tool-calls', 'stop']);
    Event::assertNotDispatched(RunFailed::class);
})->with(['chat_completions', 'responses'])->with(['without a run context', 'with a run context', 'with a time limit', 'with a cost cap']);

it('charges the reserved maximum for a streamed question without token counts', function (string $format): void {
    uncountedReplies($this, $format, ['ALICE']);
    $observer = new CostObserver;
    $run = uncountedCap($observer);

    expect(uncountedQuestions(uncountedSession()->stream('go', context: $run)))->toHaveCount(1)
        ->and($observer->settlements)->toHaveCount(1)
        ->and($observer->settlements[0]->usageKnown)->toBeFalse()
        ->and($observer->settlements[0]->chargedUsd)->toBe($observer->reservations[0]->worstCaseUsd)
        ->and($run->ledger->costUsd())->toBe($observer->reservations[0]->worstCaseUsd)
        ->and($run->ledger->costUsd())->toBeGreaterThan(0.1);
})->with(['chat_completions', 'responses']);

it('counts a streamed question without token counts as a model call of unknown cost', function (string $format): void {
    uncountedReplies($this, $format, ['ALICE']);
    $run = RunContext::root('own', new RunBudget(10));

    expect(uncountedQuestions(uncountedSession()->stream('go', context: $run)))->toHaveCount(1);

    $capped = new RunContext($run->ledger, new RunBudget(10, 1000.0, maxOutputTokensPerCall: 10), pricing: [
        'openai' => ['gpt-4o' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 286]],
    ]);

    expect(fn () => uncountedSession('next')->send('go', context: $capped))
        ->toThrow(RuntimeException::class, 'cost budget cannot be enforced: 1 run(s) reported no cost')
        ->and($this->requests)->toBe(1);
})->with(['chat_completions', 'responses']);

it('still reports a stream that broke off, or lacks its last token counts, as failed', function (bool $context, array $missing, string $failure): void {
    config()->set('prism.providers.anthropic.api_key', 'test-only');
    $session = callBudgetSession('cut');
    $events = array_filter(explode("\n\n", trim(budgetSseReply(1, true))),
        static fn (string $event): bool => ! in_array(json_decode(substr($event, strpos($event, 'data: ') + 6), true)['type'], $missing, true));
    Http::fake(fn () => Http::response(implode("\n\n", $events)."\n\n", 200, ['Content-Type' => 'text/event-stream']));

    iterator_to_array($session->stream('go', context: $context ? RunContext::root('own', new RunBudget(10)) : null), false);

    expect($session->run())->toMatchArray(['status' => 'failed', 'failure' => $failure]);
    Event::assertDispatched(RunFailed::class);
})->with(['without a run context' => [false], 'with a run context' => [true]])->with([
    'broken off' => [['message_delta', 'message_stop'], 'error'],
    'without its last counts' => [['message_delta'], 'unknown'],
]);
