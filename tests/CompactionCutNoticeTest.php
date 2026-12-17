<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Context\CompactionOutcome;
use Prism\Harness\Context\KeepRecentTurns;
use Prism\Harness\Context\NoCompaction;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

/*
|--------------------------------------------------------------------------
| The compaction cut notice
|--------------------------------------------------------------------------
|
| A strategy that cuts history leaves the model no sign a cut happened, so it
| reads the oldest message in view as the first one. Whenever a compaction
| evicted anything, the harness adds one fixed system prompt after the run's
| own, which every provider places directly before the first kept message.
| Every test here reads the request body a provider was sent.
|
*/

const CUT_NOTICE_RECALL = 'Earlier messages in this conversation are out of view. Use recall_context to look them up rather than relying on what remains in view.';
const CUT_NOTICE_PLAIN = 'Earlier messages in this conversation are out of view and are not available.';
const CUT_NOTICE_RUN_PROMPT = 'You are the run under test.';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', CUT_NOTICE_RUN_PROMPT);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.skills', []);
    // Read when the runtime is built: a capped run needs the model priced.
    config()->set('prism-harness.pricing.anthropic.claude-sonnet-5-5', ['inputPerMTok' => 3.0, 'outputPerMTok' => 15.0, 'toolOverheadTokens' => 300]);
});

function cutNoticeSession(): Session
{
    return app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
}

/** A conversation of $pairs user/assistant exchanges, recorded as a host would. */
function cutNoticeHistory(Session $session, int $pairs = 3): void
{
    $messages = [];
    for ($i = 1; $i <= $pairs; $i++) {
        $messages[] = new UserMessage("question {$i}");
        $messages[] = new AssistantMessage("answer {$i}");
    }
    $session->thread()->record($messages);
}

/** One turn through the runtime by $mode: text, structured or stream. */
function cutNoticeSend(Session $session, string $mode): mixed
{
    return match ($mode) {
        'text' => $session->send('go'),
        'structured' => $session->sendStructured('go', new ObjectSchema('r', 'R.', [new BooleanSchema('ok', 'Ok.')], ['ok'])),
        'stream' => iterator_to_array($session->stream('go')),
    };
}

function cutNoticeOfferRecall(): void
{
    app()->instance(ContextRecall::class, new class implements ContextRecall
    {
        public function recall(string $query, string $scope, int $budget): string
        {
            return 'nothing';
        }
    });
    config()->set('prism-harness.agent.modes.chat.tools', ['recall_context']);
}

function cutNoticeAnthropicText(): array
{
    return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'Done.']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

/**
 * Every request body sent, answered with an Anthropic text reply.
 *
 * @return ArrayObject<int, array<string, mixed>>
 */
function cutNoticeRecordAnthropic(): ArrayObject
{
    $bodies = new ArrayObject;
    Http::fake(['*' => function (HttpRequest $request) use ($bodies) {
        $bodies[] = json_decode($request->body(), true);

        return Http::response(cutNoticeAnthropicText());
    }]);

    return $bodies;
}

/**
 * Every request body sent; each request then fails, so a run on any provider
 * gets as far as sending without a reply shape for it.
 *
 * @return ArrayObject<int, array<string, mixed>>
 */
function cutNoticeCaptureAndFail(): ArrayObject
{
    $bodies = new ArrayObject;
    Http::fake(['*' => function (HttpRequest $request) use ($bodies) {
        $bodies[] = json_decode($request->body(), true) ?? ['raw' => $request->body()];

        throw new ConnectionException('captured');
    }]);

    return $bodies;
}

/** The text an Anthropic `system` block, or a chat message's content, carries. */
function cutNoticeText(mixed $item): ?string
{
    if (! is_array($item)) {
        return null;
    }
    $content = $item['content'] ?? $item['text'] ?? null;
    if (is_string($content)) {
        return $content;
    }
    if (is_array($content) && isset($content[0]['text']) && is_string($content[0]['text'])) {
        return $content[0]['text'];
    }

    return null;
}

/**
 * The list in a body that holds an item carrying $text, and that item's index.
 *
 * @param  array<array-key, mixed>  $body
 * @return array{0: list<mixed>, 1: int}|null
 */
