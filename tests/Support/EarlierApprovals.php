<?php

declare(strict_types=1);

/** The approval of the call that pays ALICE, in the row 0.26.11 stored for decide(). */
function approvedByEarlierVersion(string $id): void
{
    payStore('tool_result', [
        'tool_results' => [],
        'tool_approval_responses' => [['approval_id' => $id, 'approved' => true, 'reason' => null]],
    ], 'run_f1bc9b8d8f0bc5f190de8af7');
}
