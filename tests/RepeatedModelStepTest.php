<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A model step that repeats an earlier step's text, call id, name and result
// id is a step of its own: it is stored, and sent in every later request
// with its own answer, whatever the earlier step's arguments were.

const REPEAT_STEP_EARLIER = ['refused' => '{"city":', 'usable' => '{"city":"Paris"}'];

beforeEach(function (): void {
    Http::preventStrayRequests();
    foreach (['anthropic', 'mistral', 'openai'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    }
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat', ['tools' => ['weather'], 'max_steps' => 10]);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City', false)
        ->using(function (string ...$city) use (&$ran): string {
            $ran[] = $city === [] ? 'none' : implode(',', $city);

            return 'Sunny';
        }));
});

function repeatStepSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The host's earlier step: the call, then its answer. */
function repeatStepEarlier(Session $session, string $arguments, string $id = 'call_h', ?string $resultId = null): void
{
    $session->thread()->record([
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall($id, 'weather', $arguments, $resultId)]),
        new ToolResultMessage([new ToolResult($id, 'weather', [], 'Earlier answer', $resultId)]),
    ]);
}

/** A provider reply: the step repeating the earlier one, or text. */
function repeatStepReply(string $provider, ?string $arguments, int $n): array
{
    if ($provider === 'anthropic') {
        $content = $arguments === null ? [['type' => 'text', 'text' => 'Done.']]
            : [['type' => 'tool_use', 'id' => 'call_h', 'name' => 'weather', 'input' => json_decode($arguments, true) ?? $arguments]];

        return ['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
            'stop_reason' => $arguments === null ? 'end_turn' : 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }
    if ($provider === 'openai responses') {
        $output = $arguments === null
            ? [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]
            : [['id' => 'fc_h', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => 'call_h', 'name' => 'weather']];

        return ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
    }
    $message = $arguments === null ? ['role' => 'assistant', 'content' => 'Done.']
        : ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_h', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => $arguments]]]];

    return ['id' => 'c'.$n, 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $arguments === null ? 'stop' : 'tool_calls']],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

/**
 * How many calls one request carries, once it is shown that it carries each
 * call once: every call id once, each call answered exactly once after it,
 * no answer naming a call the request does not carry, and the earlier
 * step's answer sent exactly once.
 */
function repeatStepCallsSent(array $body): int
{
    $events = [];
    foreach ($body['input'] ?? [] as $item) {
        match ($item['type'] ?? null) {
            'function_call' => $events[] = ['call', $item['call_id'], null],
            'function_call_output' => $events[] = ['answer', $item['call_id'], (string) $item['output']],
            default => null,
        };
    }
    foreach ($body['messages'] ?? [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $events[] = ['call', $call['id'], null];
        }
        if (($message['role'] ?? null) === 'tool') {
            $events[] = ['answer', $message['tool_call_id'], (string) $message['content']];
        }
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            match ($block['type'] ?? null) {
                'tool_use' => $events[] = ['call', $block['id'], null],
                'tool_result' => $events[] = ['answer', $block['tool_use_id'], is_string($block['content']) ? $block['content'] : json_encode($block['content'])],
                default => null,
            };
        }
    }

    $calls = [];
    $answers = [];
    foreach ($events as $at => [$kind, $id, $text]) {
        if ($kind === 'call') {
            $calls[] = $id;

            continue;
        }
        $answers[] = $text;
        // An answer follows its own call.
        $callAt = null;
        foreach ($events as $earlier => $event) {
            if ($event[0] === 'call' && $event[1] === $id) {
                $callAt = $earlier;
            }
        }
        expect($callAt)->not->toBeNull()->and($callAt)->toBeLessThan($at);
    }
    // Every call id once in the request.
    expect($calls)->toBe(array_values(array_unique($calls)));
    // Each call answered exactly once.
    foreach ($calls as $id) {
        expect(array_values(array_filter($events, fn (array $event): bool => $event[0] === 'answer' && $event[1] === $id)))->toHaveCount(1);
    }
    expect($answers)->toHaveCount(count($calls))
        // The earlier step's answer is sent once, never dropped.
        ->and(array_values(array_filter($answers, fn (?string $text): bool => $text === 'Earlier answer')))->toHaveCount(1);

    return count($calls);
}

