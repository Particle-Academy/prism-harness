<?php

declare(strict_types=1);

// Two calls of one model step under ONE provider id, entered where a real
// caller enters: a session turn against the provider's HTTP API (Anthropic
// Messages and OpenAI Responses). Output-only checks: the stored rows and the
// request bodies the provider received.
//
//   - One call's arguments are refused by core: each call is sealed on its
//     own. The usable call keeps the arguments it ran with, in its row and in
//     its own provider item; only the unusable call is stored as "]".
//   - A stored item reusing a call's id that holds no call of its row (a
//     direct store edit) is never sent and never dropped: another tool name
//     is refused as unreplayable_stored_content, whatever its arguments; the
//     same name with other arguments as duplicate_tool_call_id.

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Support\SentRequests;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['echo', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class] as $class) {
        app()->forgetInstance($class);
    }
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('echo')->for('Echo.')->withStringParameter('text', 'Text')
            ->using(function (string $text) use (&$ran): string {
                $ran[] = 'echo:'.$text;

                return 'echoed '.$text;
            }),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = 'weather:'.$city;

                return 'Sunny in '.$city;
            }),
    ]);
});

/**
 * The provider's HTTP API: a first step of echo calls all under one id, each
 * with the arguments given (an array, or provider text), then a closing text.
 *
 * @param  list<mixed>  $arguments
 * @param  list<array<array-key, mixed>>  $requests
 */
function sameIdProvider(string $provider, array $arguments, array &$requests): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    Http::fake(function (Request $request) use ($provider, $arguments, &$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        $n = count($requests);
        if ($provider === 'anthropic') {
            $content = $n === 1
                ? array_map(fn (mixed $input): array => ['type' => 'tool_use', 'id' => 'toolu_d', 'name' => 'echo', 'input' => $input], $arguments)
                : [['type' => 'text', 'text' => 'Done.']];

            return Http::response(['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                'stop_reason' => $n === 1 ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        $output = $n === 1
            ? array_map(fn (mixed $text): array => ['id' => 'fc_d', 'type' => 'function_call', 'status' => 'completed',
                'arguments' => is_string($text) ? $text : json_encode($text), 'call_id' => 'call_d', 'name' => 'echo'], $arguments)
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]];

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
}

function sameIdSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The stored step's row, and the key of its provider call items. */
function sameIdStepRow(): array
{
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        $payload = json_decode((string) $row->payload, true);
        if (($payload['tool_calls'] ?? []) !== []) {
            return [$row->id, $payload, isset($payload['additional_content']['output_items']) ? 'output_items' : 'content_blocks'];
        }
    }

    throw new RuntimeException('No stored step.');
}

/** The stored step: its calls' arguments, and its provider items' arguments, in order. */
function sameIdStoredStep(): array
{
    [, $payload, $key] = sameIdStepRow();

    return [
        array_map(fn (array $call): array => [$call['arguments'], $call['arguments_malformed'] ?? false], $payload['tool_calls']),
        array_values(array_map(fn (array $item): mixed => $item['arguments'] ?? $item['input'] ?? null,
            array_filter($payload['additional_content'][$key], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'tool_use'], true)))),
    ];
}

/** The code a refused turn carries, or null when the turn was not refused. */
function sameIdRefusal(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $e) {
        if ($e instanceof HasErrorCode) {
            return $e->code();
        }

        throw $e;
    }

    return null;
}

it('seals only the call whose arguments core refuses where two calls of one step share a provider id', function (string $provider, bool $usableFirst): void {
    $requests = [];
    $arguments = [['text' => 'a'], 'SECRETRAW not json {'];
    sameIdProvider($provider, $usableFirst ? $arguments : array_reverse($arguments), $requests);

    sameIdSession()->send('Echo a.');
    [$calls, $items] = sameIdStoredStep();
    $usable = $provider === 'openai' ? '{"text":"a"}' : ['text' => 'a'];
    $expectedCalls = [[['text' => 'a'], false], [']', true]];
    $expectedItems = [$usable, ']'];

    expect($this->ran)->toBe(['echo:a'])
        ->and($calls)->toBe($usableFirst ? $expectedCalls : array_reverse($expectedCalls))
        ->and($items)->toBe($usableFirst ? $expectedItems : array_reverse($expectedItems))
        ->and(DB::table('harness_thread_messages')->pluck('payload')->implode("\n"))->not->toContain('SECRETRAW')
        // The usable call goes back with the arguments it ran with.
        ->and(json_encode($requests[1]))->toContain($provider === 'openai' ? '{\"text\":\"a\"}' : '{"text":"a"}')
        ->and(json_encode($requests[1]))->not->toContain('SECRETRAW')
        ->and(SentRequests::duplicateIds($requests[1]))->toBe([]);
})->with(['Anthropic' => 'anthropic', 'OpenAI Responses' => 'openai'])
    ->with(['usable call first' => true, 'usable call second' => false]);

it('refuses a stored item reusing a call\'s id under another tool name or with other arguments, sending nothing', function (string $provider, string $route, ?string $name, ?array $args, string $code): void {
    $requests = [];
    sameIdProvider($provider, [['text' => 'one'], ['text' => 'two']], $requests);
    sameIdSession()->send('Echo both.');
    [$id, $payload, $key] = sameIdStepRow();
    foreach ($payload['additional_content'][$key] as $k => $item) {
        $field = $key === 'output_items' ? 'arguments' : 'input';
        $stated = is_string($item[$field] ?? null) ? json_decode($item[$field], true) : ($item[$field] ?? null);
        if ($stated !== ['text' => 'two']) {
            continue;
        }
        if ($name !== 'echo') {
            $payload['additional_content'][$key][$k]['name'] = $name;
        }
        if ($args !== null) {
            $payload['additional_content'][$key][$k][$field] = $key === 'output_items' ? json_encode($args) : $args;
        }
    }
    DB::table('harness_thread_messages')->where('id', $id)->update(['payload' => json_encode($payload)]);
    $sent = count($requests);

    expect(sameIdRefusal(fn () => $route === 'send' ? sameIdSession()->send('And?') : iterator_to_array(sameIdSession()->stream('And?'), false)))->toBe($code)
        ->and(count($requests))->toBe($sent);
})->with(['Anthropic' => 'anthropic', 'OpenAI Responses' => 'openai'])
    ->with(['send', 'stream'])
    ->with([
        'another tool name' => ['weather', null, 'unreplayable_stored_content'],
        'no tool name' => [null, null, 'unreplayable_stored_content'],
        'other arguments' => ['echo', ['text' => 'zzz'], 'duplicate_tool_call_id'],
        'another tool name and other arguments' => ['weather', ['city' => 'Paris'], 'unreplayable_stored_content'],
    ]);