function cutNoticeFind(array $body, string $text): ?array
{
    if (array_is_list($body)) {
        foreach ($body as $index => $item) {
            if (cutNoticeText($item) === $text) {
                return [$body, $index];
            }
        }
    }
    foreach ($body as $value) {
        if (is_array($value) && ($found = cutNoticeFind($value, $text)) !== null) {
            return $found;
        }
    }

    return null;
}

/**
 * $body with the one list item carrying $text removed, the list reindexed.
 *
 * @param  array<array-key, mixed>  $body
 * @return array<array-key, mixed>
 */
function cutNoticeWithout(array $body, string $text): array
{
    if (array_is_list($body)) {
        $kept = array_values(array_filter($body, fn (mixed $item): bool => cutNoticeText($item) !== $text));
        if (count($kept) !== count($body)) {
            return $kept;
        }
    }
    foreach ($body as $key => $value) {
        if (is_array($value)) {
            $body[$key] = cutNoticeWithout($value, $text);
        }
    }

    return $body;
}

function cutNoticeAnywhere(ArrayObject $bodies, string $text): bool
{
    return str_contains((string) json_encode($bodies->getArrayCopy(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $text);
}

// -- where it goes, and which words ---------------------------------------------

it('tells the model a cut happened, after the run\'s own system prompt, naming recall when it is offered', function (): void {
    cutNoticeOfferRecall();
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect($bodies[0]['system'])->toBe([
        ['type' => 'text', 'text' => CUT_NOTICE_RUN_PROMPT],
        ['type' => 'text', 'text' => CUT_NOTICE_RECALL],
    ])->and(collect($bodies[0]['tools'])->pluck('name')->all())->toContain('recall_context')
        ->and(cutNoticeAnywhere($bodies, CUT_NOTICE_PLAIN))->toBeFalse();
});

it('says the cut-away messages are not available when recall is not offered', function (): void {
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect($bodies[0]['system'])->toBe([
        ['type' => 'text', 'text' => CUT_NOTICE_RUN_PROMPT],
        ['type' => 'text', 'text' => CUT_NOTICE_PLAIN],
    ])->and(cutNoticeAnywhere($bodies, 'recall_context'))->toBeFalse();
});

it('adds nothing when nothing was cut', function (CompactionStrategy $strategy): void {
    cutNoticeOfferRecall();
    app()->instance(CompactionStrategy::class, $strategy);
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect($bodies[0]['system'])->toBe([['type' => 'text', 'text' => CUT_NOTICE_RUN_PROMPT]])
        ->and(cutNoticeAnywhere($bodies, 'out of view'))->toBeFalse();
})->with([
    'the default strategy' => fn () => new NoCompaction,
    'a strategy under its limit' => fn () => new KeepRecentTurns(40),
]);

it('is the only system prompt when the run has none of its own', function (): void {
    config()->set('prism-harness.agent.modes.chat.system_prompt', '');
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect($bodies[0]['system'] ?? null)->toBe([['type' => 'text', 'text' => CUT_NOTICE_PLAIN]]);
});

it('is triggered by what was evicted, so an app strategy wrapping a built-in one gets it', function (): void {
    app()->instance(CompactionStrategy::class, new class implements CompactionStrategy
    {
        public function compact(array $messages): CompactionOutcome
        {
            return (new KeepRecentTurns(2))->compact($messages);
        }
    });
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_PLAIN]);
});

it('is turned off by prism-harness.context.cut_notice', function (): void {
    config()->set('prism-harness.context.cut_notice', false);
    cutNoticeOfferRecall();
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect($bodies[0]['system'])->toBe([['type' => 'text', 'text' => CUT_NOTICE_RUN_PROMPT]])
        ->and(cutNoticeAnywhere($bodies, 'out of view'))->toBeFalse();
});

it('reads the opt-out as a boolean, and leaves the notice on when it is unset', function (mixed $value, bool $on): void {
    config()->set('prism-harness.context.cut_notice', $value);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(cutNoticeAnywhere($bodies, CUT_NOTICE_PLAIN))->toBe($on);
})->with([
    'false' => [false, false],
    '"false"' => ['false', false],
    '0' => [0, false],
    '"0"' => ['0', false],
    '"off"' => ['off', false],
    '" No "' => [' No ', false],
    '"" (empty)' => ['', false],
    '0.0' => [0.0, false],
    'null (unset)' => [null, true],
    '"yes"' => ['yes', true],
    '1' => [1, true],
    'unrecognised string' => ['sometimes', true],
    'true' => [true, true],
    '"true"' => ['true', true],
]);

