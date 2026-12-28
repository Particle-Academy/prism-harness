<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// On a format that pairs results by call id across the whole request
// (OpenAI's Responses), a later step whose call reuses an earlier stored
// step's call id cannot be sent with it. A host recording one is refused
// with duplicate_tool_call_id, writing nothing; one already stored is
// marked recovered and no longer sent, each of its calls ends with one
// outcome, that it may have run, and the conversation continues. Every assertion reads
// the request bytes, the calls that ran or the stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "weather {$city}";

                return "Sunny in {$city}";
            }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "clock {$city}";

                return "Noon in {$city}";
            }),
    ]);
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    Http::fakeSequence()
        ->push(['id' => 'resp_re', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'c', 'type' => 'function_call', 'status' => 'completed', 'arguments' => json_encode(['city' => 'Paris']), 'call_id' => 'c', 'name' => 'clock']],
            'usage' => $usage])
        ->whenEmpty(Http::response(['id' => 'resp_re_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_re', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
});

function reusedSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** A later step asking approval for a call under the earlier step's call id. */
function reusedStep(): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall('c', 'weather', ['city' => 'Oslo'], 'c')], [], [new ToolApprovalRequest('apr_reused', 'c')]);
}

/** @return array<string, list<string>> each call's distinct outcomes, by tool and city */
function reusedOutcomes(): array
{
    $outcomes = [];
    foreach (reusedSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        $message = $row->toPrismMessage();
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $outcomes[$result->toolName.' '.($result->args['city'] ?? '?')][] = (string) $result->result;
            }
        }
    }

    return array_map(fn (array $results): array => array_values(array_unique($results)), $outcomes);
}

it('refuses a host step whose call reuses an earlier step\'s call id, writing nothing', function (): void {
    expect(reusedSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = DB::table('harness_thread_messages')->count();

    expect(ReleasedSteps::failure(fn () => reusedSession()->thread()->record([reusedStep()])))->toBe('duplicate_tool_call_id')
        ->and(DB::table('harness_thread_messages')->count())->toBe($before);
});

it('no longer sends a stored step whose call reuses an earlier step\'s call id; its call ends once, as possibly run, and the conversation continues', function (): void {
    expect(reusedSession()->send('Time in Paris?')->text())->toBe('Done.');
    // The step as an earlier release that accepted it stored it.
    $thread = reusedSession()->thread();
    $message = reusedStep();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_ASSISTANT,
        'payload' => json_encode(MessageMapper::toArray(new AssistantMessage('', $message->toolCalls, [Thread::HOST_ROW => true], $message->toolApprovalRequests)), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $sent = count(Http::recorded(fn (Request $request): bool => true));

    // An approval of a call that uses the id of an earlier step's call again
    // throws ApprovalNotPending. Call `send('')` to go on.
    expect(fn () => reusedSession()->decide([new ToolApprovalResponse('apr_reused', true)]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe(['clock Paris']);
    $text = reusedSession()->send('')->text();
    $next = reusedSession()->send('And tomorrow?')->text();

    $outputs = [];
    foreach (array_slice(Http::recorded(fn (Request $request): bool => true)->all(), $sent) as [$request]) {
        $ids = [];
        foreach ($request->data()['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call_output') {
                $ids[] = $item['call_id'] ?? null;
            }
        }
        $outputs[] = $ids;
    }

    expect($text)->toBe('Done.')
        ->and($next)->toBe('Done.')
        ->and($this->ran)->toBe(['clock Paris'])
        ->and($outputs)->toBe([['c'], ['c']])
        ->and(reusedOutcomes())->toBe([
            'clock Paris' => ['Noon in Paris'],
            'weather Oslo' => ['Tool call has no stored result, it may have run'],
        ]);
});

it('refuses an approval for a call whose step reuses an earlier step\'s call id and stores no decision for it, and the next message is answered', function (): void {
    expect(reusedSession()->send('Time in Paris?')->text())->toBe('Done.');
    $thread = reusedSession()->thread();
    $message = reusedStep();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_ASSISTANT,
        'payload' => json_encode(MessageMapper::toArray(new AssistantMessage('', $message->toolCalls, [Thread::HOST_ROW => true], $message->toolApprovalRequests)), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $after = (int) $thread->storedMessages()->max('position');

    expect(fn () => reusedSession()->decide([new ToolApprovalResponse('apr_reused', true)]))->toThrow(ApprovalNotPending::class);
    expect(reusedSession()->send('Never mind.')->text())->toBe('Done.');

    $reasons = [];
    foreach (DB::table('harness_thread_messages')->where('position', '>', $after)->orderBy('position')->get() as $row) {
        foreach (json_decode((string) $row->payload, true)['tool_approval_responses'] ?? [] as $entry) {
            if (($entry['approval_id'] ?? null) === 'apr_reused') {
                $reasons[] = [$entry['approved'] ?? null, $entry['reason'] ?? null];
            }
        }
    }

    expect($this->ran)->toBe(['clock Paris'])
        // The approval is refused, not stored as a denial. The call's result says what became of it.
        ->and($reasons)->toBe([])
        ->and(reusedOutcomes()['weather Oslo'] ?? null)->toBe(['Tool call has no stored result, it may have run']);
});

it('refuses a host step whose call reuses an earlier step\'s call id with its own message, and the store is byte-equal', function (): void {
    expect(reusedSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all();

    $message = null;
    try {
        reusedSession()->thread()->record([reusedStep()]);
    } catch (Throwable $e) {
        $message = [$e instanceof HasErrorCode ? $e->code() : $e::class, $e->getMessage()];
    }

    expect($message)->toBe(['duplicate_tool_call_id', 'A recorded step reuses an id of an earlier step\'s call, so nothing was recorded.'])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all())->toBe($before);
});

it('recovers a stored step whose call reuses an earlier step\'s call id with a reason that says so', function (): void {
    expect(reusedSession()->send('Time in Paris?')->text())->toBe('Done.');
    $thread = reusedSession()->thread();
    $message = reusedStep();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_ASSISTANT,
        'payload' => json_encode(MessageMapper::toArray(new AssistantMessage('', $message->toolCalls, [Thread::HOST_ROW => true], $message->toolApprovalRequests)), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $after = (int) $thread->storedMessages()->max('position');

    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(reusedSession()->thread());

    $rows = DB::table('harness_thread_messages')->where('position', '>', $after)->orderBy('position')->get();
    $recovery = json_decode((string) ($rows[0]->payload ?? '[]'), true);

    expect(array_column($marked, 'position'))->toBe([$after])
        ->and(count($rows))->toBe(1)
        ->and($recovery['unreplayable']['reason'] ?? null)->toBe('repeated_call_id')
        ->and(array_map(fn (array $entry): array => [$entry['tool_call_id'], $entry['result']], $recovery['tool_results'] ?? []))
        ->toBe([['c', 'Tool call has no stored result, it may have run']])
        ->and(array_map(fn (array $entry): string => (string) $entry['reason'], $recovery['tool_approval_responses'] ?? []))
        ->toBe(['Tool call has no stored result, it may have run']);
});
