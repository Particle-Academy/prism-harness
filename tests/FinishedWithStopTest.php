<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\StructuredAgentResponse;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\CostObserver;
use Tests\Fixtures\Participant;

// Some servers of the Chat Completions format end a reply that calls a tool
// with "stop". Its calls are treated as those of a reply that ends with
// "tool_calls": every row runs with both. "look" runs without asking, "pay"
// asks. The tools count their runs, and the rest is read from the requests.

beforeEach(function (): void {
    Http::preventStrayRequests();
    Event::fake([RunFailed::class]);
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.mistral.api_key', 'sk-test');
    config()->set('prism-harness.agent.model', 'some-model');
    config()->set('prism-harness.agent.modes.chat.tools', ['look', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 5);
    $this->ran = [];
    $this->sent = [];
    // The finish reason and the tool of the first reply; every later reply is a document.
    $this->first = null;
    $this->counts = true;
    $test = $this;
    foreach (['look', 'pay'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->withStringParameter('to', 'Who')->using(function (string $to) use ($test, $name): string {
            $test->ran[] = $name.' '.$to;

            return 'did '.$name;
        }));
    }
    Http::fake(function (Request $request) use ($test) {
        $test->sent[] = $body = json_decode($request->body(), true);
        [$first, $test->first] = [$test->first, null];
        [$finish, $tool] = $first ?? ['stop', null];
        $calls = $tool === null ? [] : [['id' => 'finish001', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{"to":"ALICE"}']]];
        $text = $tool === null ? '{"answer":"done"}' : '';
        $usage = $test->counts ? ['usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5]] : [];
        if (($body['stream'] ?? false) !== true) {
            return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'some-model',
                'choices' => [['index' => 0, 'finish_reason' => $finish, 'message' => ['role' => 'assistant', 'content' => $text, ...($calls === [] ? [] : ['tool_calls' => $calls])]]], ...$usage]);
        }
        $chunk = static fn (array|object $delta, ?string $finish, array $more = []): string => 'data: '.json_encode(['id' => 'c1', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'some-model',
            'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]], ...$more])."\n\n";
        $delta = $calls === [] ? ['content' => $text] : ['tool_calls' => [['index' => 0, ...$calls[0]]]];

        return Http::response($chunk(['role' => 'assistant', ...$delta], null).$chunk((object) [], $finish, $usage)."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']);
    });
});

function finishSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function finishRun(string $way, ?CostObserver $observer = null): ?RunContext
{
    $price = ['some-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1000, 'toolOverheadTokens' => 300]];

    return match ($way) {
        'without a run context' => null,
        'with a run context' => RunContext::root('own', new RunBudget(10)),
        'with a cost cap' => RunContext::root('capped', new RunBudget(10, 1000.0, maxOutputTokensPerCall: 100), ['openai' => $price, 'mistral' => $price], observer: $observer),
    };
}

/** Takes a turn whose first reply calls $tool and ends with $finish. */
function finishTurn(object $test, string $form, string $finish, string $tool, ?RunContext $run): StructuredAgentResponse|StructuredSchemaViolation|null
{
    config()->set('prism-harness.agent.provider', $form === 'sendStructured' ? 'mistral' : 'openai');
    $test->first = [$finish, $tool];
    if ($form === 'sendStructured') {
        try {
            return finishSession()->sendStructured('go', new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer']), context: $run);
        } catch (StructuredSchemaViolation $told) {
            return $told;
        }
    }
    $form === 'stream' ? iterator_to_array(finishSession()->stream('go', context: $run), false) : finishSession()->send('go', context: $run);

    return null;
}

function finishAnswer(string $form, ToolApprovalResponse $answer, ?RunContext $run): void
{
    $form === 'stream' ? iterator_to_array(finishSession()->streamDecision([$answer], $run), false) : finishSession()->decide([$answer], $run);
}

/** @return list<string> the approval ids the stored steps ask for */
function finishAsked(): array
{
    return DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->pluck('payload')
        ->flatMap(static fn (string $payload): array => array_column(json_decode($payload, true)['tool_approval_requests'] ?? [], 'approval_id'))->values()->all();
}

/** @return array{list<string>, array<string, string>} the calls a request holds, and its results by call id */
function finishHeld(array $body): array
{
    $calls = array_merge(...array_map(static fn (array $message): array => array_column($message['tool_calls'] ?? [], 'id'), $body['messages']));

    return [$calls, array_column(array_filter($body['messages'], static fn (array $message): bool => $message['role'] === 'tool'), 'content', 'tool_call_id')];
}

dataset('finish reasons', ['stop', 'tool_calls']);
dataset('finish ways', ['without a run context', 'with a run context', 'with a cost cap']);

it('runs a call that needs no approval, and the next request holds it with its result', function (string $form, string $way, string $finish): void {
    finishTurn($this, $form, $finish, 'look', finishRun($way));

    expect($this->ran)->toBe(['look ALICE'])
        ->and($this->sent)->toHaveCount(2)
        ->and(finishHeld($this->sent[1]))->toBe([['finish001'], ['finish001' => 'did look']])
        ->and(finishSession()->run()['status'] ?? null)->toBe('completed');

    finishSession()->send('next');

    expect($this->ran)->toBe(['look ALICE'])
        ->and(finishHeld(end($this->sent)))->toBe([['finish001'], ['finish001' => 'did look']]);
    Event::assertNotDispatched(RunFailed::class);
})->with(['stream', 'send'])->with('finish ways')->with('finish reasons');

it('waits for the approval of a call that needs one, and an approval runs it', function (string $form, string $way, string $finish): void {
    finishTurn($this, $form, $finish, 'pay', finishRun($way));
    $asked = finishAsked();

    expect($asked)->toHaveCount(1)
        ->and($this->ran)->toBe([])
        ->and($this->sent)->toHaveCount(1)
        ->and(finishSession()->run()['status'] ?? null)->toBe('completed')
        ->and(finishSession()->run()['finish_reason'] ?? null)->toBe('tool-calls');

    finishAnswer($form, new ToolApprovalResponse($asked[0], true), finishRun($way));

    expect($this->ran)->toBe(['pay ALICE'])
        ->and($this->sent)->toHaveCount(2)
        ->and(finishHeld($this->sent[1]))->toBe([['finish001'], ['finish001' => 'did pay']]);

    // The same approval once more, and a later turn, run nothing.
    finishAnswer($form, new ToolApprovalResponse($asked[0], true), finishRun($way));
    finishSession()->send('next');

    expect($this->ran)->toBe(['pay ALICE'])
        ->and(finishAsked())->toBe($asked)
        ->and(finishHeld(end($this->sent)))->toBe([['finish001'], ['finish001' => 'did pay']]);
    Event::assertNotDispatched(RunFailed::class);
})->with(['stream', 'send'])->with('finish ways')->with('finish reasons');

it('does not run a denied call, and the model reads the reason', function (string $form, string $way, string $finish): void {
    finishTurn($this, $form, $finish, 'pay', finishRun($way));
    $asked = finishAsked();

    expect($asked)->toHaveCount(1);

    finishAnswer($form, new ToolApprovalResponse($asked[0], false, 'Too much money.'), finishRun($way));

    expect($this->ran)->toBe([])
        ->and($this->sent)->toHaveCount(2)
        ->and(finishHeld($this->sent[1]))->toBe([['finish001'], ['finish001' => 'Too much money.']]);
})->with(['stream'])->with('finish ways')->with('finish reasons');

it('charges the reserved maximum for a streamed reply with a call and without token counts', function (string $tool, string $finish): void {
    $this->counts = false;
    $observer = new CostObserver;
    finishTurn($this, 'stream', $finish, $tool, finishRun('with a cost cap', $observer));

    expect($this->ran)->toBe($tool === 'look' ? ['look ALICE'] : [])
        ->and(finishAsked())->toHaveCount($tool === 'look' ? 0 : 1)
        ->and($this->sent)->toHaveCount($tool === 'look' ? 2 : 1)
        ->and($observer->settlements)->toHaveCount($tool === 'look' ? 2 : 1)
        ->and($observer->settlements[0]->usageKnown)->toBeFalse()
        ->and($observer->settlements[0]->chargedUsd)->toBe($observer->reservations[0]->worstCaseUsd)
        ->and($observer->settlements[0]->chargedUsd)->toBeGreaterThan(0.0)
        ->and(finishSession()->run()['status'] ?? null)->toBe('completed');
    Event::assertNotDispatched(RunFailed::class);
})->with(['look', 'pay'])->with('finish reasons');

it('finishes a structured turn with its document after the call ran', function (string $way, string $finish): void {
    $answer = finishTurn($this, 'sendStructured', $finish, 'look', finishRun($way));

    expect($answer)->toBeInstanceOf(StructuredAgentResponse::class)
        ->and($answer->structured())->toBe(['answer' => 'done'])
        ->and($this->ran)->toBe(['look ALICE'])
        ->and(finishHeld($this->sent[1]))->toBe([['finish001'], ['finish001' => 'did look']])
        ->and(finishSession()->run()['status'] ?? null)->toBe('completed');
    Event::assertNotDispatched(RunFailed::class);
})->with('finish ways')->with('finish reasons');

it('ends a structured turn whose call waits with an error, and the call does not run', function (string $way, string $finish): void {
    $told = finishTurn($this, 'sendStructured', $finish, 'pay', finishRun($way));

    expect($told)->toBeInstanceOf(StructuredSchemaViolation::class)
        ->and($told->code())->toBe('structured_unreadable')
        ->and($this->ran)->toBe([])
        ->and($this->sent)->toHaveCount(1)
        ->and(finishSession()->run()['status'] ?? null)->toBe('failed');

    finishSession()->send('next');

    expect($this->ran)->toBe([]);
})->with('finish ways')->with('finish reasons');
