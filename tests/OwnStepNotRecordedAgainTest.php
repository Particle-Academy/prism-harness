<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\SentHistory;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A stored call whose arguments cannot be read is sent back with none once it
// has a result. The step sent is still the conversation's own: it is stored
// once, whatever later turns do, and only a step the provider sends is judged
// as a new one.

const OWN_STEP_UNREADABLE = '{"amount": 5';

/** @param  list<array{string, string}>  $calls  each call's id and arguments; none for a closing text */
function ownStepReply(string $provider, bool $stream, array $calls): mixed
{
    if ($provider === 'anthropic') {
        $content = $calls === [] ? [['type' => 'text', 'text' => '{"ok":true}']] : array_map(
            fn (array $call): array => ['type' => 'tool_use', 'id' => $call[0], 'name' => 'transfer', 'input' => $call[1]], $calls);
        $stop = $calls === [] ? 'end_turn' : 'tool_use';
        $events = [['message_start', ['message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]]];
        foreach ($content as $index => $block) {
            $tool = $block['type'] === 'tool_use';
            $events[] = ['content_block_start', ['index' => $index, 'content_block' => $tool ? [...$block, 'input' => (object) []] : ['type' => 'text', 'text' => '']]];
            $events[] = ['content_block_delta', ['index' => $index, 'delta' => $tool
                ? ['type' => 'input_json_delta', 'partial_json' => $block['input']] : ['type' => 'text_delta', 'text' => $block['text']]]];
            $events[] = ['content_block_stop', ['index' => $index]];
        }
        $events[] = ['message_delta', ['delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]]];
        $events[] = ['message_stop', []];
        if ($stream) {
            return Http::response(implode('', array_map(fn (array $event): string => "event: {$event[0]}\ndata: ".json_encode(['type' => $event[0], ...$event[1]])."\n\n", $events)),
                200, ['Content-Type' => 'text/event-stream']);
        }

        return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => $content,
            'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    }
    if ($provider === 'openai responses') {
        $output = $calls === [] ? [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => '{"ok":true}', 'annotations' => []]]]]
            : array_map(fn (array $call): array => ['id' => 'fc_'.$call[0], 'type' => 'function_call', 'status' => 'completed',
                'call_id' => $call[0], 'name' => 'transfer', 'arguments' => $call[1]], $calls);
        $response = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (! $stream) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]]];
        foreach ($output as $index => $item) {
            if ($item['type'] === 'message') {
                $events[] = ['type' => 'response.output_text.delta', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => $item['content'][0]['text']];
                $events[] = ['type' => 'response.output_text.done', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'text' => $item['content'][0]['text']];
            } else {
                $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']];
                $events[] = ['type' => 'response.function_call_arguments.delta', 'item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']];
                $events[] = ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']];
            }
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }
        $events[] = ['type' => 'response.completed', 'response' => $response];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)),
            200, ['Content-Type' => 'text/event-stream']);
    }
    $tools = array_map(fn (int $index, array $call): array => ['index' => $index, 'id' => $call[0], 'type' => 'function',
        'function' => ['name' => 'transfer', 'arguments' => $call[1]]], array_keys($calls), $calls);
    $message = $calls === [] ? ['role' => 'assistant', 'content' => '{"ok":true}'] : ['role' => 'assistant', 'content' => null, 'tool_calls' => $tools];
    $finish = $calls === [] ? 'stop' : 'tool_calls';
    if (! $stream) {
        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    }
    $line = fn (array $choice): string => 'data: '.json_encode(['id' => 'c1', 'model' => 'gpt-4o', 'choices' => [$choice],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]])."\n\n";

    return Http::response($line(['index' => 0, 'delta' => $message, 'finish_reason' => null])
        .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => $finish])."data: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']);
}