function repeatStepStoredSteps(Session $session, string $id = 'call_h'): int
{
    return $session->thread()->storedMessages()->where('type', 'assistant')->get()
        ->filter(fn ($row): bool => in_array($id, array_column($row->payload['tool_calls'] ?? [], 'id'), true))->count();
}

foreach (REPEAT_STEP_EARLIER as $earlier => $arguments) {
    it("stores and sends a streamed model step that repeats an earlier step whose arguments were {$earlier}", function () use ($arguments): void {
        $bodies = [];
        $line = fn (array $choice): string => 'data: '.json_encode(['id' => 'c1', 'model' => 'gpt-4o', 'choices' => [$choice]])."\n\n";
        $chat = fn (string $text): array => ['id' => 'c2', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
        $streams = [
            $line(['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => 'call_h', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{}']]]], 'finish_reason' => null])
                .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => 'tool_calls'])."data: [DONE]\n\n",
            $line(['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => null])
                .$line(['index' => 0, 'delta' => (object) [], 'finish_reason' => 'stop'])."data: [DONE]\n\n",
        ];
        Http::fake(function (Request $request) use (&$bodies, $streams, $chat) {
            $bodies[] = json_decode((string) $request->body(), true);
            $n = count($bodies);

            return $n <= 2
                ? Http::response($streams[$n - 1], 200, ['Content-Type' => 'text/event-stream'])
                : Http::response($chat('later'));
        });

        $session = repeatStepSession();
        repeatStepEarlier($session, $arguments);
        iterator_to_array($session->streamSteps('Again?'), false);
        $session->send('And now?');

        // The repeated call ran once, as a call of its own.
        expect($this->ran)->toBe(['none'])
            // Stored: the earlier step and the repeat.
            ->and(repeatStepStoredSteps($session))->toBe(2)
            // Sent in the requests after it, each once with its own answer: the earlier step's call and the repeat's.
            ->and(array_map(repeatStepCallsSent(...), $bodies))->toBe([1, 2, 2]);
    });
}

const REPEAT_STEP_PROVIDERS = [
    'anthropic' => ['anthropic', 'claude-sonnet-5-5', null],
    'openai responses' => ['openai', 'gpt-4o', 'responses'],
    'openai chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'mistral' => ['mistral', 'mistral-large-latest', null],
];

foreach (REPEAT_STEP_PROVIDERS as $label => [$provider, $model, $format]) {
    foreach (REPEAT_STEP_EARLIER as $earlier => $arguments) {
        it("stores and sends a model step that repeats an earlier step whose arguments were {$earlier} on {$label}", function () use ($label, $provider, $model, $format, $arguments, $earlier): void {
            config()->set('prism-harness.agent.provider', $provider);
            config()->set('prism-harness.agent.model', $model);
            if ($format !== null) {
                config()->set('prism.providers.openai.api_format', $format);
            }
            $bodies = [];
            Http::fake(function (Request $request) use (&$bodies, $label, $arguments) {
                $bodies[] = json_decode((string) $request->body(), true);
                $n = count($bodies);

                return Http::response(repeatStepReply($label, $n === 1 ? $arguments : null, $n));
            });

            $session = repeatStepSession();
            $responses = $label === 'openai responses';
            repeatStepEarlier($session, $arguments, $responses ? 'fc_h' : 'call_h', $responses ? 'call_h' : null);
            $session->send('Again?');

            // The repeat is a call of its own: run when usable, refused when not.
            expect($this->ran)->toBe($earlier === 'usable' ? ['Paris'] : [])
                // Stored: the earlier step and the repeat.
                ->and(repeatStepStoredSteps($session, $responses ? 'fc_h' : 'call_h'))->toBe(2)
                // Sent after it, each once with its own answer: the earlier step's call and the repeat's.
                ->and(array_map(repeatStepCallsSent(...), $bodies))->toBe([1, 2]);
        });
    }
}
