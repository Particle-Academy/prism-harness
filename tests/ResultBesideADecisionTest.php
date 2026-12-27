<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// Known limit on the Responses format: a result for a call of an earlier step
// in one row with the decision about a later call that has the same id.

/** The turn's error code, or null. */
function besideDecisionTurn(string $prompt): ?string
{
    try {
        paySession()->send($prompt);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

it('refuses every turn until the thread is recovered when a result lies beside the decision about a later call with its id', function (string $id, ?string $key): void {
    paySetUp($this);
    $this->names = [];
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ANN'], 'call_1')], [Thread::HOST_ROW => true])));
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'BOB'], 'call_2')], [Thread::HOST_ROW => true], [new ToolApprovalRequest('apr_bob', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult($id, 'pay', ['to' => 'ANN'], 'FROM THE APP', $key)], [new ToolApprovalResponse('apr_bob', true)])));

    foreach (['next', 'again'] as $prompt) {
        expect(besideDecisionTurn($prompt))->toBe('unreplayable_stored_content')
            ->and($this->paid)->toBe([]);
    }

    Event::fake([ApprovalNotCarriedOut::class]);
    app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());
    // docs/recovering-threads.md, "Events": it is dispatched for each approved call without a result. By its id this row gives the call one.
    Event::assertNotDispatched(ApprovalNotCarriedOut::class);

    foreach (['next', 'again'] as $prompt) {
        expect(besideDecisionTurn($prompt))->toBeNull()
            ->and($this->paid)->toBe([]);
    }
})->with(['both ids' => ['fc_1', 'call_1'], 'the call id alone' => ['call_1', null], 'the call id twice' => ['call_1', 'call_1']]);
