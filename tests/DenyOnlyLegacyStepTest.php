<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A decision is refused, or written whole: a step is never left with a
// decision recorded and then its resume refused. A step an earlier version
// parked, with a call approved and never started, is closed by a person's
// denial of any of its calls: the approved call is denied with it, in the
// same write, and none runs. A step whose offer record changed since it
// parked is closed the same way by a denial; an approval of it is refused
// before anything is written (OfferRecordBindingTest).

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'clock']);

    $this->ran = [];
    $ran = &$this->ran;
    foreach (['weather', 'clock'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('The '.$name.' tool.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, $name): string {
                $ran[] = $name.':'.$city;

                return $name.' done';
            }));
    }

    $this->requests = 0;
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $n = ++$requests;
        $output = $n === 1
            ? [
                ['id' => 'fc_a', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_a', 'name' => 'weather'],
                ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Lima"}', 'call_id' => 'call_b', 'name' => 'clock'],
            ]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]];

        $response = ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        // A streamed request is answered as a stream, so its text reaches
        // the run as the provider would send it.
        if (($request->data()['stream'] ?? false) === true && $n > 1) {
            return Http::response(denyLegacyTextStream($response), 200, ['Content-Type' => 'text/event-stream']);
        }

        return Http::response($response);
    });
});

/** `$response`, a single text message, as the server-sent events of a streamed response. */
function denyLegacyTextStream(array $response): string
{
    $item = $response['output'][0];
    $text = $item['content'][0]['text'];
    $events = [
        ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', 'content' => []]],
        ['type' => 'response.output_text.delta', 'output_index' => 0, 'item_id' => $item['id'], 'content_index' => 0, 'delta' => $text],
        ['type' => 'response.output_text.done', 'output_index' => 0, 'item_id' => $item['id'], 'content_index' => 0, 'text' => $text],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
        ['type' => 'response.completed', 'response' => $response],
    ];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type'].chr(10).'data: '.json_encode($event).chr(10).chr(10), $events));
}

function denyLegacySession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array<string, string> the paused step's approval id by call id */
function denyLegacyPark(): array
{
    $pending = denyLegacySession()->send('Weather in Paris, time in Lima?')->pendingApprovals();
    expect($pending)->toHaveCount(2);

    // In the order the model asked: weather (call_a), then clock (call_b).
    return ['call_a' => $pending[0]->approvalId, 'call_b' => $pending[1]->approvalId];
}

/** Edit the paused step's stored payload in place. */
function denyLegacyEdit(Closure $edit): void
{
    $row = denyLegacySession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->get()
        ->first(fn ($row): bool => ($row->payload['tool_approval_requests'] ?? []) !== []);
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($edit($row->payload))]);
}

/** The step as an earlier version parked it (no offer record), with call_a approved then and never started. */
function denyLegacyApprovedNotStarted(): array
{
    $ids = denyLegacyPark();
    denyLegacyEdit(function (array $payload): array {
        unset($payload[Thread::UNSUPPLIED_AT_PARK], $payload[Thread::PARK_MARK], $payload['harness_tool_names']);

        return $payload;
    });
    // The approval that version's decide() wrote, as it stored it.
    denyLegacySession()->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($ids['call_a'], true)])]);
    expect(denyLegacySession()->thread()->approvedIdsAwaitingRun())->toBe([$ids['call_a']]);

    return $ids;
}

/** @return array<string, list<mixed>> every stored outcome, by tool */
function denyLegacyOutcomes(): array
{
    $outcomes = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->get() as $row) {
        foreach (json_decode((string) $row->payload, true)['tool_results'] ?? [] as $result) {
            $outcomes[$result['tool_name']][] = $result['result'];
        }
    }

    return $outcomes;
}

