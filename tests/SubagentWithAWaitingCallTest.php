<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A subagent stops for a person's answer to a call of its own. What the model
// that called it reads, and what a second call of the subagent does then.

function waitingChild(string $scope): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session($scope);
}

/** The answers one request gives the model, by call id. @return array<string, string> */
function waitingChildTold(array $request): array
{
    return array_column(array_filter($request['input'], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.paying', ['system_prompt' => 'You are the helper.', 'tools' => ['pay'], 'requires_approval' => ['pay'], 'skills' => [], 'max_steps' => 3]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', ['helper' => ['description' => 'Helps.', 'mode' => 'paying', 'max_steps' => 3]]);
    $this->paid = $this->parent = $this->child = [];
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to): string {
        $this->paid[] = $to;

        return "PAID {$to}";
    }));
    // Every message to the parent makes it call the helper once. The helper's
    // first reply calls pay, its later replies are a text.
    Http::fake(function (Request $request) {
        $raw = (string) $request->body();
        $body = json_decode($raw, true);
        $call = static fn (string $id, string $name, array $arguments): array => ['id' => 'fc_'.$id, 'type' => 'function_call', 'status' => 'completed', 'call_id' => $id, 'name' => $name, 'arguments' => json_encode($arguments)];
        $item = ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];
        if (str_contains($raw, 'You are the helper.')) {
            $this->child[] = $body;
            $item = count($this->child) === 1 ? $call('pay_1', 'pay', ['to' => 'ALICE']) : $item;
        } else {
            $this->parent[] = $body;
            $turn = intdiv(count($this->parent) + 1, 2);
            $item = count($this->parent) % 2 === 1 ? $call("helper_{$turn}", 'helper', ['task' => "Task {$turn}."]) : $item;
        }

        return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });

    waitingChild('chat')->send('first');
    $this->waiting = waitingChild('chat::sub::helper')->thread()->requestedApprovalIds();
});

it('tells the model that called it that a subagent with a waiting call completed, and nothing of the call', function (): void {
    $told = json_decode(waitingChildTold($this->parent[1])['helper_1'], true, 512, JSON_THROW_ON_ERROR);

    expect($this->waiting)->toHaveCount(1)
        ->and($this->paid)->toBe([])
        ->and($told['outcome'])->toBe('completed')
        ->and($told['succeeded'])->toBeTrue()
        ->and($told['reason'])->toBeNull()
        ->and($told['content'])->toBe('')
        ->and(array_keys($told))->toBe(['_framing', 'subagent', 'run_id', 'parent_run_id', 'outcome', 'succeeded', 'retryable', 'reason', 'usage', 'content']);
});

it('refuses a call of a subagent whose question has no answer yet, and goes on once a person has answered', function (bool $answer, array $paid, string $answered): void {
    $rows = waitingChild('chat::sub::helper')->thread()->storedMessages()->count();

    waitingChild('chat')->send('second');

    // Nothing is sent to the subagent, nothing is stored for it, and the question is still open.
    $told = json_decode(waitingChildTold($this->parent[3])['helper_2'], true, 512, JSON_THROW_ON_ERROR);
    expect($told['outcome'])->toBe('denied')
        ->and($told['reason'])->toBe("the subagent is waiting on a person's approval")
        ->and($this->child)->toHaveCount(1)
        ->and($this->paid)->toBe([])
        ->and(waitingChild('chat::sub::helper')->thread()->storedMessages()->count())->toBe($rows)
        ->and(waitingChild('chat::sub::helper')->thread()->pendingApprovalIds())->toBe($this->waiting);

    // A person answers: the subagent goes on from its question, not from the refused task.
    waitingChild('chat::sub::helper')->decide([new ToolApprovalResponse($this->waiting[0], $answer)]);

    expect($this->paid)->toBe($paid)
        ->and($this->child)->toHaveCount(2)
        ->and(waitingChildTold($this->child[1]))->toBe(['pay_1' => $answered])
        ->and(json_encode($this->child[1]))->not->toContain('Task 2.');

    // The next call of the subagent starts it again, and the call does not run a second time.
    waitingChild('chat')->send('third');

    expect($this->paid)->toBe($paid)
        ->and($this->child)->toHaveCount(3)
        ->and(json_encode($this->child[2]))->toContain('Task 3.');
})->with([
    'a yes' => [true, ['ALICE'], 'PAID ALICE'],
    'a no' => [false, [], 'User denied tool execution'],
]);

it('carries out an answer stored before a subagent is called again', function (bool $answer, array $paid, string $told): void {
    // The answer is stored, its turn does not start: another request holds the subagent's session.
    $release = waitingChild('chat::sub::helper')->holdFencedLock(30, 0);
    try {
        expect(fn () => waitingChild('chat::sub::helper')->decide([new ToolApprovalResponse($this->waiting[0], $answer)]))->toThrow(SessionLocked::class);
    } finally {
        $release();
    }
    expect($this->paid)->toBe([]);

    waitingChild('chat')->send('second');

    expect($this->paid)->toBe($paid)
        ->and($this->child)->toHaveCount(2)
        ->and(waitingChildTold($this->child[1]))->toBe(['pay_1' => $told])
        ->and(json_encode($this->child[1]))->toContain('Task 2.');
})->with([
    'a yes' => [true, ['ALICE'], 'PAID ALICE'],
    'a no' => [false, [], 'User denied tool execution'],
]);
