<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// A tool result row that answers no call of any step that is sent is never
// sent: a host recording one is refused with unresolved_tool_result and
// nothing is written, and one already stored is left out of every request,
// with the store unchanged. Every assertion reads the request bytes, the
// calls that ran or the stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);
});

/** @param  list<string>  $ids  the call id of each weather call, for Paris then Oslo */
function unansweringFake(array $ids): void
{
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    Http::fakeSequence()
        ->push(['id' => 'resp_un', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => array_map(fn (string $id, string $city): array => [
                'id' => $sent = ReleasedSteps::sent($id), 'type' => 'function_call', 'status' => 'completed',
                'arguments' => json_encode(['city' => $city]), 'call_id' => $sent, 'name' => 'weather',
            ], $ids, array_slice(['Paris', 'Oslo'], 0, count($ids))), 'usage' => $usage])
        ->whenEmpty(Http::response(['id' => 'resp_un_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_un', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
}

function unansweringSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function unansweringRow(): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult('other', 'weather', ['city' => 'Lima'], 'Cloudy in Lima')]);
}

/** Store the row as an earlier release that accepted it wrote it. */
function unansweringStoreLegacy(): void
{
    $thread = unansweringSession()->thread();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_TOOL_RESULT,
        'payload' => json_encode(MessageMapper::toArray(unansweringRow()), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** @return list<string> every problem with the results each later request sends */
function unansweringWireProblems(): array
{
    $problems = [];
    foreach (array_slice(Http::recorded(fn (Request $request): bool => true)->all(), 1) as $n => [$request]) {
        $calls = [];
        foreach ($request->data()['input'] ?? [] as $item) {
            $type = $item['type'] ?? null;
            if ($type === 'function_call') {
                $calls[(string) ($item['call_id'] ?? '')] = true;
            } elseif ($type === 'function_call_output' && ! isset($calls[(string) ($item['call_id'] ?? '')])) {
                $problems[] = "request {$n} sends a result for call id ".json_encode($item['call_id'] ?? null).' with no call before it';
            }
        }
        if (str_contains($request->body(), 'Cloudy in Lima')) {
            $problems[] = "request {$n} sends the result that answers no call";
        }
    }

    return $problems;
}

dataset('parked steps', [
    'distinct ids' => [['p', 'o']],
    'ids that repeat' => [['w', 'w']],
]);

it('refuses a host row that answers no call, writing nothing', function (array $ids): void {
    unansweringFake($ids);
    unansweringSession()->send('Weather in Paris and Oslo?');
    ReleasedSteps::stored();
    $before = DB::table('harness_thread_messages')->count();

    try {
        unansweringSession()->thread()->record([unansweringRow()]);
        $code = null;
    } catch (Throwable $failure) {
        $code = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    expect($code)->toBe('unresolved_tool_result')
        ->and(DB::table('harness_thread_messages')->count())->toBe($before);
})->with('parked steps');

it('never sends a stored row that answers no call, and the conversation continues', function (array $ids): void {
    unansweringFake($ids);
    unansweringSession()->send('Weather in Paris and Oslo?');
    ReleasedSteps::stored();
    $pending = ReleasedSteps::pending(unansweringSession());
    unansweringStoreLegacy();
    $stored = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all();

    $text = unansweringSession()->decide(array_map(fn ($request) => new ToolApprovalResponse($request->approvalId, false), $pending))->text();
    $next = unansweringSession()->send('And tomorrow?')->text();

    expect($text)->toBe('Done.')
        ->and($next)->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and(unansweringWireProblems())->toBe([])
        ->and(array_slice(DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all(), 0, count($stored)))->toBe($stored);
})->with('parked steps');
