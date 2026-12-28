<?php

declare(strict_types=1);

require_once __DIR__.'/Support/ResultsByName.php';

// Two results for one approved call are refused and none is stored. The
// application can still record the one that is right, and the call does not
// run beside it.

it('does not run an approved call whose one result is recorded after two were refused', function (string $provider): void {
    byNameSetUp($this, $provider);
    $this->asks = true;
    paySession()->send('go');
    [$call, $approval] = byNameAsked();
    byNameApprove($approval);

    expect(byNameRecord(['elsewhere_1', 'FIRST'], ['elsewhere_2', 'SECOND']))->toBe('unresolved_tool_result')
        ->and(byNameRecord([$call, 'FROM THE APP']))->toBeNull();

    paySession()->send('next');

    expect($this->paid)->toBe([]);
    preg_match_all('/FIRST|SECOND|FROM THE APP|PAID|may have run/', (string) json_encode(end($this->requests)), $told);
    expect($told[0])->toBe(['FROM THE APP']);
})->with(['gemini', 'vertex', 'ollama']);
