<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/ResultsByName.php';

// 0.26.11 stored a result of the application under an id no call has. It does
// not count for the call that waits. The call runs only when a person
// approves it in this version.

it('runs the call of an earlier chat only when it is approved now', function (bool $earlier, bool $now, array $paid): void {
    byNameSetUp($this, 'gemini');
    $rows = json_decode((string) file_get_contents(__DIR__.'/Fixtures/call-outcomes/v0.26.11.json'), true, flags: JSON_THROW_ON_ERROR)['gemini, asked, yes, result under another id'];
    expect($rows)->toHaveCount(4)->and($rows[2]['payload'])->toContain('"approved":true')->and($rows[3]['payload'])->toContain('elsewhere_1');
    if (! $earlier) {
        unset($rows[2]);
    }
    $thread = paySession()->thread()->getKey();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }
    if ($now) {
        byNameApprove(byNameAsked()[1]);
    }

    paySession()->send('next');
    paySession()->send('again');

    expect($this->paid)->toBe($paid);
})->with([
    'approved before and now' => [true, true, ['ALICE']],
    'approved before' => [true, false, []],
    'approved now' => [false, true, ['ALICE']],
    'never approved' => [false, false, []],
]);
