<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A call the model makes in the run with arguments core refuses is stored as
// core stores a refused call, the marker "]" with the arguments_malformed
// flag, and never as an empty map, on every turn after it as well.

const REFUSED_FORM_PROVIDERS = [
    'anthropic' => ['anthropic', 'claude-sonnet-5-5', null],
    'openai responses' => ['openai', 'gpt-4o', 'responses'],
    'openai chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'mistral' => ['mistral', 'mistral-large-latest', null],
];

beforeEach(function (): void {
    Http::preventStrayRequests();
    foreach (['anthropic', 'mistral', 'openai'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    }
    config()->set('prism-harness.agent.modes.chat', ['tools' => ['weather'], 'max_steps' => 10]);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }));
});

/** The model's reply: a call with arguments core refuses first, then text. */
function refusedFormReply(string $label, int $n): array
{
    $call = $n === 1;
    if ($label === 'anthropic') {
        $content = $call ? [['type' => 'tool_use', 'id' => 'toolu_r', 'name' => 'weather', 'input' => '{"city":']] : [['type' => 'text', 'text' => 'Done.']];

        return ['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
            'stop_reason' => $call ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }
    if ($label === 'openai responses') {
        $output = $call
            ? [['id' => 'fc_r', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":', 'call_id' => 'call_r', 'name' => 'weather']]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]];

        return ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
    }
    $message = $call
        ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_r', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":']]]]
        : ['role' => 'assistant', 'content' => 'Done.'];

    return ['id' => 'c'.$n, 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $call ? 'tool_calls' : 'stop']],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

foreach (REFUSED_FORM_PROVIDERS as $label => [$provider, $model, $format]) {
    it("stores a refused call from the model's own run with the refused marker and its flag on {$label}", function () use ($label, $provider, $model, $format): void {
        config()->set('prism-harness.agent.provider', $provider);
        config()->set('prism-harness.agent.model', $model);
        if ($format !== null) {
            config()->set('prism.providers.openai.api_format', $format);
        }
        $n = 0;
        Http::fake(function (Request $request) use (&$n, $label) {
            $n++;

            return Http::response(refusedFormReply($label, $n));
        });

        $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
        $session->send('Weather?');
        $session->send('And now?');

        // The stored bytes, as the table holds them.
        $stored = DB::table('harness_thread_messages')->where('thread_id', $session->thread()->getKey())
            ->where('type', 'assistant')->orderBy('position')->pluck('payload')->all();
        $calls = [];
        foreach ($stored as $payload) {
            expect($payload)->toBeString()
                // Never the arguments the model wrote, and never an empty list or map in their place.
                ->not->toContain('city')
                ->not->toContain('"arguments":[]')
                ->not->toContain('"arguments":{}');
            foreach (json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['tool_calls'] ?? [] as $call) {
                $calls[] = $call;
            }
        }

        // Refused, never run; stored once, as core stores a refused call.
        expect($this->ran)->toBe([])
            ->and($calls)->toHaveCount(1)
            ->and($calls[0]['arguments'])->toBe(']')
            ->and($calls[0]['arguments_malformed'] ?? null)->toBeTrue();
    });
}
