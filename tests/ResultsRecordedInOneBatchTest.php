<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// Rows an application records together are judged like the same rows recorded
// one after another: a call takes one result, and a second one is refused.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
});

/** A step of the application that pays `$to`. */
function batchStep(string $to, ?string $callId): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => $to], $callId), new ToolCall('c2', 'pay', ['to' => 'BOB'], $callId === null ? null : 'call_2')]);
}

function batchResult(string $id, string $to, string $output, ?string $callId): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, 'pay', ['to' => $to], $output, $callId)]);
}

function batchRows(): int
{
    return DB::table('harness_thread_messages')->count();
}

it('refuses rows recorded together that hold a second result for a call, and stores none of them', function (string $provider, string $format, ?string $callId, string $second, bool $between): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism.providers.openai.api_format', $format);
    $rows = [new UserMessage('go'), batchStep('ALICE', $callId), batchResult('c1', 'ALICE', 'FIRST', $callId),
        ...($between ? [new SystemMessage('A note.')] : [])];
    $last = batchResult('c1', 'ALICE', $second, $callId);

    expect(fn () => paySession()->thread()->record([...$rows, $last]))->toThrow(DuplicateToolCallId::class)
        ->and(batchRows())->toBe(0);

    // One after another it is the last row that is refused.
    foreach ($rows as $row) {
        paySession()->thread()->record([$row]);
    }
    expect(fn () => paySession()->thread()->record([$last]))->toThrow(DuplicateToolCallId::class)
        ->and(batchRows())->toBe(count($rows));

    // The result of the other call is taken, together with the step or not.
    paySession()->thread()->record([batchResult('c2', 'BOB', 'OTHER', $callId === null ? null : 'call_2')]);
    expect(batchRows())->toBe(count($rows) + 1)
        ->and($this->paid)->toBe([]);
})->with([
    'OpenAI Responses' => ['openai', 'responses', 'call_1'],
    'OpenAI chat completions' => ['openai', 'chat_completions', 'call_1'],
    'Anthropic' => ['anthropic', 'responses', null],
    'Gemini' => ['gemini', 'responses', null],
])->with(['the same output' => ['FIRST'], 'another output' => ['SECOND']])
    ->with(['one behind the other' => [false], 'a system message between them' => [true]]);

it('stores a step and one result for each of its calls together', function (string $provider, ?string $callId): void {
    config()->set('prism-harness.agent.provider', $provider);

    paySession()->thread()->record([new UserMessage('go'), batchStep('ALICE', $callId),
        batchResult('c1', 'ALICE', 'FIRST', $callId), batchResult('c2', 'BOB', 'OTHER', $callId === null ? null : 'call_2')]);

    expect(batchRows())->toBe(4);
})->with(['OpenAI' => ['openai', 'call_1'], 'Anthropic' => ['anthropic', null], 'Gemini' => ['gemini', null]]);

it('takes a result for each of two steps with one call id recorded together where results pair by the tool name, and no third', function (): void {
    config()->set('prism-harness.agent.provider', 'gemini');
    $rows = [new UserMessage('go'), batchStep('ALICE', null), batchResult('c1', 'ALICE', 'FIRST', null),
        batchStep('CAROL', null), batchResult('c1', 'CAROL', 'SECOND', null)];

    expect(fn () => paySession()->thread()->record([...$rows, batchResult('c1', 'CAROL', 'THIRD', null)]))->toThrow(DuplicateToolCallId::class)
        ->and(batchRows())->toBe(0);

    paySession()->thread()->record($rows);

    expect(batchRows())->toBe(5);
});
