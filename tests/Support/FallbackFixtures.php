<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

/**
 * G-391.6 fixtures: two providers faked at the HTTP seam, so core's real
 * handlers map every request and the harness's fallback is seen where a
 * provider would see it. Nothing leaves the process (preventStrayRequests).
 *
 * Every key here is a FAKE value set by the test itself; no real credential
 * is read.
 */
final class FallbackWire
{
    /** @var list<array{host: string, model: string, body: string, headers: array<string, list<string>>}> */
    public array $sent = [];

    /** @var array<string, list<array{0: int, 1: array<string, mixed>|string, 2?: array<string, string>}>> by model */
    public array $replies = [];

    public int $ran = 0;

    public function reply(string $model, int $status, array|string $body, array $headers = []): self
    {
        $this->replies[$model][] = [$status, $body, $headers];

        return $this;
    }

    public function install(): void
    {
        Http::fake(function (HttpRequest $request) {
            $data = $request->data();
            $model = is_string($data['model'] ?? null) ? $data['model'] : '';
            $this->sent[] = ['host' => (string) parse_url($request->url(), PHP_URL_HOST), 'model' => $model,
                'body' => $request->body(), 'headers' => $request->headers()];
            $next = array_shift($this->replies[$model]);
            if ($next === null) {
                throw new LogicException('No scripted reply for model '.$model);
            }

            return Http::response($next[1], $next[0], $next[2] ?? []);
        });
    }

    /** @return list<string> the models sent to, in order */
    public function models(): array
    {
        return array_map(static fn (array $sent): string => $sent['model'], $this->sent);
    }
}

final class FakeTimer implements FallbackTimer
{
    /** @var list<int> */
    public array $waits = [];

    #[Override]
    public function wait(int $milliseconds): void
    {
        $this->waits[] = $milliseconds;
    }
}

/** Rates for every model the tests use: $0.10 worst case per capped call. */
function fallbackPricing(): array
{
    $rate = ['inputPerMTok' => 0, 'outputPerMTok' => 10000, 'toolOverheadTokens' => 286];

    return [
        'anthropic' => ['claude-a' => $rate],
        'openai' => ['gpt-a' => $rate, 'gpt-b' => $rate, 'gpt-c' => $rate],
    ];
}

/** @param list<array<string, mixed>> $chain */
function fallbackSession(string $provider, string $model, array $chain, array $tools = ['tick'], string $scope = 'fallback'): Session
{
    config()->set('prism.providers.anthropic.api_key', 'fake-anthropic-key-PRIMARY');
    config()->set('prism.providers.openai.api_key', 'fake-openai-key-SECONDARY');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism-harness.agent.modes.chat.tools', $tools);
    config()->set('prism-harness.agent.modes.chat.fallback', $chain);
    $registry = app(ToolRegistry::class);
    if (! in_array('tick', $registry->names(), true)) {
        $registry->register((new Tool)->as('tick')->for('Count')->using(function (): string {
            app(FallbackWire::class)->ran++;

            return 'ticked';
        }));
    }

    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Fallback']))->session($scope);
}

function fallbackContext(?float $cap = null, int $steps = 10): RunContext
{
    return RunContext::root('fallback-root', new RunBudget($steps, $cap, maxOutputTokensPerCall: 10), fallbackPricing());
}

/** @return array<string, mixed> */
function fakeAnthropicText(string $text): array
{
    return ['id' => 'msg_t', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-a',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2]];
}

/** @return array<string, mixed> */
function anthropicTick(string $id = 'toolu_1'): array
{
    return ['id' => 'msg_c', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-a',
        'content' => [
            ['type' => 'thinking', 'thinking' => 'private chain', 'signature' => 'SIG-ANTHROPIC-OWN'],
            ['type' => 'tool_use', 'id' => $id, 'name' => 'tick', 'input' => new stdClass],
        ], 'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2]];
}

/** @return array<string, mixed> */
function openaiUsage(): array
{
    return ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1,
        'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
}

/** @return array<string, mixed> */
function fakeOpenaiText(string $model, string $text): array
{
    return ['id' => 'resp_t', 'object' => 'response', 'status' => 'completed', 'model' => $model, 'usage' => openaiUsage(), 'output' => [
        ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]],
    ]];
}

/** A Responses API stream of one text step that ends with its usage. */
function openaiStream(string $model, string $text): string
{
    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", [
        ['type' => 'response.created', 'response' => ['id' => 'resp_s', 'model' => $model, 'created_at' => 1]],
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_s', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_s', 'model' => $model, 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [
            ['id' => 'msg_s', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]],
        ]]],
    ]));
}

/** @return array<string, mixed> */
function openaiTick(string $model, string $call = 'call_1'): array
{
    return ['id' => 'resp_c', 'object' => 'response', 'status' => 'completed', 'model' => $model, 'usage' => openaiUsage(), 'output' => [
        // The call first: base core keys a step's calls by output index, which
        // the round-18 branch (N1) fixes separately; this keeps them a list.
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{}', 'call_id' => $call, 'name' => 'tick'],
        ['id' => 'rs_OWN_'.$model, 'type' => 'reasoning', 'summary' => [], 'encrypted_content' => 'ENC-OWN-'.$model],
    ]];
}

/** @return array<string, mixed> */
function overloaded(): array
{
    return ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']];
}
