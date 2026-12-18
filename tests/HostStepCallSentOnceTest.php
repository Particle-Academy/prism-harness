<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// A host records a step whose call it gated for approval. Once the approval is
// decided, that call is in every later request exactly once, with exactly one
// answer (the outcome the decision produced), and the thread stores the step
// once, as the host stored it: a call whose arguments are refused keeps the
// refused marker and its flag.

const HOST_ONCE_PROVIDERS = [
    'anthropic' => ['anthropic', 'claude-sonnet-5-5', null],
    'openai responses' => ['openai', 'gpt-4o', 'responses'],
    'openai chat completions' => ['openai', 'gpt-4o', 'chat_completions'],
    'mistral' => ['mistral', 'mistral-large-latest', null],
];

const HOST_ONCE_LOST = ['Tool call was interrupted, it may have run', 'Tool call was not run because a later step replaced it'];

beforeEach(function (): void {
    Http::preventStrayRequests();
    foreach (['anthropic', 'mistral', 'openai'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    }
    config()->set('prism-harness.agent.modes.chat', ['tools' => ['weather'], 'requires_approval' => ['weather'], 'max_steps' => 10]);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }));

    $this->requests = [];
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        $n = count($requests);
        $url = $request->url();

        if (str_contains($url, 'anthropic')) {
            return Http::response(['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x',
                'content' => [['type' => 'text', 'text' => 'Done '.$n.'.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_contains($url, '/responses')) {
            return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1,
                    'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
        }

        return Http::response(['id' => 'c'.$n, 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Done '.$n.'.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
});

function hostOnceSession(string $label): Session
{
    [$provider, $model, $format] = HOST_ONCE_PROVIDERS[$label];
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    if ($format !== null) {
        config()->set('prism.providers.openai.api_format', $format);
    }

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * Every tool call a request body carries, and every answer to it, by call id.
 *
 * @param  array<string, mixed>  $body
 * @return array{calls: array<string, int>, answers: array<string, list<string>>}
 */
function hostOnceCalls(array $body): array
{
    $calls = [];
    $answers = [];
    if (isset($body['input'])) {
        foreach ($body['input'] as $item) {
            match ($item['type'] ?? null) {
                'function_call' => $calls[$item['call_id']] = ($calls[$item['call_id']] ?? 0) + 1,
                'function_call_output' => $answers[$item['call_id']][] = (string) $item['output'],
                default => null,
            };
        }

        return ['calls' => $calls, 'answers' => $answers];
    }
    foreach ($body['messages'] ?? [] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[$call['id']] = ($calls[$call['id']] ?? 0) + 1;
        }
        if (($message['role'] ?? null) === 'tool') {
            $answers[$message['tool_call_id']][] = (string) $message['content'];
        }
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            match ($block['type'] ?? null) {
                'tool_use' => $calls[$block['id']] = ($calls[$block['id']] ?? 0) + 1,
                'tool_result' => $answers[$block['tool_use_id']][] = is_string($block['content']) ? $block['content'] : json_encode($block['content']),
                default => null,
            };
        }
    }

    return ['calls' => $calls, 'answers' => $answers];
}

/** @return list<array<string, mixed>> every stored call with id `$id`, one entry per assistant row holding it */
function hostOnceStoredCalls(Session $session, string $id): array
{
    $found = [];
    foreach ($session->thread()->storedMessages()->where('type', 'assistant')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_calls'] ?? [] as $call) {
            if (($call['id'] ?? null) === $id) {
                $found[] = $call;
            }
        }
    }

    return $found;
}

/** @return list<string> every stored result for call `$id` */
function hostOnceStoredResults(Session $session, string $id): array
{
    $found = [];
    foreach ($session->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            if (($result['tool_call_id'] ?? null) === $id) {
                $found[] = (string) $result['result'];
            }
        }
    }

    return $found;
}

/**
 * Decide the host's gated step, then send a follow-up message. Returns the
 * answer the decision produced for the call.
 */
function hostOnceDecideThenContinue(object $test, string $label, string $arguments, bool $approved): string
{
    $session = hostOnceSession($label);
    $session->thread()->record([
        new UserMessage('Weather in Paris?'),
        new AssistantMessage('', [new ToolCall('call_h', 'weather', $arguments, 'call_h')], [], [new ToolApprovalRequest('apr_h', 'call_h')]),
    ]);

    $session->decide([new ToolApprovalResponse('apr_h', $approved)]);
    $decided = hostOnceCalls($test->requests[0]);
    expect($decided['calls'])->toBe(['call_h' => 1])
        ->and($decided['answers']['call_h'] ?? [])->toHaveCount(1);
    $outcome = $decided['answers']['call_h'][0];
    expect(HOST_ONCE_LOST)->not->toContain($outcome);

    $session->send('And tomorrow?');

    expect($test->requests)->toHaveCount(2);
    foreach ($test->requests as $body) {
        $sent = hostOnceCalls($body);
        // Exactly once, with exactly one answer: the outcome of the decision.
        expect($sent['calls'])->toBe(['call_h' => 1])
            ->and($sent['answers'])->toBe(['call_h' => [$outcome]]);
    }

    $test->session = $session;

    return $outcome;
}

foreach (array_keys(HOST_ONCE_PROVIDERS) as $label) {
    describe($label, function () use ($label): void {
        it('sends an approved host call with refused arguments once, with its refusal, and stores it once with the marker', function () use ($label): void {
            $outcome = hostOnceDecideThenContinue($this, $label, '{"city":', true);

            expect($this->ran)->toBe([])
                ->and($outcome)->toContain('not valid JSON');
            // One assistant row holds the call: the host's, as the host stored it.
            $stored = hostOnceStoredCalls($this->session, 'call_h');
            expect($stored)->toHaveCount(1)
                ->and($stored[0]['arguments'])->toBe(']')
                ->and($stored[0]['arguments_malformed'] ?? null)->toBeTrue()
                ->and(hostOnceStoredResults($this->session, 'call_h'))->toBe([$outcome]);
        });

        it('sends a denied host call with refused arguments once, with its denial, and stores it once with the marker', function () use ($label): void {
            $outcome = hostOnceDecideThenContinue($this, $label, '{"city":', false);

            expect($this->ran)->toBe([]);
            $stored = hostOnceStoredCalls($this->session, 'call_h');
            expect($stored)->toHaveCount(1)
                ->and($stored[0]['arguments'])->toBe(']')
                ->and($stored[0]['arguments_malformed'] ?? null)->toBeTrue()
                ->and(hostOnceStoredResults($this->session, 'call_h'))->toBe([$outcome]);
        });

        it('sends an approved host call with usable arguments once, with the result it ran to', function () use ($label): void {
            $outcome = hostOnceDecideThenContinue($this, $label, '{"city":"Paris"}', true);

            expect($this->ran)->toBe(['Paris'])
                ->and($outcome)->toBe('Sunny in Paris');
            $stored = hostOnceStoredCalls($this->session, 'call_h');
            expect($stored)->toHaveCount(1)
                ->and($stored[0]['arguments'])->toBe(['city' => 'Paris'])
                ->and(hostOnceStoredResults($this->session, 'call_h'))->toBe([$outcome]);
        });
    });
}
