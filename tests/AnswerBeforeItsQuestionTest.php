<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// An answer stored before its question is no answer to it. A yes there counts
// for nothing, also not as one given already. A no there keeps the call from
// running. An id that only looks like the asked one names no question. A no
// that names no question counts for every question of the newest step.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
});

/** A question, and an answer with its id stored before it. `$asked` says which version stored the question. */
function beforeAsked(bool $early, string $asked): string
{
    [$alice] = payAsk();
    $step = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first(['id', 'position', 'payload']);
    $payload = json_decode((string) $step->payload, true);
    if ($asked === 'by an earlier version') {
        unset($payload['harness_records_starts']);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => $early, 'reason' => null]]]);
    $answer = DB::table('harness_thread_messages')->orderByDesc('position')->first(['id', 'position']);
    // The rows change places: the answer comes first.
    DB::table('harness_thread_messages')->where('id', $answer->id)->update(['position' => 1000]);
    DB::table('harness_thread_messages')->where('id', $step->id)->update(['position' => $answer->position, 'payload' => json_encode($payload)]);
    DB::table('harness_thread_messages')->where('id', $answer->id)->update(['position' => $step->position]);

    return $alice;
}

function beforeAnswer(string $way, string $id, bool $approved, ?string $reason = null): ?Throwable
{
    try {
        match ($way) {
            'approve()' => paySession()->approve($id, $approved, $reason),
            'decide()' => paySession()->decide([new ToolApprovalResponse($id, $approved, $reason)]),
            'streamDecision()' => iterator_to_array(paySession()->streamDecision([new ToolApprovalResponse($id, $approved, $reason)]), false),
        };
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

dataset('before ways', ['approve()', 'decide()', 'streamDecision()']);
dataset('before asked', ['by this version', 'by an earlier version']);

it('runs the call once when the person approves it after a yes stored before its question', function (string $asked, string $way): void {
    $alice = beforeAsked(true, $asked);

    expect(beforeAnswer($way, $alice, true))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payStored())->toBe([[$alice, true], [$alice, true]])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
})->with('before asked')->with('before ways');

it('does not run the call when the person denies it after a yes stored before its question, and the model reads the reason', function (string $asked, string $way): void {
    $alice = beforeAsked(true, $asked);

    expect(beforeAnswer($way, $alice, false, 'Not this one.'))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and(payTold($this)['call_1'])->toContain('Not this one.');

    paySession()->send('last');

    expect($this->paid)->toBe([]);
})->with('before asked')->with('before ways');

it('does not run the call when the person approves it after a no stored before its question', function (string $asked, string $way): void {
    $alice = beforeAsked(false, $asked);

    beforeAnswer($way, $alice, true);
    paySession()->send('last');

    expect($this->paid)->toBe([])
        ->and(payStored())->toBe([[$alice, false]]);
})->with('before asked')->with('before ways');

it('reads a question whose only yes was stored before it as one nobody answered', function (string $asked): void {
    $alice = beforeAsked(true, $asked);

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'No approval response provided'])
        ->and(beforeAnswer('decide()', $alice, true))->toBeInstanceOf(ApprovalNotPending::class)
        ->and($this->paid)->toBe([]);
})->with('before asked');

it('refuses a yes whose id only looks like the asked one, and the right one then counts', function (string $id, string $way): void {
    [$alice] = payAsk();

    $told = beforeAnswer($way, sprintf($id, $alice), true);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([sprintf($id, $alice) => 'not_waiting'])
        ->and(payStored())->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(beforeAnswer($way, $alice, true))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with(['a space behind' => ['%s '], 'a space before' => [' %s'], 'a line break behind' => ["%s\n"]])->with('before ways');

// Through the session such a no is stored, and every call that waits is stopped.
dataset('before other ids', ['a space behind' => ['%s '], 'a space before' => [' %s'], 'a line break behind' => ["%s\n"], 'another id' => ['apr_other']]);

it('stores a no whose id names no question while a call waits, and a yes after it runs nothing', function (string $id, string $way): void {
    [$alice] = payAsk();
    $no = str_replace('%s', $alice, $id);

    expect(beforeAnswer($way, $no, false, 'Not today.'))->toBeNull()
        ->and(payStored())->toBe([[$no, false]])
        ->and($this->paid)->toBe([]);

    beforeAnswer($way, $alice, true);
    paySession()->send('last');

    // "A denial whose id differs from that of a question only by spaces,
    // invisible characters or case is stored, and the calls do not run." The
    // model reads its reason. A denial under any other id gives it none.
    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => str_contains($id, '%s') ? 'Not today.' : 'Not approved: the stored answer was not a clear yes.']);
})->with('before other ids')->with('before ways');

