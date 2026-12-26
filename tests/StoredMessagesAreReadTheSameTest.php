<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/StoredMeanwhile.php';

// A conversation is sent the same way whether the application listens to the
// `retrieved` event of ThreadMessage, so that each stored message is loaded
// as a model, or not.

/** Four providers that answer with a text, and the tools of the stored conversations. */
function loadedSetUp(object $test): void
{
    Http::preventStrayRequests();
    foreach (['openai', 'anthropic', 'gemini'] as $name) {
        config()->set("prism.providers.$name.api_key", 'sk-test');
    }
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $test->paid = $test->requests = [];
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->withStringParameter('of', 'What', required: false)->using(static fn (string $of = ''): string => 'LOOK RAN'));
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid = [...$test->paid, $to];

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test) {
        $test->requests = [...$test->requests, (string) $request->body()];

        return Http::response(match (true) {
            str_contains($request->url(), 'anthropic') => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'done']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            str_contains($request->url(), 'ollama') => ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => 'done'], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1],
            str_contains($request->url(), 'generateContent') => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]],
            default => ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]],
        });
    });
}

/** The session of one conversation, new for every use. */
function loadedSession(string $name): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session($name);
}

/** @param list<array<string, mixed>> $rows @return array{sent: list<string>, failed: list<string>, paid: list<string>} what two more turns give */
function loadedTurns(object $test, string $name, array $rows): array
{
    $thread = loadedSession($name)->thread()->getKey();
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }
    $test->requests = $test->paid = $failed = [];
    foreach (['next', 'again'] as $prompt) {
        try {
            loadedSession($name)->send($prompt);
        } catch (Throwable $failure) {
            $failed[] = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
        }
    }

    return ['sent' => $test->requests, 'failed' => $failed, 'paid' => $test->paid];
}

it('sends every conversation of an earlier version the same way however its messages are loaded', function (string $provider, int $chats): void {
    loadedSetUp($this);
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', ['openai' => 'gpt-4o', 'anthropic' => 'claude-sonnet-5-5', 'gemini' => 'gemini-3-pro', 'ollama' => 'm'][$provider]);
    $stored = array_filter(json_decode((string) file_get_contents(__DIR__.'/Fixtures/call-outcomes/v0.26.11.json'), true, flags: JSON_THROW_ON_ERROR),
        static fn (string $name): bool => str_starts_with($name, "{$provider}, "), ARRAY_FILTER_USE_KEY);
    expect($stored)->toHaveCount($chats);

    $given = [];
    foreach (['rows', 'models'] as $loaded) {
        $loaded === 'rows' || ThreadMessage::retrieved(static fn (): null => null);
        foreach (array_keys($stored) as $i => $name) {
            $given[$loaded][$name] = loadedTurns($this, "{$loaded} {$i}", $stored[$name]);
        }
    }

    expect($given['rows'])->toBe($given['models'])
        ->and(array_merge(...array_column($given['rows'], 'sent')))->not->toBe([]);
})->with(['openai' => ['openai', 23], 'anthropic' => ['anthropic', 2], 'gemini' => ['gemini', 13], 'ollama' => ['ollama', 2]]);

it('sends a conversation of this version the same way however its messages are loaded', function (): void {
    $given = [];
    paySetUp($this);
    foreach (['rows', 'models'] as $loaded) {
        $loaded === 'rows' || ThreadMessage::retrieved(static fn (): null => null);
        DB::table('harness_thread_messages')->delete();
        $this->names = ['ALICE', 'BOB'];
        $this->paid = $this->requests = [];
        [$alice, $bob] = payAsk();
        paySession()->decide([new ToolApprovalResponse($alice, true), new ToolApprovalResponse($bob, false, 'Not Bob.')]);
        paySession()->send('next');
        $given[$loaded] = ['sent' => array_map(static fn (array $body): string => json_encode($body, JSON_THROW_ON_ERROR), $this->requests), 'paid' => $this->paid];
    }

    expect($given['rows'])->toBe($given['models'])
        ->and($given['rows']['sent'])->toHaveCount(3)
        ->and($given['rows']['paid'])->toBe(['ALICE']);
});

it('ends a turn over a stored message that cannot be read the same way however its messages are loaded', function (string $payload): void {
    $given = [];
    paySetUp($this);
    $this->names = [];
    foreach (['rows', 'models'] as $loaded) {
        $loaded === 'rows' || ThreadMessage::retrieved(static fn (): null => null);
        DB::table('harness_thread_messages')->delete();
        $this->requests = [];
        payStore('user', ['content' => 'a', 'additional_content' => [], 'additional_attributes' => []]);
        payStore('assistant', ['content' => 'b', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
        DB::table('harness_thread_messages')->where('position', 1)->update(['payload' => $payload]);
        $before = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all();
        $failed = null;
        try {
            paySession()->send('next');
        } catch (Throwable $failure) {
            $failed = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
        }
        $given[$loaded] = [$failed, $this->requests, DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all() === $before];
    }
    // tests/Pest.php reads every stored row again after a test.
    DB::table('harness_thread_messages')->delete();

    expect($given['rows'])->toBe($given['models'])
        ->and($given['rows'][0])->not->toBeNull()
        ->and($given['rows'][1])->toBe([]);
})->with(['no JSON' => ['{"content":'], 'nothing' => [''], 'a text' => ['"a text"']]);

it('ends a turn the same way however its messages are loaded when the application decodes one of them to objects', function (bool $whole, bool $sends): void {
    $given = [];
    paySetUp($this);
    $this->names = [];
    Json::decodeUsing(static function (mixed $value, ?bool $associative = true) use ($whole): mixed {
        $objects = str_contains((string) $value, 'OBJECTS');

        return $objects && ! $whole ? (array) json_decode((string) $value) : json_decode((string) $value, $objects ? false : $associative);
    });
    try {
        foreach (['rows', 'models'] as $loaded) {
            $loaded === 'rows' || ThreadMessage::retrieved(static fn (): null => null);
            DB::table('harness_thread_messages')->delete();
            $this->requests = [];
            payStore('user', ['content' => 'OBJECTS', 'additional_content' => [], 'additional_attributes' => ['of' => ['the' => 'application']]]);
            payStore('assistant', ['content' => 'b', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
            $failed = null;
            try {
                paySession()->send('next');
            } catch (Throwable $failure) {
                $failed = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
            }
            $given[$loaded] = [$failed, $this->requests];
        }
    } finally {
        Json::decodeUsing(null);
        // tests/Pest.php reads every stored row again after a test.
        DB::table('harness_thread_messages')->delete();
    }

    expect($given['rows'])->toBe($given['models'])
        ->and(count($given['rows'][1]))->toBe($sends ? 1 : 0)
        ->and($given['rows'][0] === null)->toBe($sends);
})->with(['the message is an object' => [true, false], 'a part of the message is an object' => [false, true]]);

it('sends the text a message has when the run reads it again, not the one it had before', function (): void {
    paySetUp($this);
    $this->names = [];
    payStore('user', ['content' => 'AAAA', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', ['content' => 'Fine.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
    $changed = storedMeanwhile('endUnansweredCalls', function (): void {
        $payload = (string) DB::table('harness_thread_messages')->where('position', 1)->value('payload');
        DB::table('harness_thread_messages')->where('position', 1)->update(['payload' => str_replace('AAAA', 'BBBB', $payload)]);
    });

    paySession()->send('next');

    $sent = json_encode($this->requests, JSON_THROW_ON_ERROR);
    expect($changed())->toBeTrue()
        ->and($sent)->toContain('BBBB')
        ->and($sent)->not->toContain('AAAA');
});
