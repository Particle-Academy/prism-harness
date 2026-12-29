<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;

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

it('runs each other call of a turn with such a call once, stores the step once and goes on', function (string $way, ?int $seconds): void {
    // The first answer of the model calls a tool that takes no approval.
    $look = $way === 'decide()' && $seconds === null;
    Http::fake(function () use (&$look) {
        if (! $look) {
            return null;
        }
        $look = false;

        return Http::response(['id' => 'resp_9', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'fc_9', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_9', 'name' => 'look', 'arguments' => '{}']],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
    $looks = $look ? ['call_9' => 'SEEN'] : [];
    paySetUp($this);
    $this->names = [];
    $this->looked = 0;
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->using(function (): string {
        $this->looked++;

        return 'SEEN';
    }));
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'look']);
    config()->set('prism-harness.agent.max_seconds', $seconds);
    payStore('user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', ['content' => '', 'additional_content' => [], 'harness_tool_names' => ['pay', 'look'],
        'tool_calls' => array_map(static fn (int $n, string $arguments): array => ['id' => 'fc_'.$n, 'name' => 'pay', 'arguments' => $arguments, 'result_id' => 'call_'.$n, 'reasoning_id' => null, 'reasoning_summary' => null], [1, 2], ['{"7":"BOB"}', '{"to":"CAROL"}']),
        'tool_approval_requests' => [['approval_id' => 'apr_1', 'tool_call_id' => 'fc_1', 'arguments_format' => 1], ['approval_id' => 'apr_2', 'tool_call_id' => 'fc_2', 'arguments_format' => 1]]]);
    $told = ['call_1' => 'Tool call arguments for tool pay are not a JSON object', 'call_2' => 'PAID CAROL', ...$looks];

    expect(payAnswer($way, [['apr_1', true], ['apr_2', true]]))->toBeNull()
        ->and($this->paid)->toBe(['CAROL'])
        ->and($this->looked)->toBe(count($looks))
        ->and(payTold($this))->toBe($told);

    paySession()->send('next');

    expect($this->paid)->toBe(['CAROL'])
        ->and($this->looked)->toBe(count($looks))
        ->and(payTold($this))->toBe($told)
        ->and(DB::table('harness_thread_messages')->where('type', 'assistant')->pluck('payload')->filter(static fn (string $payload): bool => str_contains($payload, '"fc_1"'))->all())->toHaveCount(1);
})->with([['decide()', null], ['decide()', 60], ['streamDecision()', null]]);

it('runs each good call beside such a call once, whatever their order', function (array $arguments, array $paid, array $told, string $way): void {
    paySetUp($this);
    $this->names = [];
    $numbers = range(1, count($arguments));
    payStore('user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', ['content' => '', 'additional_content' => [], 'harness_tool_names' => ['pay'], 'harness_records_starts' => true,
        'tool_calls' => array_map(static fn (int $n, string $one): array => ['id' => 'fc_'.$n, 'name' => 'pay', 'arguments' => $one, 'result_id' => 'call_'.$n, 'reasoning_id' => null, 'reasoning_summary' => null], $numbers, $arguments),
        'tool_approval_requests' => array_map(static fn (int $n): array => ['approval_id' => 'apr_'.$n, 'tool_call_id' => 'fc_'.$n, 'arguments_format' => 1], $numbers)]);
    $yes = array_map(static fn (int $n): array => ['apr_'.$n, true], $numbers);

    if ($way === 'a new message') {
        // Stored while another request holds the session, and run by the next one.
        expect(payWhileHeld(static fn (): ?Throwable => payAnswer('decide()', $yes)))->toBeInstanceOf(SessionLocked::class)
            ->and($this->paid)->toBe([]);
        paySession()->send('next');
    } else {
        expect(payAnswer('decide()', $yes))->toBeNull();
    }

    expect($this->paid)->toBe($paid)
        ->and($this->requests)->toHaveCount(1)
        ->and(payTold($this))->toEqual($told);

    paySession()->send('again');

    expect($this->paid)->toBe($paid)
        ->and($this->requests)->toHaveCount(2)
        ->and(payTold($this))->toEqual($told);
})->with([
    'such a call first' => [
        ['{"7":"BOB"}', '{"to":"CAROL"}'], ['CAROL'],
        ['call_1' => 'Tool call arguments for tool pay are not a JSON object', 'call_2' => 'PAID CAROL'],
    ],
    'such a call between two good ones' => [
        ['{"to":"ALICE"}', '{"7":"BOB"}', '{"to":"CAROL"}'], ['ALICE', 'CAROL'],
        ['call_1' => 'PAID ALICE', 'call_2' => 'Tool call arguments for tool pay are not a JSON object', 'call_3' => 'PAID CAROL'],
    ],
])->with(['decide()', 'a new message']);