it('runs nothing for a yes given together with a no whose id names no question', function (string $id, bool $first, string $way): void {
    [$alice] = payAsk();
    $answers = [[str_replace('%s', $alice, $id), false], [$alice, true]];

    payAnswer($way, $first ? $answers : array_reverse($answers));
    paySession()->send('last');

    // The same denial, here without a reason: given before the yes, the model
    // reads the usual text for a denied call. Given behind the yes, or under
    // any other id, it reads that there was no clear yes.
    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => $first && str_contains($id, '%s') ? 'User denied tool execution' : 'Not approved: the stored answer was not a clear yes.']);
})->with('before other ids')->with(['the no first' => [true], 'the yes first' => [false]])->with(['decide()', 'streamDecision()']);

it('does not run a call whose yes is stored when a no whose id names no question follows before the next turn', function (string $id, string $way): void {
    [$alice] = payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null]]]);

    beforeAnswer($way, str_replace('%s', $alice, $id), false);
    paySession()->send('next');

    expect($this->paid)->toBe([]);
})->with('before other ids')->with('before ways');

it('does not run the call when a no is stored under an id that only looks like the asked one', function (string $id): void {
    [$alice] = payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => sprintf($id, $alice), 'approved' => false, 'reason' => null]]]);

    expect(beforeAnswer('decide()', $alice, true))->toBeNull()
        ->and($this->paid)->toBe([]);
})->with(['a space behind' => ['%s '], 'a space before' => [' %s'], 'a line break behind' => ["%s\n"]]);

dataset('before blank ids', ['an empty id' => [''], 'spaces' => ['  '], 'U+200B' => ["\u{200B}"]]);

it('runs the call once when the person approves it after a yes stored without an id', function (string $id, string $way): void {
    [$alice] = payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $id, 'approved' => true, 'reason' => null]]]);

    expect(beforeAnswer($way, $alice, true))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payStored())->toBe([[$id, true], [$alice, true]]);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
})->with('before blank ids')->with('before ways');

it('runs no call of the step after a no without an id, also when the person then approves it', function (string $id, string $way): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();

    expect(beforeAnswer($way, $id, false, 'Not today.'))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and(payStored())->toBe([[$alice, false], [$bob, false]])
        ->and(payTold($this))->toBe(['call_1' => 'Not today.', 'call_2' => 'Not today.'])
        ->and(beforeAnswer($way, $alice, true))->toBeNull()
        ->and(payStored())->toBe([[$alice, false], [$bob, false]]);

    paySession()->send('last');

    expect($this->paid)->toBe([]);
})->with('before blank ids')->with('before ways');

it('runs no call of either step when each got a no without an id and then an approval', function (string $id, string $way): void {
    [$alice] = payAsk();
    beforeAnswer($way, $id, false);
    beforeAnswer($way, $alice, true);
    $this->names = [1 => 'BOB'];
    [$bob] = payAsk();

    expect(beforeAnswer($way, $id, false))->toBeNull()
        ->and(beforeAnswer($way, $bob, true))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and(payStored())->toBe([[$alice, false], [$bob, false]]);

    paySession()->send('last');

    expect($this->paid)->toBe([]);
})->with('before blank ids')->with('before ways');

it('stops the calls approved together with a no without an id, and each keeps a reason of its own', function (string $id, bool $first): void {
    $this->names = ['ALICE', 'BOB', 'CAROL'];
    [$alice, $bob, $carol] = payAsk();
    $blank = new ToolApprovalResponse($id, false, 'Not today.');
    $others = [new ToolApprovalResponse($alice, true), new ToolApprovalResponse($bob, false, 'Never Bob.')];
    paySession()->decide($first ? [$blank, ...$others] : [...$others, $blank]);

    expect($this->paid)->toBe([])
        ->and(payStored())->toBe([[$bob, false], [$alice, false], [$carol, false]])
        ->and(payTold($this))->toBe(['call_1' => 'Not today.', 'call_2' => 'Never Bob.', 'call_3' => 'Not today.']);
})->with('before blank ids')->with(['before them' => [true], 'after them' => [false]]);

it('refuses a yes without an id, and a no without an id when no question is open', function (string $id, string $way): void {
    [$alice] = payAsk();
    $yes = beforeAnswer($way, $id, true);

    expect($yes)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($yes->notRecorded)->toBe([$id => 'not_waiting'])
        ->and(payStored())->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(beforeAnswer($way, $alice, true))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);

    $late = beforeAnswer($way, $id, false);

    expect($late)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($late->notRecorded)->toBe([$id => 'not_waiting'])
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
})->with('before blank ids')->with('before ways');
