<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A streamed step is admitted as a whole before any of its calls runs. A
// step with an empty name or an id two calls share ends the turn with a
// code. A call without an id is given one by core, and the step is kept. A
// step with a call naming a tool the turn does not offer
// runs none of its calls and asks no approval for any: every call is answered
// with a refusal paired to its id, and the run continues. Every assertion
// reads the refusal code, the calls that ran, the request bodies or the
// stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', ['one', 'two']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('one')->for('One.')->withStringParameter('q', 'Query')
            ->using(function (string $q) use (&$ran): string {
                $ran[] = 'one';

                return 'found';
            }),
        (new Tool)->as('two')->for('Two.')->withStringParameter('q', 'Query')
            ->using(function (string $q) use (&$ran): string {
                $ran[] = 'two';

                return 'found';
            }),
    ]);
    $this->requests = [];
    $this->replies = [];
    $requests = &$this->requests;
    $replies = &$this->replies;
    Http::fake(function (Request $request) use (&$requests, &$replies) {
        $requests[] = json_decode((string) $request->body(), true);

        return Http::response(array_shift($replies) ?? admissionSse([['type' => 'text', 'text' => 'Done.']], 'end_turn'), 200, ['Content-Type' => 'text/event-stream']);
    });
});

/** @param list<array<string, mixed>> $blocks */
function admissionSse(array $blocks, string $stop): string
{
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_a', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]];
    foreach ($blocks as $index => $block) {
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => match ($block['type']) {
            'tool_use' => [...$block, 'input' => new stdClass],
            'text' => ['type' => 'text', 'text' => ''],
            default => $block,
        }];
        if ($block['type'] === 'tool_use') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode((object) $block['input'])]];
        }
        if ($block['type'] === 'text') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]];
        }
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }
    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

/** @return array<string, mixed> */
function admissionCall(string $id, string $name): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => ['q' => 'x']];
}

