<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// On formats that pair results by tool name (Gemini, Vertex, Ollama), a
// step is judged by its calls' names: an id the provider does not give, or
// gives as the name, is neither empty nor repeated. Every call of an
// ordinary tool loop runs once and the turn continues. Every assertion reads
// the calls that ran, the request count, the refusal code or the stored rows.

function namePairedCalls(string $case): array
{
    return match ($case) {
        'single' => [['lookup', 'a']],
        'same-name' => [['lookup', 'a'], ['lookup', 'b']],
        'distinct' => [['lookup', 'a'], ['other', 'b']],
        'empty-name' => [['lookup', 'a'], ['', 'b']],
    };
}

function namePairedReplies(string $provider, string $case, bool $stream): array
{
    $calls = namePairedCalls($case);
    if ($provider === 'ollama') {
        $first = ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => array_map(fn ($c) => ['function' => ['name' => $c[0], 'arguments' => ['q' => $c[1]]]], $calls)], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1];
        $final = ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1];
        if (! $stream) {
            return [$first, $final, $final, $final];
        }
        $s = fn (array $msg) => json_encode([...$msg, 'done' => false, 'done_reason' => null])."\n".json_encode(['model' => 'm', 'message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1])."\n";

        return [$s($first), $s($final), $s($final), $s($final)];
    }
    $first = ['candidates' => [['content' => ['role' => 'model', 'parts' => array_map(fn ($c) => ['functionCall' => ['name' => $c[0], 'args' => ['q' => $c[1]]]], $calls)], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];
    $final = ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];
    if (! $stream) {
        return [$first, $final, $final, $final];
    }
    $s = fn (array $msg) => 'data: '.json_encode($msg)."\n\n";

    return [$s($first), $s($final), $s($final), $s($final)];
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.gemini.api_key', 'k');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.model', 'm');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'other']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 3);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('lookup')->for('look')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
            $ran[] = 'lookup:'.$q;

            return 'found '.$q;
        }),
        (new Tool)->as('other')->for('o')->withStringParameter('q', 'q')->using(function (string $q) use (&$ran): string {
            $ran[] = 'other:'.$q;

            return 'x';
        }),
    ]);
    $this->sent = 0;
    $this->replies = [];
    $sent = &$this->sent;
    $replies = &$this->replies;
    Http::fake(function (Request $request) use (&$replies, &$sent) {
        $sent++;
        $reply = array_shift($replies);

        return is_string($reply) ? Http::response($reply, 200, ['Content-Type' => 'text/event-stream']) : Http::response($reply);
    });
});

function namePairedTurn(bool $stream, string $prompt): ?string
{
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    try {
        $stream ? iterator_to_array($session->stream($prompt), false) : $session->send($prompt);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

dataset('ordinary name-paired tool loops', [
    'Ollama, one call, sent' => ['ollama', 'single', false, ['lookup:a']],
    'Ollama, one call, streamed' => ['ollama', 'single', true, ['lookup:a']],
    'Ollama, two calls to one tool, sent' => ['ollama', 'same-name', false, ['lookup:a', 'lookup:b']],
    'Ollama, two calls to one tool, streamed' => ['ollama', 'same-name', true, ['lookup:a', 'lookup:b']],
    'Ollama, two calls to two tools, sent' => ['ollama', 'distinct', false, ['lookup:a', 'other:b']],
    'Ollama, two calls to two tools, streamed' => ['ollama', 'distinct', true, ['lookup:a', 'other:b']],
    'Gemini, two calls to one tool, sent' => ['gemini', 'same-name', false, ['lookup:a', 'lookup:b']],
    'Gemini, two calls to one tool, streamed' => ['gemini', 'same-name', true, ['lookup:a', 'lookup:b']],
]);

it('runs every call of an ordinary name-paired tool loop once, stores the step, and the next turn is sent', function (string $provider, string $case, bool $stream, array $ran): void {
    config()->set('prism-harness.agent.provider', $provider);
    $this->replies = namePairedReplies($provider, $case, $stream);

    expect(namePairedTurn($stream, 'go'))->toBeNull()
        ->and($this->ran)->toBe($ran)
        ->and($this->sent)->toBe(2)
        ->and(DB::table('harness_thread_messages')->where('type', 'assistant')->pluck('payload')
            ->sum(fn (string $payload): int => count(json_decode($payload, true)['tool_calls'] ?? [])))->toBe(count($ran));

    $this->replies = [namePairedReplies($provider, $case, $stream)[1]];

    expect(namePairedTurn($stream, 'next'))->toBeNull()
        ->and($this->sent)->toBe(3)
        ->and($this->ran)->toBe($ran);
})->with('ordinary name-paired tool loops');

it('gives the model the results of an Ollama step under a cost limit', function (bool $stream): void {
    config()->set('prism-harness.agent.provider', 'ollama');
    config()->set('prism-harness.agent.max_cost_usd', 5.0);
    config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
    config()->set('prism-harness.pricing', ['ollama' => ['m' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 300]]]);
    $this->replies = namePairedReplies('ollama', 'distinct', $stream);

    expect(namePairedTurn($stream, 'go'))->toBeNull()
        ->and($this->ran)->toBe(['lookup:a', 'other:b'])
        ->and($this->sent)->toBe(2)
        ->and(array_slice(array_column(json_decode((string) Http::recorded()->last()[0]->body(), true)['messages'], 'role'), -3))->toBe(['assistant', 'tool', 'tool']);
})->with(['sent' => false, 'streamed' => true]);

it('sends no further request while a call of an Ollama step waits for a person', function (bool $stream, bool $capped): void {
    config()->set('prism-harness.agent.provider', 'ollama');
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['other']);
    if ($capped) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['ollama' => ['m' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 300]]]);
    }
    $this->replies = namePairedReplies('ollama', 'distinct', $stream);

    expect(namePairedTurn($stream, 'go'))->toBeNull()
        ->and($this->ran)->toBe(['lookup:a'])
        ->and($this->sent)->toBe(1);
})->with(['sent' => false, 'streamed' => true])->with(['without a limit' => false, 'with a cost limit' => true]);

