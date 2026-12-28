<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// On OpenAI's Responses format a call has an item id and a call id. A reply
// whose calls cannot each be named by their own id is refused whole: no call of it runs,
// nothing of it is stored, and the next turn works.

it('refuses a reply whose calls cannot each be named by their own id, runs none of it and stores nothing of it', function (string $turn, string $item, string $id, string $refusal): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $ran = 0;
    app(ToolRegistry::class)->register((new Tool)->as('lookup')->for('Look up.')->withStringParameter('q', 'Q')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'RAN';
    }));
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies, $item, $id) {
        $bodies[] = $body = json_decode((string) $request->body(), true);
        $call = fn (string $item, string $id): array => ['id' => $item, 'type' => 'function_call', 'status' => 'completed', 'call_id' => $id, 'name' => 'lookup', 'arguments' => '{"q":"a"}'];
        $output = count($bodies) === 1 ? [$call('fc_1', 'call_1'), $call($item, $id)]
            : [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}', 'annotations' => []]]]];
        $response = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]]];
        foreach ($output as $index => $item) {
            if ($item['type'] === 'message') {
                $events[] = ['type' => 'response.output_text.delta', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => '{"ok":true}'];
            } else {
                $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']];
                $events[] = ['type' => 'response.function_call_arguments.delta', 'item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']];
                $events[] = ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']];
            }
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }
        $events[] = ['type' => 'response.completed', 'response' => $response];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
    $session = function () {
        app()->forgetInstance(PrismHarness::class);

        return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    };
    $limited = RunContext::root('limited', new RunBudget(maxSteps: 6, maxCostUsd: 1.0, maxOutputTokensPerCall: 10), ['openai' => ['gpt-4o' => ['inputPerMTok' => 0, 'outputPerMTok' => 1, 'toolOverheadTokens' => 0]]]);
    $code = null;
    try {
        match ($turn) {
            'send' => $session()->send('go'),
            'send under a cost limit' => $session()->send('go', context: $limited),
            'sendStructured' => $session()->sendStructured('go', new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok'])),
            'stream' => iterator_to_array($session()->stream('go'), false),
            'streamSteps' => iterator_to_array($session()->streamSteps('go'), false),
        };
    } catch (Throwable $failure) {
        $code = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }
    $stored = DB::table('harness_thread_messages')->where('type', '!=', 'user')->pluck('payload')->all();

    // Streamed, a call with an empty call id ends the stream with an exception
    // of Prism's own, which has no code.
    $expected = $id === '' && in_array($turn, ['stream', 'streamSteps'], true) ? PrismException::class : $refusal;

    expect(['code' => $code, 'ran' => $ran, 'stored' => $stored, 'requests' => count($bodies)])
        ->toBe(['code' => $expected, 'ran' => 0, 'stored' => [], 'requests' => 1]);

    $session()->send('next');
    expect(json_encode(end($bodies)))->not->toContain('function_call');
})->with(['send', 'send under a cost limit', 'sendStructured', 'stream', 'streamSteps'])->with([
    'an empty call id' => ['fc_2', '', 'invalid_tool_call_id'],
    'the item id of the other call' => ['fc_1', 'call_2', 'duplicate_tool_call_id'],
]);
