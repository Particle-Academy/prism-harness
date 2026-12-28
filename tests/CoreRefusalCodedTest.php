<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// Whatever core refuses to send, the turn ends with a code the harness owns,
// nothing of it is stored, and the session is never left stuck: a stored
// thread core refuses is marked by recovery and then sent. Assertions read
// the refusal code, the request count and the stored rows only.

/** A refusal raised by a core this harness does not know yet, by its code only. */
final class CoreRefusalCodedTestRefusal extends PrismException
{
    public function __construct(private readonly string $refusal)
    {
        parent::__construct('refused');
    }

    public function code(): string
    {
        return $this->refusal;
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran++;

            return 'Sunny';
        })]);
    $this->requests = [];
    $this->throw = null;
    $requests = &$this->requests;
    $throw = &$this->throw;
    Http::fake(function (Request $request) use (&$requests, &$throw) {
        if ($throw !== null) {
            throw $throw;
        }
        $requests[] = json_decode((string) $request->body(), true);
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_contains($request->url(), 'chat/completions')) {
            return Http::response(['id' => 'c2', 'object' => 'chat.completion', 'model' => 'gpt-4o',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]]]]);
    });
});

function coreRefusalUse(string $format): void
{
    $anthropic = $format === 'anthropic';
    config()->set('prism-harness.agent.provider', $anthropic ? 'anthropic' : 'openai');
    config()->set('prism-harness.agent.model', $anthropic ? 'claude-sonnet-5-5' : 'gpt-4o');
    config()->set('prism.providers.openai.api_format', $format === 'chat_completions' ? 'chat_completions' : 'responses');
}

function coreRefusalSend(string $prompt = 'e'): ?string
{
    app()->forgetInstance(PrismHarness::class);
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->send($prompt);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

dataset('refusal codes core raises', [
    'a stored result that answers no call made before it' => ['unresolved_tool_result'],
    'repeated tool call ids' => ['duplicate_tool_call_id'],
    'stored content it will not send back' => ['unreplayable_stored_content'],
]);

it('ends the turn with core\'s own refusal code when core refuses the request, stores nothing, and the next send works', function (string $code): void {
    coreRefusalUse('responses');
    $this->throw = new CoreRefusalCodedTestRefusal($code);

    $outcome = coreRefusalSend('q');
    $stored = DB::table('harness_thread_messages')->count();
    $this->throw = null;

    expect($outcome)->toBe($code)
        ->and($stored)->toBe(0)
        ->and($this->ran)->toBe(0)
        ->and(coreRefusalSend('again'))->toBeNull();
})->with('refusal codes core raises');

it('leaves any other core failure as core raised it', function (): void {
    coreRefusalUse('responses');
    $this->throw = new CoreRefusalCodedTestRefusal('rate_limited');

    expect(coreRefusalSend('q'))->toBe('raw:'.CoreRefusalCodedTestRefusal::class);
});

dataset('request formats', [
    'Responses' => ['responses'],
    'Chat Completions' => ['chat_completions'],
    'Anthropic' => ['anthropic'],
]);

it('never leaves a session stuck on a stored result that answers no call of its step: the send is sent or refused with a code, and a refused thread is marked and then sent', function (string $format): void {
    coreRefusalUse($format);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $call = new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $format === 'anthropic' ? null : 'call_1');
    foreach ([['user', ['content' => 'Weather?', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', MessageMapper::toArray(new AssistantMessage('', [$call]))],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([
            new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', $call->resultId),
            new ToolResult('fc_9', 'weather', ['city' => 'Rome'], 'Rain', $format === 'anthropic' ? null : 'call_9'),
        ]))]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    $outcome = coreRefusalSend();

    expect($outcome === null || $outcome === 'unreplayable_stored_content')->toBeTrue("uncoded: {$outcome}")
        ->and($this->ran)->toBe(0);
    if ($outcome === null) {
        expect($this->requests)->toHaveCount(1)
            ->and(json_encode($this->requests[0]))->not->toContain('Rain');
    } else {
        expect($this->requests)->toBe([])
            ->and(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()), 'position'))->not->toBe([])
            ->and(coreRefusalSend())->toBeNull();
    }
})->with('request formats');