it('refuses with invalid_tool_call_id a name-paired step with a call of an empty name, and stores nothing', function (string $provider, bool $stream): void {
    config()->set('prism-harness.agent.provider', $provider);
    $this->replies = namePairedReplies($provider, 'empty-name', $stream);

    expect(namePairedTurn($stream, 'go'))->toBe('invalid_tool_call_id')
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
})->with([
    'Ollama, sent' => ['ollama', false],
    'Gemini, sent' => ['gemini', false],
]);

it('runs nothing and stores nothing for a streamed Ollama step with a call of an empty name', function (): void {
    // Core's Ollama stream fails on such a call before the harness sees it.
    config()->set('prism-harness.agent.provider', 'ollama');
    $this->replies = namePairedReplies('ollama', 'empty-name', true);

    expect(namePairedTurn(true, 'go'))->not->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
});

it('runs the call of a later name-paired step whose id an earlier step\'s call has, and the next turn is sent', function (string $provider, bool $stream): void {
    config()->set('prism-harness.agent.provider', $provider);
    // Gemini gives no id here; both Ollama replies give the same one.
    $reply = function () use ($provider, $stream): array {
        $replies = namePairedReplies($provider, 'single', $stream);
        if ($provider !== 'ollama') {
            return $replies;
        }
        if (is_string($replies[0])) {
            $replies[0] = str_replace('"tool_calls":[{', '"tool_calls":[{"id":"x1",', $replies[0]);
        } else {
            $replies[0]['message']['tool_calls'][0]['id'] = 'x1';
        }

        return $replies;
    };
    $this->replies = [$reply()[0], $reply()[1], $reply()[0], $reply()[1], $reply()[1]];

    expect(namePairedTurn($stream, 'go'))->toBeNull()
        ->and(namePairedTurn($stream, 'again'))->toBeNull()
        ->and(namePairedTurn($stream, 'next'))->toBeNull()
        ->and($this->ran)->toBe(['lookup:a', 'lookup:a'])
        ->and($this->sent)->toBe(5);
    // Both steps are stored, each under an id of its own: a call's id "is the
    // provider's id or one Prism made, also on these providers".
    // For Gemini the release notes of the core say it too: a tool call from a
    // reply that is not streamed "now has an id of its own: the provider's, or
    // a new one".
    $ids = DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->pluck('payload')
        ->flatMap(fn (string $payload): array => array_column(json_decode($payload, true)['tool_calls'] ?? [], 'id'))->all();
    expect($ids)->toHaveCount(2)
        ->and(array_filter($ids, static fn (string $id): bool => trim($id) === ''))->toBe([])
        ->and($ids[0])->not->toBe($ids[1]);
    if ($provider === 'ollama') {
        expect($ids[0])->toBe('x1');
    }
    // And both are in the last request.
    $last = json_decode((string) Http::recorded()->last()[0]->body(), true);
    $names = $provider === 'ollama'
        ? array_map(fn (array $call): string => $call['function']['name'], array_merge(...array_column($last['messages'], 'tool_calls')))
        : array_column(array_column(array_merge(...array_column($last['contents'], 'parts')), 'functionCall'), 'name');
    expect($names)->toBe(['lookup', 'lookup']);
})->with([
    'Ollama, sent' => ['ollama', false],
    'Ollama, streamed' => ['ollama', true],
    'Gemini, sent' => ['gemini', false],
]);
