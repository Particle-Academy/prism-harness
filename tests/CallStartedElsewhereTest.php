<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// Another worker can start an approved call, or store its result, after this
// run read the conversation. The call does not run here, nothing is stored for
// it, and nothing says it was not run. A step that holds two calls with one id
// ends without saying so of a call nobody was asked about. The tools count
// their own runs; the rest is read from the stored rows and the requests.

const ELSEWHERE_TEXT = 'Tool call has no stored result, it may have run';

function elsewhereSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function elsewhereRow(int $position, string $type, ?string $run, array $payload): void
{
    DB::table('harness_thread_messages')->insert(['thread_id' => elsewhereSession()->thread()->getKey(), 'position' => $position, 'type' => $type, 'run_id' => $run,
        'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
}

function elsewhereRows(): string
{
    return DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->implode("\n");
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'report']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'report']);
    $this->ran = [];
    $this->during = fn () => null;
    $test = $this;
    foreach (['pay', 'report'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name): string {
            $test->ran[] = $name;
            ($test->during)($name);

            return strtoupper($name);
        }));
    }
    $this->requests = [];
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode($request->body(), true);
        $items = count($test->requests) === 1
            ? array_map(fn (string $n, string $id): array => ['id' => 'fc_'.$id, 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_'.$id, 'name' => $n, 'arguments' => '{}'], ['pay', 'report'], ['1', '2'])
            : [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];
        $response = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $items[0]], ['type' => 'response.completed', 'response' => $response]];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

it('stores nothing for a call another worker started or answered, and never says it was not run', function (string $by, bool $stream): void {
    $pending = elsewhereSession()->send('go')->pendingApprovals();
    $other = $pending[1]->approvalId;
    $this->during = function (string $name) use ($by, $other): void {
        if ($name !== 'pay') {
            return;
        }
        $at = (int) DB::table('harness_thread_messages')->max('position') + 1;
        $by === 'started' ? elsewhereRow($at, 'tool_result', 'run_other', Thread::startedPayload('fc_2', 'report', $other, 2))
            : elsewhereRow($at, 'tool_result', 'run_other', ['tool_results' => [['tool_call_id' => 'fc_2', 'tool_name' => 'report', 'args' => [], 'result' => 'ELSEWHERE', 'tool_call_result_id' => 'call_2', 'artifacts' => []]], 'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2]]);
    };
    $both = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $pending);
    $stream ? iterator_to_array(elsewhereSession()->streamDecision($both), false) : elsewhereSession()->decide($both);

    $outputs = fn (array $body): array => array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');

    expect($this->ran)->toBe(['pay'])
        ->and($outputs($this->requests[1]))->toEqual(['call_1' => 'PAY', 'call_2' => ELSEWHERE_TEXT])
        ->and(elsewhereRows())->not->toContain('Not run')->not->toContain('it may have run');

    elsewhereSession()->send('next');

    expect($this->ran)->toBe(['pay'])
        ->and($outputs(end($this->requests)))->toEqual(['call_1' => 'PAY', 'call_2' => $by === 'started' ? ELSEWHERE_TEXT : 'ELSEWHERE']);
})->with(['started', 'answered'])->with(['decide()' => [false], 'streamDecision()' => [true]]);

it('does not say a call nobody was asked about was not run when its step holds two calls with one id', function (): void {
    $call = fn (string $name): array => ['id' => 'fc_1', 'name' => $name, 'arguments' => '{}', 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null];
    $this->requests = [[]];
    elsewhereRow(1, 'user', null, ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]);
    elsewhereRow(2, 'assistant', 'run_1', ['content' => '', 'tool_calls' => [$call('pay'), $call('lookup')], 'additional_content' => [],
        'tool_approval_requests' => [['approval_id' => 'apr_1', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]]]);
    elsewhereSession()->send('next');

    $ended = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode($payload, true)['tool_results'] ?? [] as $result) {
            $ended[$result['tool_name']][] = $result['result'];
        }
    }

    // One question for two calls with the same id: nobody can say which of them
    // was asked about, and the application may have run the other. So both read
    // what docs/recovering-threads.md says of a call that may have run: "Tool
    // call has no stored result, it may have run".
    expect($this->ran)->toBe([])
        ->and($ended)->toBe(['pay' => [ELSEWHERE_TEXT], 'lookup' => [ELSEWHERE_TEXT]]);
});
