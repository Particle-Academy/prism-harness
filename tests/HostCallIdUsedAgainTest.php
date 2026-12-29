<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/HostCalls.php';

// A call the application recorded without a call id runs. Meanwhile the
// application stores a later call with the same own id and a call id. The
// harness stores which step a result is of, so the first call keeps its
// result, and the later one runs only on an approval of its own.

beforeEach(fn () => paySetUp($this));

it('sends the result with its call when a later call with the same id was stored meanwhile', function (string $format): void {
    hostCallStep($this, ['ALICE'], false);
    $this->during = static fn () => paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_1', 'pay', ['to' => 'CAROL'], 'call_2')])]);
    payAnswer('decide()', [['apr_1', true]]);
    if ($format !== 'OpenAI Responses') {
        hostCallSentOn($this, $format);
    }

    // Where results pair by the call's own id, the later step is left out.
    expect(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toEqualCanonicalizing([['fc_1', 'PAID ALICE'], ...($format === 'OpenAI Responses' ? [['call_2', HOST_CALL_OPEN]] : [])])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(hostCallNext())->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with(['OpenAI Responses', 'OpenAI chat completions', 'Anthropic']);

// The run ends before its reply: a reply stored behind the later step would
// close that step's question.
it('runs a later call of another tool with the same id only on its own approval, and once', function (string $answer): void {
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'refund']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'refund']);
    $refunded = [];
    app(ToolRegistry::class)->register((new Tool)->as('refund')->for('Refund.')->withStringParameter('to', 'Who')->using(function (string $to) use (&$refunded): string {
        $refunded[] = $to;

        return "REFUNDED {$to}";
    }));
    hostCallStep($this, ['ALICE', 'BOB'], false);
    $run = RunContext::root('ended', new RunBudget(6, null, null, 10));
    $this->during = static function () use ($run): void {
        paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_1', 'refund', ['to' => 'CAROL'], 'call_3')], [], [new ToolApprovalRequest('apr_3', 'fc_1')])]);
        $run->ledger->cancel();
    };
    $told = null;
    try {
        paySession()->decide([new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)], $run);
    } catch (Throwable $failure) {
        $told = $failure;
    }
    expect($told)->toBeInstanceOf(RunNotPermitted::class)
        ->and($this->paid)->toBe(['ALICE'])
        ->and($refunded)->toBe([]);

    match ($answer) {
        'approved' => paySession()->decide([new ToolApprovalResponse('apr_3', true)]),
        'denied' => paySession()->decide([new ToolApprovalResponse('apr_3', false, 'Stop.')]),
        'no answer' => paySession()->send('next'),
    };
    $runs = $answer === 'approved' ? ['CAROL'] : [];
    $read = fn (): array => array_column(hostCallRead($this), 1, 0);

    expect($refunded)->toBe($runs)
        ->and($read()['fc_1'])->toBe('PAID ALICE');
    // Without an answer only this is asked: the call does not run.
    if ($answer !== 'no answer') {
        expect($read()['call_3'])->toBe($answer === 'approved' ? 'REFUNDED CAROL' : 'Stop.');
    }

    expect(hostCallNext())->toBeNull()
        ->and($read()['fc_1'])->toBe('PAID ALICE')
        ->and($refunded)->toBe($runs)
        ->and($this->paid)->toBe(['ALICE']);
})->with(['approved', 'denied', 'no answer']);