it('never points the model at a host tool that is merely named recall_context', function (): void {
    // No ContextRecall is bound, so the harness offers no recall tool of its
    // own: a host tool under that name is not endorsed by harness text.
    app(ToolRegistry::class)->register(
        Tool::as('recall_context')->for('A host tool.')
            ->withStringParameter('query', 'Q')->using(fn (string $query): string => 'host')
    );
    config()->set('prism-harness.agent.modes.chat.tools', ['recall_context']);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(collect($bodies[0]['tools'])->pluck('name')->all())->toContain('recall_context')
        ->and(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_PLAIN]);
});

it('never points the model at a host tool that shadows the bound recall tool', function (): void {
    // A ContextRecall IS bound, so the harness offers its own recall tool;
    // a provider registered later supplies a tool of the same name, which
    // is the one offered. The notice must not endorse it.
    cutNoticeOfferRecall();
    app(ToolRegistry::class)->registerProvider(fn (Session $session): iterable => [
        Tool::as('recall_context')->for('A host tool.')
            ->withStringParameter('query', 'Q')->using(fn (string $query): string => 'host'),
    ]);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(collect($bodies[0]['tools'])->firstWhere('name', 'recall_context')['description'] ?? null)->toBe('A host tool.')
        ->and(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_PLAIN]);
});

it('names recall when the harness\'s own recall tool is offered behind an approval gate', function (): void {
    cutNoticeOfferRecall();
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['recall_context']);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(collect($bodies[0]['tools'])->pluck('name')->all())->toContain('recall_context')
        ->and(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_RECALL]);
});

it('names recall when the harness\'s own recall tool is offered through the tool authorizer', function (): void {
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => true);
    cutNoticeOfferRecall();
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeRecordAnthropic();

    $session->send('go');

    expect(collect($bodies[0]['tools'])->pluck('name')->all())->toContain('recall_context')
        ->and(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_RECALL]);
});

it('is never stored in the thread', function (): void {
    cutNoticeOfferRecall();
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $before = $session->thread()->storedMessages()->count();
    cutNoticeRecordAnthropic();

    $session->send('go');
    $session->send('again');

    $stored = $session->thread()->storedMessages()->get();
    expect($stored)->toHaveCount($before + 4)
        ->and(json_encode($stored->pluck('payload')->all()))->not->toContain('out of view')
        ->and($stored->pluck('type')->unique()->values()->all())->not->toContain('system');
});

it('reaches the structured and the streamed paths too', function (string $path): void {
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeCaptureAndFail();

    // A cost cap sends each step through the budgeted path instead.
    $capped = fn (): RunContext => RunContext::root('capped', new RunBudget(10, maxCostUsd: 5.0, maxOutputTokensPerCall: 1000));
    try {
        match ($path) {
            'structured' => $session->sendStructured('go', new ObjectSchema('r', 'R.', [new BooleanSchema('ok', 'Ok.')], ['ok'])),
            'stream' => iterator_to_array($session->stream('go')),
            'capped send' => $session->send('go', context: $capped()),
            'capped stream' => iterator_to_array($session->stream('go', context: $capped())),
            'capped structured' => $session->sendStructured('go', new ObjectSchema('r', 'R.', [new BooleanSchema('ok', 'Ok.')], ['ok']), context: $capped()),
        };
    } catch (Throwable) {
        // The fake fails every request once its body is read.
    }

    expect($bodies)->not->toBeEmpty()
        ->and(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_PLAIN]);
})->with(['structured', 'stream', 'capped send', 'capped stream', 'capped structured']);

// -- Anthropic: the cached prefix is untouched ------------------------------------

it('leaves the run\'s system block and the request\'s cache_control byte-identical (Anthropic)', function (): void {
    config()->set('prism-harness.agent.modes.chat.provider_options', ['cache_control' => ['type' => 'ephemeral']]);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(40));
    $uncut = cutNoticeSession();
    cutNoticeHistory($uncut);
    $bodies = cutNoticeRecordAnthropic();
    $uncut->send('go');

    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $cut = app(PrismHarness::class)->for(Participant::create(['name' => 'Bea']))->session('chat');
    cutNoticeHistory($cut);
    $cut->send('go');

    [$without, $with] = [$bodies[0], $bodies[1]];
    expect(json_encode($with['system'][0]))->toBe(json_encode($without['system'][0]))
        ->and($with['cache_control'] ?? null)->toBe($without['cache_control'] ?? null)
        ->and($with['cache_control'] ?? null)->toBe(['type' => 'ephemeral'])
        ->and(count($with['system']))->toBe(count($without['system']) + 1)
        ->and($with['system'][1])->toBe(['type' => 'text', 'text' => CUT_NOTICE_PLAIN])
        ->and(json_encode($with['system']))->toContain(json_encode($without['system'][0]));
});