function ownStepTurn(string $turn, string $prompt): ?string
{
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $tree = fn (): RunContext => RunContext::root('own-step', new RunBudget(maxSteps: 6));
    $rate = ['inputPerMTok' => 0, 'outputPerMTok' => 1, 'toolOverheadTokens' => 0];
    $limited = fn (): RunContext => RunContext::root('own-step', new RunBudget(maxSteps: 6, maxCostUsd: 1.0, maxOutputTokensPerCall: 10),
        ['openai' => ['gpt-4o' => $rate], 'anthropic' => ['claude-sonnet-5-5' => $rate]]);
    try {
        match ($turn) {
            'send' => $session->send($prompt),
            'send in a run tree' => $session->send($prompt, context: $tree()),
            'sendStructured' => $session->sendStructured($prompt, new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok'])),
            'stream' => iterator_to_array($session->stream($prompt), false),
            'stream in a run tree' => iterator_to_array($session->stream($prompt, context: $tree()), false),
            'send under a cost limit' => $session->send($prompt, context: $limited()),
            'stream under a cost limit' => iterator_to_array($session->stream($prompt, context: $limited()), false),
            'streamSteps' => iterator_to_array($session->streamSteps($prompt), false),
        };
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class.': '.$failure->getMessage();
    }

    return null;
}

/** @return list<string> the id of every call of every stored step, in order */
function ownStepStoredIds(): array
{
    return DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->pluck('payload')
        ->flatMap(fn (string $payload): array => array_column(json_decode($payload, true)['tool_calls'] ?? [], 'id'))->values()->all();
}

/** @return list<string> the id of every call of a request, in order */
function ownStepSentIds(array $body): array
{
    $ids = [];
    foreach ($body['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $ids[] = $item['call_id'];
        }
    }
    foreach ($body['messages'] ?? [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $ids[] = $call['id'];
        }
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $ids[] = $block['id'];
            }
        }
    }

    return $ids;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['transfer']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 6);
    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('transfer')->for('Transfer.')->withStringParameter('amount', 'Amount', false)
        ->using(function (string ...$amount) use (&$ran): string {
            $ran++;

            return 'sent';
        }));
    $this->replies = [];
    $this->requests = [];
    $replies = &$this->replies;
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$replies, &$requests) {
        $body = json_decode((string) $request->body(), true);
        $requests[] = $body;

        return ownStepReply(match (true) {
            str_contains($request->url(), 'anthropic') => 'anthropic',
            str_ends_with($request->url(), '/responses') => 'openai responses',
            default => 'openai',
        },
            ($body['stream'] ?? false) === true, array_shift($replies) ?? []);
    });
});

dataset('providers whose replies can hold unreadable arguments', [
    'OpenAI chat completions' => ['openai', 'gpt-4o'],
    'Anthropic' => ['anthropic', 'claude-sonnet-5-5'],
]);

dataset('ways a later turn is run', ['send', 'send in a run tree', 'send under a cost limit', 'sendStructured', 'stream', 'stream in a run tree',
    'stream under a cost limit', 'streamSteps']);

it('stores a step once when its unreadable call is sent back on later turns, and each later turn works', function (string $provider, string $model, string $turn): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    // A streamed reply hands the arguments over as the text it was given.
    $this->replies = [[['call_1', OWN_STEP_UNREADABLE]], []];
    expect(ownStepTurn('streamSteps', 'one'))->toBeNull();

    foreach (['two', 'three', 'four'] as $prompt) {
        expect(ownStepTurn($turn, $prompt))->toBeNull()
            ->and(ownStepSentIds(end($this->requests)))->toBe(['call_1']);
    }

    expect($this->ran)->toBe(0)
        ->and(ownStepStoredIds())->toBe(['call_1'])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('type')->all())
        ->toBe(['user', 'assistant', 'tool_result', 'assistant', 'user', 'assistant', 'user', 'assistant', 'user', 'assistant']);
})->with('providers whose replies can hold unreadable arguments')->with('ways a later turn is run');