/** Every later request goes to Gemini, which pairs a result with its call by the tool's name, and is answered with a text. */
function idUsedAgainOnGemini(object $test): void
{
    config()->set('prism.providers.gemini.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'gemini');
    config()->set('prism-harness.agent.model', 'gemini-3-pro');
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = json_decode((string) $request->body(), true);

        return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
}

/** @return list<array{0: string, 1: string}> the calls and results of the last request to Gemini, in order: a call with its payee, a result with its text */
function idUsedAgainReadOnGemini(object $test): array
{
    $read = [];
    foreach (array_merge(...array_column(end($test->requests)['contents'], 'parts')) as $part) {
        if (isset($part['functionCall'])) {
            $read[] = ['call', $part['functionCall']['args']['to']];
        } elseif (isset($part['functionResponse'])) {
            $read[] = ['result', json_decode($part['functionResponse']['response']['content'], true)];
        }
    }

    return $read;
}

// One call, one result: in every request each call has one result at most,
// and the stored output is sent once, with the call that gave it.
it('sends one result for each call when a later step uses the id again', function (?string $callId, string $tool, string $to, string $format, bool $recoveredFirst): void {
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'refund']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'refund']);
    $refunded = [];
    app(ToolRegistry::class)->register((new Tool)->as('refund')->for('Refund.')->withStringParameter('to', 'Who')->using(function (string $to) use (&$refunded): string {
        $refunded[] = $to;

        return "REFUNDED {$to}";
    }));
    $this->names = [];
    if ($format === 'Gemini from the start') {
        idUsedAgainOnGemini($this);
    }
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Payments.', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], $callId)], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
    $this->during = static fn () => paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_1', $tool, ['to' => $to], 'call_2')])]);
    payAnswer('decide()', [['apr_1', true]]);

    expect($this->paid)->toBe(['ALICE'])
        ->and(substr_count((string) json_encode(end($this->requests)), 'PAID ALICE'))->toBeLessThanOrEqual(1);

    match ($format) {
        'OpenAI chat completions', 'Anthropic' => hostCallSentOn($this, $format),
        'Gemini' => idUsedAgainOnGemini($this),
        default => null,
    };
    // Where results pair by the call's own id, the later step is left out:
    // a turn does so when it starts, or recovery before it. Elsewhere
    // recovery finds nothing to do.
    $leavesOut = in_array($format, ['OpenAI chat completions', 'Anthropic'], true);
    $recover = static fn (): array => app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());
    if ($recoveredFirst) {
        expect($recover())->toHaveCount($leavesOut ? 1 : 0);
    }
    foreach (['before', 'after'] as $recovery) {
        if ($recovery === 'after') {
            expect($recover())->toBe([]);
        }
        expect(hostCallNext())->toBeNull();
        if (str_starts_with($format, 'Gemini')) {
            expect(idUsedAgainReadOnGemini($this))->toBe([['call', 'ALICE'], ['result', 'PAID ALICE'], ['call', $to], ['result', HOST_CALL_OPEN]]);
        } else {
            expect(hostCallRead($this))->toEqualCanonicalizing([['fc_1', 'PAID ALICE'], ...($leavesOut ? [] : [['call_2', HOST_CALL_OPEN]])]);
        }
        expect($this->paid)->toBe(['ALICE'])
            ->and($refunded)->toBe([]);
    }
})->with(['no call id' => [null], 'its own id as call id' => ['fc_1']])
    ->with(['the same tool' => ['pay', 'CAROL'], 'the same tool and arguments' => ['pay', 'ALICE'], 'another tool' => ['refund', 'CAROL']])
    ->with(['OpenAI Responses', 'OpenAI chat completions', 'Anthropic', 'Gemini', 'Gemini from the start'])
    ->with(['recovered first' => [true], 'sent first' => [false]]);

// A known limit, not what a reader would want. The README says: "On Gemini,
// Vertex and Ollama, record it before a later step holds a call with the same
// id." Here the application records the first call's result only after that
// step. The harness cannot tell whose result it is: without a call id it is
// read as the later call's, and with the first call's id as call id nothing
// says what either call gave, and the later call has two results. No call runs.
it('does not run the later call when the first call\'s result is recorded only after it', function (?string $resultId, array $atLaterCall): void {
    idUsedAgainOnGemini($this);
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Payments.', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'])])]);
    paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_1', 'pay', ['to' => 'CAROL'], 'call_2')], [], [new ToolApprovalRequest('apr_2', 'fc_1')])]);
    paySession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse('apr_2', true)]));
    paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'PAID ALICE', $resultId)])]);

    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(idUsedAgainReadOnGemini($this))->toBe([['call', 'ALICE'], ['result', HOST_CALL_OPEN], ['call', 'CAROL'], ...$atLaterCall])
            ->and($this->paid)->toBe([]);
    }
})->with([
    'without a call id' => [null, [['result', 'PAID ALICE']]],
    'with the first call\'s id as call id' => ['fc_1', [['result', 'Tool call was interrupted, it may have run'], ['result', 'Tool call was interrupted, it may have run']]],
]);
