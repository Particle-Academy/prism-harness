<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A structured turn stores its answer with provider content that holds no
// call the answer does not, so the next turn replays it, whether the turn
// produced its document through a tool, stopped for a gated call, or ended
// on its step limit. A provider step whose own content names a call it does
// not hold is still refused when it is received.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $this->requests = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);
});

function transcriptSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function transcriptSchema(): ObjectSchema
{
    return new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']);
}

/** @param list<array<string, mixed>> $content */
function transcriptReply(array $content, string $stop): array
{
    return ['id' => 'msg_'.count($content), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

/** @param list<array<string, mixed>> $replies */
function transcriptFake(array $replies): void
{
    $sequence = Http::fakeSequence();
    foreach ($replies as $reply) {
        $sequence->push($reply);
    }
    $sequence->whenEmpty(Http::response(transcriptReply([['type' => 'text', 'text' => 'Done.']], 'end_turn')));
}

/** The failure code of a turn, its class without one, or null. */
function transcriptFailure(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** Every tool_use and tool_result id in a request body, in order. */
function transcriptWireIds(Request $request): array
{
    $ids = [];
    foreach (json_decode((string) $request->body(), true)['messages'] ?? [] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) {
                $ids[] = $block['type'].':'.($block['id'] ?? $block['tool_use_id']);
            }
        }
    }

    return $ids;
}

/** @return list<array{string, list<string>}> each stored row's type and the types of its stored content blocks */
function transcriptRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()->map(function ($row): array {
        $payload = json_decode((string) $row->payload, true);

        return [$row->type, array_column($payload['additional_content']['content_blocks'] ?? [], 'type')];
    })->all();
}

it('replays a structured turn whose document came through a tool, on the next turn', function (): void {
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.modes.chat.provider_options', ['use_tool_calling' => true]);
    transcriptFake([transcriptReply([['type' => 'tool_use', 'id' => 'toolu_doc', 'name' => 'output_structured_data', 'input' => ['title' => 'T']]], 'tool_use')]);

    expect(transcriptSession()->sendStructured('Make a document.', transcriptSchema())->structured())->toBe(['title' => 'T'])
        ->and(transcriptFailure(fn () => transcriptSession()->send('Again?')))->toBeNull()
        ->and(transcriptRows())->toBe([['user', []], ['assistant', []], ['user', []], ['assistant', ['text']]]);
    expect(transcriptWireIds(Http::recorded()[1][0]))->toBe([]);
});

it('replays a structured turn that stopped for a gated call, on the next turn, and runs the call no time', function (): void {
    transcriptFake([transcriptReply([['type' => 'text', 'text' => '{"title": "T"}'],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']]], 'tool_use')]);

    expect(transcriptFailure(fn () => transcriptSession()->sendStructured('Make a document.', transcriptSchema())))->not->toBe('unreplayable_stored_content')
        ->and(DB::table('harness_thread_messages')->count())->toBeGreaterThan(0);
    expect(transcriptFailure(fn () => transcriptSession()->send('Again?')))->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(array_column(transcriptRows(), 0))->toContain('assistant');
    foreach (Http::recorded()->slice(1) as [$request]) {
        expect(transcriptWireIds($request))->toBe([]);
    }
});

it('replays a structured turn that ended on its step limit, on the next turn', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 1);
    transcriptFake([transcriptReply([['type' => 'text', 'text' => 'Checking.'],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']]], 'tool_use')]);

    transcriptFailure(fn () => transcriptSession()->sendStructured('Make a document.', transcriptSchema()));
    expect(transcriptFailure(fn () => transcriptSession()->send('Again?')))->toBeNull()
        ->and($this->ran)->toBe(['Paris']);
    // The step's call and its result go back together, once each.
    expect(transcriptWireIds(Http::recorded()->last()[0]))->toBe(['tool_use:toolu_1', 'tool_result:toolu_1']);
});

it('refuses a structured turn whose tool round content names a call the round does not hold, and stores nothing', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    transcriptFake([
        transcriptReply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'Sunny']], 'tool_use'),
        transcriptReply([['type' => 'text', 'text' => '{"title": "T"}']], 'end_turn'),
    ]);

    expect(transcriptFailure(fn () => transcriptSession()->sendStructured('Make a document.', transcriptSchema())))->toBe('unreplayable_stored_content')
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
});