it('stores each step of one run once when an unreadable call and its result are followed by further steps, and the next turn works', function (string $provider, string $model, string $turn): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    $this->replies = [[['call_1', OWN_STEP_UNREADABLE]], [['call_2', '{"amount":"7"}']], [['call_3', '{"amount":"8"}']], []];

    expect(ownStepTurn($turn, 'one'))->toBeNull()
        ->and($this->ran)->toBe(2)
        ->and(ownStepStoredIds())->toBe(['call_1', 'call_2', 'call_3'])
        ->and(ownStepTurn($turn, 'two'))->toBeNull()
        ->and(ownStepSentIds(end($this->requests)))->toBe(['call_1', 'call_2', 'call_3'])
        ->and(ownStepStoredIds())->toBe(['call_1', 'call_2', 'call_3'])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('type')->all())
        ->toBe(['user', 'assistant', 'tool_result', 'assistant', 'tool_result', 'assistant', 'tool_result', 'assistant', 'user', 'assistant']);
})->with('providers whose replies can hold unreadable arguments')
    // A structured turn on chat completions runs no tools.
    ->with(['send', 'send in a run tree', 'send under a cost limit', 'stream', 'stream in a run tree', 'stream under a cost limit', 'streamSteps']);

it('refuses a step the provider sends again with the same unreadable call, stores nothing of it, and the next turn works', function (string $provider, string $model, string $turn): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    $this->replies = [[['call_1', OWN_STEP_UNREADABLE]], [], [['call_1', OWN_STEP_UNREADABLE]]];
    expect(ownStepTurn('streamSteps', 'one'))->toBeNull();
    $stored = DB::table('harness_thread_messages')->orderBy('position')->get()->all();

    expect(ownStepTurn($turn, 'two'))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(0)
        ->and(ownStepStoredIds())->toBe(['call_1'])
        ->and(array_slice(DB::table('harness_thread_messages')->orderBy('position')->get()->all(), 0, count($stored)))->toEqual($stored);

    $this->replies = [];
    expect(ownStepTurn('send', 'three'))->toBeNull()
        ->and(ownStepStoredIds())->toBe(['call_1']);
})->with('providers whose replies can hold unreadable arguments')->with(['send', 'stream', 'streamSteps']);

it('is handed back by the installed core the same messages it was given', function (): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $this->replies = [[['call_1', OWN_STEP_UNREADABLE]], []];
    expect(ownStepTurn('streamSteps', 'one'))->toBeNull();
    $thread = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->thread();

    $given = SentHistory::of(iterator_to_array($thread->messages(), false));
    $returned = Prism::text()->using('openai', 'gpt-4o')->withMessages($given)->toRequest()->messages();

    // The same objects, not equal ones: a run tells its own messages by them.
    expect(array_map(spl_object_id(...), $returned))->toBe(array_map(spl_object_id(...), $given))
        ->and($given)->toHaveCount(4);
});

it('continues a conversation 0.26.11 stored copies of such a step in, and sends the step once', function (string $provider, string $model, string $format, string $turn): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism.providers.openai.api_format', $format);
    $rows = json_decode((string) file_get_contents(__DIR__.'/Fixtures/own-step-copies/'.($provider === 'openai' ? 'openai-'.$format : $provider).'.json'), true, flags: JSON_THROW_ON_ERROR);
    $thread = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->thread();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }
    // As that release left it: the step and two copies of it.
    expect(ownStepStoredIds())->toHaveCount(3)
        ->and(array_unique(ownStepStoredIds()))->toHaveCount(1);

    foreach (['four', 'five'] as $prompt) {
        expect(ownStepTurn($turn, $prompt))->toBeNull()
            ->and(ownStepSentIds(end($this->requests)))->toBe(['call_1']);
    }

    // The rows it wrote are as they were, and no further copy is stored.
    $kept = DB::table('harness_thread_messages')->orderBy('position')->limit(count($rows))->get(['position', 'type', 'run_id', 'payload'])
        ->map(fn (object $row): array => (array) $row)->all();
    expect($kept)->toBe($rows)
        ->and(ownStepStoredIds())->toHaveCount(3)
        ->and($this->ran)->toBe(0);
})->with([
    'OpenAI chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'OpenAI Responses' => ['openai', 'gpt-4o', 'responses'],
    'Anthropic' => ['anthropic', 'claude-sonnet-5-5', 'responses'],
])->with(['send', 'sendStructured']);