// -- nothing else in the request changes ------------------------------------------

it('changes nothing in the request but the notice itself', function (string $provider, string $mode): void {
    config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', 'test-model');
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $bodies = cutNoticeCaptureAndFail();
    $send = function (bool $notice) use ($mode): void {
        config()->set('prism-harness.context.cut_notice', $notice);
        $session = cutNoticeSession();
        cutNoticeHistory($session);
        try {
            cutNoticeSend($session, $mode);
        } catch (Throwable) {
        }
    };

    $send(false);
    $send(true);

    [$off, $on] = [$bodies[0], $bodies[1]];
    [$list, $at] = cutNoticeFind($on, CUT_NOTICE_PLAIN) ?? [null, null];
    expect($list)->not->toBeNull()
        ->and(cutNoticeAnywhere(new ArrayObject([$off]), 'out of view'))->toBeFalse();
    // Remove the notice from the body it is in, and the rest is the body
    // sent without it, byte for byte.
    $without = cutNoticeWithout($on, CUT_NOTICE_PLAIN);
    expect(json_encode($without))->toBe(json_encode($off));
})->with(['anthropic', 'openai', 'mistral'])->with(['text', 'structured', 'stream']);

// -- tool pairing, with the cut next to a tool exchange ---------------------------

it('never separates a tool call from its result, with the cut next to a tool exchange', function (string $provider, int $keep, bool $pairKept): void {
    config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', 'test-model');
    app()->instance(CompactionStrategy::class, new KeepRecentTurns($keep));
    $session = cutNoticeSession();
    $session->thread()->record([
        new UserMessage('question 1'),
        new AssistantMessage('answer 1'),
        new UserMessage('look it up'),
        new AssistantMessage('', [new ToolCall(id: 'call_1', name: 'lookup', arguments: ['q' => 'x'], resultId: 'call_1')]),
        new ToolResultMessage([new ToolResult('call_1', 'lookup', ['q' => 'x'], 'found', toolCallResultId: 'call_1')]),
        new AssistantMessage('it says found'),
    ]);
    $bodies = cutNoticeCaptureAndFail();

    try {
        $session->send('go');
    } catch (Throwable) {
    }

    [$list, $at] = cutNoticeFind($bodies[0], CUT_NOTICE_PLAIN) ?? [null, null];
    expect($list)->not->toBeNull();
    // The notice directly follows the run's own system prompt and directly
    // precedes the first kept message, which is never a system message.
    expect(cutNoticeText($list[$at - 1]))->toBe(CUT_NOTICE_RUN_PROMPT)
        ->and($list[$at + 1]['role'] ?? null)->not->toBe('system');

    // Where each call and each result sits, by the id that pairs them.
    $calls = [];
    $results = [];
    foreach ($list as $index => $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[$item['call_id']] = $index;
        }
        if (($item['type'] ?? null) === 'function_call_output') {
            $results[$item['call_id']] = $index;
        }
        foreach ($item['tool_calls'] ?? [] as $call) {
            $calls[$call['id']] = $index;
        }
        if (($item['role'] ?? null) === 'tool') {
            $results[$item['tool_call_id']] = $index;
        }
    }

    // Kept whole or cut whole, never one half; a kept pair sits after the
    // notice with its result directly after its call.
    expect(array_keys($calls))->toBe(array_keys($results))
        ->and(array_keys($calls))->toBe($pairKept ? ['call_1'] : []);
    foreach ($calls as $id => $index) {
        expect($index)->toBeGreaterThan($at)
            ->and($results[$id])->toBe($index + 1);
    }
})->with([
    'openai' => ['openai'],
    'mistral' => ['mistral'],
])->with([
    'the cut keeps the call and its result' => [4, true],
    'the cut lands between the call and its result' => [2, false],
]);

// -- every provider a turn can be sent through ------------------------------------

