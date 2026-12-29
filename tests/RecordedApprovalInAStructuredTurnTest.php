<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// README: "An approval your application stored with `record()` is used by the
// next `send('')` or `stream('')`." A structured turn on OpenAI's chat
// completions does not use it: "the turn answers and the call does not run, not
// in a later turn either." With a system message behind the step the harness
// carries the approval out itself before the turn: the call runs, once.

beforeEach(function (): void {
    paySetUp($this);
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $this->names = ['ALICE'];
    $test = $this;
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test) {
        str_ends_with($request->url(), '/chat/completions') || throw new LogicException('The request went to '.$request->url());
        $test->requests[] = json_decode((string) $request->body(), true);
        [$names, $test->names] = [$test->names, []];
        $message = $names === [] ? ['role' => 'assistant', 'content' => '{"title":"t"}'] : ['role' => 'assistant', 'content' => null,
            'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'pay', 'arguments' => json_encode(['to' => $names[0]])]]]];

        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $names === [] ? 'stop' : 'tool_calls']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
});

it('runs a call whose approval was recorded once when a system message is stored behind its step', function (bool $system): void {
    [$alice] = payAsk();
    paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($alice, true)])]);
    if ($system) {
        paySession()->thread()->record([new SystemMessage('Note.')]);
    }
    $read = fn (): array => array_values(array_column(array_filter(end($this->requests)['messages'], static fn (array $message): bool => $message['role'] === 'tool'), 'content'));
    $paid = $system ? ['ALICE'] : [];
    $text = $system ? 'PAID ALICE' : 'Tool call was not run because a message followed its approval';

    $document = paySession()->sendStructured('', new ObjectSchema('doc', 'A document', [new StringSchema('title', 'Its title')], ['title']))->structured();

    expect($document)->toBe(['title' => 't'])
        ->and($this->paid)->toBe($paid);
    if ($system) {
        expect($read())->toBe([$text]);
    }

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);
        expect($read())->toBe([$text])
            ->and($this->paid)->toBe($paid);
    }
})->with(['a system message' => [true], 'no system message' => [false]]);

// The same turn with a message: the harness then carries the approval out
// itself, unless a person stopped the run that asked.
it('carries a recorded approval out once at a structured turn with a message, and never after a Stop', function (bool $stopped): void {
    [$alice] = payAsk();
    paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($alice, true)])]);
    if ($stopped) {
        expect(paySession()->cancel((string) paySession()->run()['id']))->toBe(CancelOutcome::Ok);
    }
    $read = fn (): array => array_values(array_column(array_filter(end($this->requests)['messages'], static fn (array $message): bool => $message['role'] === 'tool'), 'content'));
    $paid = $stopped ? [] : ['ALICE'];
    $text = $stopped ? 'Not run: the run was cancelled.' : 'PAID ALICE';

    $document = paySession()->sendStructured('Something else', new ObjectSchema('doc', 'A document', [new StringSchema('title', 'Its title')], ['title']))->structured();
    expect($document)->toBe(['title' => 't'])
        ->and($read())->toBe([$text])
        ->and($this->paid)->toBe($paid);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);
        expect($read())->toBe([$text])
            ->and($this->paid)->toBe($paid)
            ->and(paySession()->approvalStatus($alice))->toBe($stopped ? 'cancelled' : 'approved');
    }
})->with(['stopped' => [true], 'nobody stopped it' => [false]]);
