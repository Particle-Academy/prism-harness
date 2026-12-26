<?php

declare(strict_types=1);

require_once __DIR__.'/Support/AskedPayments.php';

// A name that is a whole number would give the value to a tool by its
// position, so such a call reaches no tool, a person's yes included.

it('reports an approved call with a number for an argument name as refused, and not as started', function (): void {
    paySetUp($this);
    $this->names = [];
    payStore('user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', ['content' => '', 'additional_content' => [], 'harness_tool_names' => ['pay'],
        'tool_calls' => [['id' => 'fc_1', 'name' => 'pay', 'arguments' => '{"7":"BOB"}', 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null]],
        'tool_approval_requests' => [['approval_id' => 'apr_1', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]]]);

    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'Tool call arguments for tool pay are not a JSON object']);

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(2)
        ->and(payTold($this))->toBe(['call_1' => 'Tool call arguments for tool pay are not a JSON object'])
        ->and(json_encode($this->requests))->not->toContain('may have run');
});