/** Stream `q`; the refusal code, or null. */
function admissionStream(): ?string
{
    try {
        iterator_to_array(app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->stream('q'), false);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

dataset('streamed steps refused before any call runs', [
    'a call has an empty name' => [[admissionCall('toolu_1', 'one'), admissionCall('toolu_2', '')], 'tool_not_available'],
    'a call has a name without a visible character' => [[admissionCall('toolu_1', 'one'), admissionCall('toolu_2', "\u{200B}")], 'invalid_tool_call_id'],
    'two calls share an id' => [[admissionCall('toolu_1', 'one'), admissionCall('toolu_1', 'two')], 'duplicate_tool_call_id'],
]);

it('refuses a streamed step with a code before any of its calls runs, and stores nothing', function (array $calls, string $code): void {
    $this->replies = [admissionSse([['type' => 'text', 'text' => 'Checking.'], ...$calls], 'tool_use')];

    expect(admissionStream())->toBe($code)
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
})->with('streamed steps refused before any call runs');

// Each codepoint on its own, written out; an id made only of these is empty.
dataset('codepoints an empty id is made of', [
    'no character at all' => [''],
    'U+0000' => ["\u{0000}"], 'U+0009' => ["\u{0009}"], 'U+000A' => ["\u{000A}"], 'U+000B' => ["\u{000B}"],
    'U+000C' => ["\u{000C}"], 'U+000D' => ["\u{000D}"], 'U+0020' => ["\u{0020}"], 'U+0085' => ["\u{0085}"],
    'U+00A0' => ["\u{00A0}"], 'U+1680' => ["\u{1680}"], 'U+2000' => ["\u{2000}"], 'U+2001' => ["\u{2001}"],
    'U+2002' => ["\u{2002}"], 'U+2003' => ["\u{2003}"], 'U+2004' => ["\u{2004}"], 'U+2005' => ["\u{2005}"],
    'U+2006' => ["\u{2006}"], 'U+2007' => ["\u{2007}"], 'U+2008' => ["\u{2008}"], 'U+2009' => ["\u{2009}"],
    'U+200A' => ["\u{200A}"], 'U+200B' => ["\u{200B}"], 'U+200C' => ["\u{200C}"], 'U+200D' => ["\u{200D}"],
    'U+2028' => ["\u{2028}"], 'U+2029' => ["\u{2029}"], 'U+202F' => ["\u{202F}"], 'U+205F' => ["\u{205F}"],
    'U+3000' => ["\u{3000}"], 'U+FEFF' => ["\u{FEFF}"],
]);

it('gives a streamed call whose id is empty, or made only of a codepoint that counts as empty, an id of its own and keeps the step', function (string $codepoint): void {
    $this->replies = [admissionSse([admissionCall('toolu_1', 'one'), admissionCall($codepoint.$codepoint, 'two')], 'tool_use')];

    // On Anthropic, Prism gives a call that comes without an id one of its
    // own before the harness sees it, and the step is kept. Neither tool
    // needs an approval, so both run, each once.
    expect(admissionStream())->toBeNull()
        ->and($this->ran)->toBe(['one', 'two'])
        ->and($this->requests)->toHaveCount(2);

    $sent = array_values(array_column(array_filter($this->requests[1]['messages'][1]['content'], fn (array $block): bool => $block['type'] === 'tool_use'), 'id'));
    $kept = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->value('payload'), true);

    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toBe('toolu_1')
        ->and($sent[1])->not->toBe('toolu_1')
        ->and($sent[1])->toMatch('/[!-~]/')
        ->and(array_column($this->requests[1]['messages'][2]['content'], 'tool_use_id'))->toBe($sent)
        ->and(array_column($kept['tool_calls'], 'id'))->toBe($sent);
})->with('codepoints an empty id is made of');

it('sends an id with other content exactly as the provider gave it, and pairs its result only by that id', function (string $id): void {
    $this->replies = [admissionSse([admissionCall($id, 'one')], 'tool_use')];

    expect(admissionStream())->toBeNull()
        ->and($this->ran)->toBe(['one'])
        ->and($this->requests)->toHaveCount(2)
        ->and(array_column(array_filter($this->requests[1]['messages'][1]['content'], fn (array $block): bool => $block['type'] === 'tool_use'), 'id'))->toBe([$id])
        ->and(array_column($this->requests[1]['messages'][2]['content'], 'tool_use_id'))->toBe([$id]);
})->with([
    'spaces around it' => [' id '],
    'a zero-width space before it' => ["\u{200B}id"],
    'U+180E alone, which is not in the set' => ["\u{180E}"],
]);

dataset('streamed steps with a call naming a tool the turn does not offer', [
    'the later call' => [[admissionCall('toolu_1', 'one'), admissionCall('toolu_2', 'ghost')], 'toolu_2'],
    'the earlier call' => [[admissionCall('toolu_1', 'ghost'), admissionCall('toolu_2', 'one')], 'toolu_1'],
    'the earlier call, before a call that needs approval' => [[admissionCall('toolu_1', 'ghost'), admissionCall('toolu_2', 'two')], 'toolu_1'],
]);

it('runs no call of a streamed step that names a tool the turn does not offer, asks no approval, answers every call by its id, and continues the run', function (array $calls, string $unknown): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['two']);
    $this->replies = [admissionSse([['type' => 'text', 'text' => 'Checking.'], ...$calls], 'tool_use')];

    $outcome = admissionStream();
    $results = array_values(array_filter($this->requests[1]['messages'][2]['content'] ?? [], fn (array $block): bool => $block['type'] === 'tool_result'));
    $byId = array_combine(array_column($results, 'tool_use_id'), $results);
    $known = $unknown === 'toolu_1' ? 'toolu_2' : 'toolu_1';

    expect($outcome)->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toHaveCount(2)
        ->and(array_column($results, 'tool_use_id'))->toBe(['toolu_1', 'toolu_2'])
        ->and(json_encode($byId[$known]['content']))->toContain('not run: the step was refused')
        ->and(json_encode($byId[$unknown]['content']))->not->toContain('not run: the step was refused')
        ->and(DB::table('harness_thread_messages')->where('type', 'assistant')->get()
            ->filter(fn (object $row): bool => (json_decode($row->payload, true)['tool_approval_requests'] ?? []) !== [])->count())->toBe(0)
        ->and(app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->run()['status'])->toBe('completed');
})->with('streamed steps with a call naming a tool the turn does not offer');

it('codes the refused step\'s results in the run step stream: the unknown call tool_not_available, every other call tool_call_refused', function (array $calls, string $unknown): void {
    $this->replies = [admissionSse([['type' => 'text', 'text' => 'Checking.'], ...$calls], 'tool_use')];
    $codes = [];
    foreach (app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->streamSteps('q') as $step) {
        if ($step instanceof RunStep && $step->type === RunStep::TOOL_RESULT) {
            $codes[$step->data['toolCallId']] = [$step->data['ok'], $step->data['refused'], $step->data['error']['code'] ?? null];
        }
    }
    $known = $unknown === 'toolu_1' ? 'toolu_2' : 'toolu_1';

    expect($this->ran)->toBe([])
        ->and($codes[$unknown] ?? null)->toBe([false, true, 'tool_not_available'])
        ->and($codes[$known] ?? null)->toBe([false, true, 'tool_call_refused']);
})->with('streamed steps with a call naming a tool the turn does not offer');
