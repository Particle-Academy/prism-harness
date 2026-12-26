<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// One step calls the same tool twice, and only one of the calls was asked
// about. When the tool is offered no more, the call that waits gets its result.

beforeEach(fn () => paySetUp($this));

it('ends the call that waits when its tool is offered no more, wherever it stands among the calls of that tool', function (array $order): void {
    $calls = ['c1' => new ToolCall('c1', 'pay', ['to' => 'ALICE'], 'call_1'), 'c2' => new ToolCall('c2', 'pay', ['to' => 'BOB'], 'call_2')];
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', array_map(fn (string $id): ToolCall => $calls[$id], $order), [], [new ToolApprovalRequest('apr_1', 'c1')])));
    $this->names = [];
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);

    paySession()->send('next');

    $results = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] as $result) {
            $results[$result['tool_call_id']][] = $result['result'];
        }
    }
    expect($results['c1'] ?? null)->toBe([Thread::NOT_OFFERED_RESULT])
        ->and($this->paid)->toBe([]);
})->with(['asked first' => [['c1', 'c2']], 'asked last' => [['c2', 'c1']]]);