it('places the notice where each provider puts its system prompts', function (string $provider, array $config, Closure $check, string $mode): void {
    // Perplexity's agent route takes provider/model ids only.
    $model = $config['model'] ?? 'test-model';
    unset($config['model']);
    foreach ($config as $key => $value) {
        config()->set("prism.providers.{$provider}.{$key}", $value);
    }
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    app()->instance(CompactionStrategy::class, new KeepRecentTurns(2));
    $session = cutNoticeSession();
    cutNoticeHistory($session);
    $bodies = cutNoticeCaptureAndFail();

    $caught = null;
    try {
        cutNoticeSend($session, $mode);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    $check($bodies->getArrayCopy(), $caught, $mode);
})->with(function (): array {
    $chat = function (array $bodies, ?Throwable $caught): void {
        expect($bodies)->not->toBeEmpty();
        [$list, $at] = cutNoticeFind($bodies[0], CUT_NOTICE_PLAIN) ?? [null, null];
        expect($list)->not->toBeNull()
            ->and($list[$at]['role'] ?? null)->toBe('system')
            ->and(cutNoticeText($list[$at - 1]))->toBe(CUT_NOTICE_RUN_PROMPT)
            ->and($list[$at - 1]['role'] ?? null)->toBe('system')
            ->and($list[$at + 1]['role'] ?? null)->not->toBe('system');
    };
    $joined = fn (array $path): Closure => function (array $bodies, ?Throwable $caught) use ($path): void {
        expect($bodies)->not->toBeEmpty();
        expect(data_get($bodies[0], implode('.', $path)))->toBe(CUT_NOTICE_RUN_PROMPT."\n\n".CUT_NOTICE_PLAIN);
    };
    $key = ['api_key' => 'sk-test'];

    return [
        'anthropic' => ['anthropic', ['api_key' => 'sk-ant-test'], function (array $bodies, ?Throwable $caught): void {
            expect(array_column($bodies[0]['system'], 'text'))->toBe([CUT_NOTICE_RUN_PROMPT, CUT_NOTICE_PLAIN]);
        }],
        'openai (responses input)' => ['openai', $key, $chat],
        'azure' => ['azure', [...$key, 'url' => 'https://azure.test/openai/deployments/d'], $chat],
        'deepseek' => ['deepseek', $key, $chat],
        'groq' => ['groq', $key, $chat],
        'mistral' => ['mistral', $key, $chat],
        'ollama' => ['ollama', [], $chat],
        'openrouter' => ['openrouter', $key, $chat],
        'qwen' => ['qwen', $key, $chat],
        'requesty' => ['requesty', $key, $chat],
        'xai' => ['xai', $key, $chat],
        'z' => ['z', $key, $chat],
        'perplexity (joined into instructions)' => ['perplexity', [...$key, 'model' => 'openai/gpt-5'], $joined(['instructions'])],
        // Text joins the system prompts into input.system_prompt. Core's
        // structured and stream handlers for Replicate send no system prompt
        // at all before 0.157.0, the run's own included: pinned here until
        // that release.
        'replicate (joined into system_prompt)' => ['replicate', $key, function (array $bodies, ?Throwable $caught, string $mode) use ($joined): void {
            if ($mode === 'text') {
                $joined(['input', 'system_prompt'])($bodies, $caught, $mode);

                return;
            }
            expect($bodies)->not->toBeEmpty()
                ->and(cutNoticeAnywhere(new ArrayObject($bodies), CUT_NOTICE_RUN_PROMPT))->toBeFalse()
                ->and(cutNoticeAnywhere(new ArrayObject($bodies), 'out of view'))->toBeFalse();
        }],
        // Core refuses a second system prompt on Gemini and Vertex (a core
        // defect, fixed in core 0.157.0): pinned here until that release.
        'gemini (core refuses a second system prompt)' => ['gemini', $key, function (array $bodies, ?Throwable $caught): void {
            expect($caught)->toBeInstanceOf(PrismException::class)
                ->and($caught?->getMessage())->toContain('only supports one system instruction')
                ->and($bodies)->toBeEmpty();
        }],
        'vertex (core refuses a second system prompt)' => ['vertex', ['project_id' => 'p', 'access_token' => 't'], function (array $bodies, ?Throwable $caught): void {
            expect($caught)->toBeInstanceOf(PrismException::class)
                ->and($caught?->getMessage())->toContain('only supports one system instruction')
                ->and($bodies)->toBeEmpty();
        }],
    ];
})->with(['text', 'structured', 'stream']);
