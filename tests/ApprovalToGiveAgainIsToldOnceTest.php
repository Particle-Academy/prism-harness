<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// An approval that has to be given again does not run its call. The
// application is told once for each call, whatever it sends afterwards.

const AGAIN_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(function (): void {
    paySetUp($this);
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->sessionKey, $event->approvalId, $event->toolCallId, $event->result];
    });
});

/**
 * Two questions and a yes to each, as `$by` leaves them. @return list<string> the approval ids
 */
function againStored(object $test, string $by): array
{
    if ($by === 'an application with record()') {
        $test->names = [];
        paySession()->thread()->record([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'BOB'], 'call_2')], [],
                [new ToolApprovalRequest('apr_1', 'fc_1'), new ToolApprovalRequest('apr_2', 'fc_2')]),
            new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)]),
        ]);

        return ['apr_1', 'apr_2'];
    }
    $ids = payAsk();
    foreach (DB::table('harness_thread_messages')->get(['id', 'payload']) as $row) {
        $payload = json_decode((string) $row->payload, true);
        unset($payload['harness_records_starts']);
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $ids)]);

    return $ids;
}

function againTurn(string $turn, string $prompt): void
{
    $turn === 'stream()' ? iterator_to_array(paySession()->stream($prompt), false) : paySession()->send($prompt);
}

dataset('again by', ['an earlier version', 'an application with record()']);
dataset('again turns', ['send()', 'stream()']);

it('tells the application once of each call whose approval has to be given again', function (string $by, string $turn, string $prompt): void {
    $ids = againStored($this, $by);
    $key = paySession()->key();
    $once = [[$key, $ids[0], 'fc_1', AGAIN_MAY_HAVE_RUN], [$key, $ids[1], 'fc_2', AGAIN_MAY_HAVE_RUN]];

    againTurn($turn, $prompt);

    expect($this->told)->toBe($once)
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => AGAIN_MAY_HAVE_RUN, 'call_2' => AGAIN_MAY_HAVE_RUN]);

    againTurn($turn, $prompt);
    againTurn($turn, 'Go on.');

    expect($this->told)->toBe($once)
        ->and($this->paid)->toBe([]);
})->with('again by')->with('again turns')->with(['a new message' => ['next'], 'no message' => ['']]);

it('tells the application when a message stood behind the approval already', function (string $by, string $turn): void {
    $ids = againStored($this, $by);
    payStore('user', ['content' => 'A note.', 'additional_content' => []]);

    againTurn($turn, 'next');
    againTurn($turn, 'Go on.');

    expect(array_column($this->told, 1))->toBe($ids)
        ->and($this->paid)->toBe([]);
})->with('again by')->with('again turns');

it('does not tell of a call that runs because its approval was given again', function (string $by, string $way): void {
    $ids = againStored($this, $by);

    expect(payAnswer($way, [[$ids[0], true], [$ids[1], true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'BOB']);

    paySession()->send('Go on.');

    expect($this->told)->toBe([])
        ->and($this->paid)->toBe(['ALICE', 'BOB']);
})->with('again by')->with(['decide()', 'streamDecision()']);

it('refuses such an approval given again after the next message, and runs nothing', function (string $by, string $way): void {
    $ids = againStored($this, $by);
    paySession()->send('next');
    $stored = DB::table('harness_thread_messages')->count();

    $refused = payAnswer($way, [[$ids[0], true], [$ids[1], true]]);

    expect($refused)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($this->paid)->toBe([])
        ->and(DB::table('harness_thread_messages')->count())->toBe($stored);

    paySession()->send('Go on.');

    expect($this->paid)->toBe([]);
})->with('again by')->with(['decide()', 'streamDecision()']);

it('does not tell of a call that runs, or of one that waits for its answer', function (string $form): void {
    if ($form === 'the harness asked, the application stored the yes') {
        $ids = payAsk();
        paySession()->thread()->record([new ToolResultMessage(toolApprovalResponses: array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids))]);
        paySession()->send('');
    } elseif ($form === 'the harness asked, the yes came through the session') {
        payAnswer('decide()', array_map(static fn (string $id): array => [$id, true], payAsk()));
    } else {
        payAsk();
        paySession()->send('next');
    }

    expect($this->paid)->toBe($form === 'nobody answered' ? [] : ['ALICE', 'BOB'])
        ->and($this->told)->toBe([]);
})->with(['the harness asked, the application stored the yes', 'the harness asked, the yes came through the session', 'nobody answered']);
