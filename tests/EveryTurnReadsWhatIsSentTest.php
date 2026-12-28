<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// Every way of sending a turn reads the conversation the same way: a call of
// the last step that may have run already is sent answered and does not run,
// whether the turn is streamed or not, and whether it adds a message or not.

const EVERY_TURN_TEXT = 'Tool call has no stored result, it may have run';

function everyTurnSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array<string, Closure(string): mixed> every way of sending a turn */
function everyTurnWays(): array
{
    $schema = fn (): ObjectSchema => new ObjectSchema('answer', 'An answer', [new StringSchema('text', 'Text')], ['text']);
    $about = fn (): RunContext => RunContext::metadata('turn-1', 'user:1');

    return [
        'send' => fn (string $prompt): mixed => everyTurnSession()->send($prompt),
        'send with a context' => fn (string $prompt): mixed => everyTurnSession()->send($prompt, context: $about()),
        'send under a cost cap' => fn (string $prompt): mixed => everyTurnSession()->send($prompt),
        'sendStructured' => fn (string $prompt): mixed => everyTurnSession()->sendStructured($prompt, $schema()),
        'sendStructured under a cost cap' => fn (string $prompt): mixed => everyTurnSession()->sendStructured($prompt, $schema()),
        'stream' => fn (string $prompt): mixed => iterator_to_array(everyTurnSession()->stream($prompt), false),
        'stream with a context' => fn (string $prompt): mixed => iterator_to_array(everyTurnSession()->stream($prompt, context: $about()), false),
        'stream under a cost cap' => fn (string $prompt): mixed => iterator_to_array(everyTurnSession()->stream($prompt), false),
        'streamSteps' => fn (string $prompt): mixed => iterator_to_array(everyTurnSession()->streamSteps($prompt), false),
        'streamSteps with a context' => fn (string $prompt): mixed => iterator_to_array(everyTurnSession()->streamSteps($prompt, context: $about()), false),
    ];
}

/** Store a conversation whose last step holds one call without a result. */
function everyTurnStore(string $state): void
{
    $thread = everyTurnSession()->thread();
    $call = new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1');
    if ($state === 'a yes an earlier version stored') {
        foreach (json_decode((string) file_get_contents(__DIR__.'/Fixtures/open-approvals/0.26.9.json'), true, flags: JSON_THROW_ON_ERROR) as $row) {
            DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
        }

        return;
    }
    $asks = $state === 'a yes for a tool that no longer asks' ? [new ToolApprovalRequest('apr_1', 'fc_1')] : [];
    $thread->record([new UserMessage('go'), new AssistantMessage('', [$call], [], $asks)]);
    if ($asks !== []) {
        $thread->record([new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)])]);
        config()->set('prism-harness.agent.modes.chat.requires_approval', []);
        app()->forgetInstance(ModeRegistry::class);
        app()->forgetInstance(AgentRuntime::class);
        expect(app(ModeRegistry::class)->resolve('chat')->needsApproval('pay'))->toBeFalse();
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->paid = 0;
    $paid = &$this->paid;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use (&$paid): string {
        $paid++;

        return 'PAID';
    }));
    $this->requests = [];
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $body = json_decode((string) $request->body(), true);
        $requests[] = $body;
        $reply = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"text":"done"}', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($reply);
        }
        $events = [
            ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['id' => 'm1', 'type' => 'message', 'status' => 'in_progress', 'role' => 'assistant', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'delta' => '{"text":"done"}'],
            ['type' => 'response.output_text.done', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'text' => '{"text":"done"}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $reply['output'][0]],
            ['type' => 'response.completed', 'response' => $reply],
        ];

        return Http::response(implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

it('sends a last call that may have run as answered, and runs nothing', function (string $state, string $way, string $prompt): void {
    everyTurnStore($state);
    if (str_contains($way, 'cost cap')) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 100);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
        app()->forgetInstance(AgentRuntime::class);
    }

    everyTurnWays()[$way]($prompt);

    $outputs = array_values(array_column(array_filter($this->requests[0]['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output'));
    expect($this->paid)->toBe(0)
        ->and($this->requests)->toHaveCount(1)
        // The run had the limits only where the way sets them.
        ->and($this->requests[0]['max_output_tokens'] ?? null)->toBe(str_contains($way, 'cost cap') ? 100 : null)
        ->and($outputs)->toBe([EVERY_TURN_TEXT]);
})->with(['a yes an earlier version stored', 'a step without a question', 'a yes for a tool that no longer asks'])
    ->with(array_keys(everyTurnWays()))
    ->with(['without a new message' => [''], 'with a new message' => ['next']]);

it('streams an approved call that has not started, and runs it once', function (string $way): void {
    $thread = everyTurnSession()->thread();
    $thread->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
    // The yes is stored; its own turn never began.
    $release = everyTurnSession()->holdFencedLock(30, 0);
    try {
        everyTurnSession()->decide([new ToolApprovalResponse('apr_1', true)]);
    } catch (SessionLocked) {
        // Another worker holds the session.
    } finally {
        $release();
    }
    expect($this->paid)->toBe(0);

    everyTurnWays()[$way]('');

    $outputs = array_values(array_column(array_filter($this->requests[0]['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output'));
    expect($this->paid)->toBe(1)
        ->and($outputs)->toBe(['PAID']);
})->with(['send', 'send with a context', 'stream', 'stream with a context', 'streamSteps']);