it('closes a step an earlier version parked, a call of it approved and never started, when a person denies another call', function (string $how): void {
    $ids = denyLegacyApprovedNotStarted();
    Event::fake([ToolApproved::class, ToolDenied::class]);

    $deny = [new ToolApprovalResponse($ids['call_b'], false, 'No.')];
    match ($how) {
        'decide' => denyLegacySession()->decide($deny),
        'deny' => denyLegacySession()->deny($ids['call_b'], 'No.'),
        'streamed' => iterator_to_array(denyLegacySession()->streamDecision($deny), false),
    };

    // The approved call is denied with it, in the same write, by policy.
    expect($this->ran)->toBe([])
        ->and(denyLegacyOutcomes())->toBe(['weather' => [Session::UNVERIFIABLE_OFFER_REASON], 'clock' => ['No.']])
        ->and(denyLegacySession()->thread()->pendingApprovalIds())->toBe([])
        ->and(denyLegacySession()->thread()->approvedIdsAwaitingRun())->toBe([]);
    Event::assertNotDispatched(ToolApproved::class);
    expect(Event::dispatched(ToolDenied::class, fn (ToolDenied $event): bool => $event->decidedBy === 'policy'
        && $event->reason === Session::UNVERIFIABLE_OFFER_REASON))->toHaveCount(1);

    // Closed: a later resume runs nothing.
    denyLegacySession()->send('');
    expect($this->ran)->toBe([]);
})->with(['decide' => 'decide', 'deny' => 'deny', 'streamed' => 'streamed']);

it('refuses an approval, or a resume, of a step an earlier version parked with a call approved and never started, writing nothing', function (string $how): void {
    $ids = denyLegacyApprovedNotStarted();
    $rows = denyLegacySession()->thread()->storedMessages()->count();
    $sent = $this->requests;

    expect(fn () => match ($how) {
        'approve' => denyLegacySession()->approve($ids['call_b']),
        'resume' => denyLegacySession()->send(''),
    })->toThrow(RunNotPermitted::class, RunNotPermitted::OFFER_PROBE_REQUIRED);

    expect(denyLegacySession()->thread()->storedMessages()->count())->toBe($rows)
        ->and($this->requests)->toBe($sent)
        ->and($this->ran)->toBe([])
        ->and(denyLegacySession()->thread()->approvedIdsAwaitingRun())->toBe([$ids['call_a']]);
})->with(['approve' => 'approve', 'resume' => 'resume']);

it('records a denial of a step whose offer record changed since it parked, and closes the step with none of it run', function (string $how): void {
    $ids = denyLegacyPark();
    denyLegacyEdit(fn (array $payload): array => [...$payload, 'harness_tool_names' => ['weather', 'clock', 'extra']]);
    Event::fake([ToolApproved::class, ToolDenied::class]);

    $deny = [new ToolApprovalResponse($ids['call_b'], false, 'No.')];
    match ($how) {
        'decide' => denyLegacySession()->decide($deny),
        'streamed' => iterator_to_array(denyLegacySession()->streamDecision($deny), false),
    };

    // The denied call is answered as denied, the undecided one as core
    // answers an unanswered request, in one write; neither runs.
    expect($this->ran)->toBe([])
        ->and(denyLegacyOutcomes())->toBe(['weather' => ['No approval response provided'], 'clock' => ['No.']])
        ->and(denyLegacySession()->thread()->pendingApprovalIds())->toBe([])
        ->and($this->requests)->toBe(2);
    Event::assertNotDispatched(ToolApproved::class);
    // Each call announced denied once: the one the person denied, and the
    // one left undecided, answered as no person approved it.
    expect(Event::dispatched(ToolDenied::class)->map(fn (array $args): array => [$args[0]->tool, $args[0]->decidedBy])->sort()->values()->all())
        ->toBe([['clock', 'person'], ['weather', 'person']]);

    // Closed: a later resume runs nothing.
    denyLegacySession()->send('');
    expect($this->ran)->toBe([]);
})->with(['decide' => 'decide', 'streamed' => 'streamed']);
