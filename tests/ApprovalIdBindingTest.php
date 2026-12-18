<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Symfony\Component\Uid\Ulid;
use Tests\Fixtures\Participant;

// A decision binds only the call it was given for. An approval id an earlier
// step issued, asked again by a LATER step for another call (another tool,
// other arguments, or the same call id with other arguments), authorizes
// nothing there: whatever continues the run (deciding the step's other
// approvals, an empty send or stream, a streamed decision, a new turn), the
// later call does not run. The later step is either produced by the model
// (its approval id forced to collide) or recorded by the host.

require_once __DIR__.'/Support/FallbackFixtures.php';

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'search']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "weather:{$city}";

                return "Sunny in {$city}";
            }),
        (new Tool)->as('search')->for('Search.')->withStringParameter('query', 'Query')
            ->using(function (string $query) use (&$ran): string {
                $ran[] = "search:{$query}";

                return "Found {$query}";
            }),
    ]);

    // Non-streamed replies in order, then text; a streamed request gets text.
    $this->replies = [];
    $replies = &$this->replies;
    Http::fake(function (HttpRequest $request) use (&$replies) {
        if (($request->data()['stream'] ?? false) === true) {
            return Http::response(openaiStream('gpt-4o', 'Done.'), 200, ['Content-Type' => 'text/event-stream']);
        }

        return Http::response(array_shift($replies) ?? fakeOpenaiText('gpt-4o', 'Done.'));
    });
});

afterEach(function (): void {
    Str::createUlidsNormally();
});

/** @param  list<array{0: string, 1: string, 2: array<string, string>}>  $calls  [call id, tool, arguments] */
function reusedIdCallsReply(array $calls): array
{
    return ['id' => 'resp_bind', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => openaiUsage(),
        'output' => array_map(static fn (array $call): array => ['id' => 'fc_'.$call[0], 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode($call[2]), 'call_id' => $call[0], 'name' => $call[1]], $calls)];
}

function reusedIdSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Binding']))->session('chat');
}

/** The NEXT approval id core issues is `$approvalId`; every other id stays fresh. */
function reusedIdForceNextApprovalId(string $approvalId): void
{
    $armed = true;
    Str::createUlidsUsing(function () use (&$armed, $approvalId): Ulid {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 8) as $frame) {
            if ($armed && ($frame['class'] ?? null) === EventID::class && ($frame['args'][0] ?? null) === 'apr') {
                $armed = false;

                return new Ulid(substr($approvalId, strlen('apr_')));
            }
        }

        return new Ulid;
    });
}

/** The later step's two calls: the one reusing the old id, and one asked fresh. */
function reusedIdLaterCalls(string $variant): array
{
    return [
        'same tool, other arguments' => [['call_rome', 'weather', ['city' => 'Rome']], ['call_oslo', 'weather', ['city' => 'Oslo']]],
        'same call id and tool, other arguments' => [['call_paris', 'weather', ['city' => 'Rome']], ['call_oslo', 'weather', ['city' => 'Oslo']]],
        'other tool' => [['call_find', 'search', ['query' => 'secrets']], ['call_oslo', 'weather', ['city' => 'Oslo']]],
    ][$variant];
}

function reusedIdReusedRan(string $variant, array $ran): bool
{
    [$call] = reusedIdLaterCalls($variant);

    return in_array($call[1].':'.array_values($call[2])[0], $ran, true);
}

/**
 * Step 1 (weather Paris) parks on apr_1, is approved and runs. Then a later
 * step asks apr_1 again for another call, and a fresh approval for a second.
 *
 * @return array{0: string, 1: ?string} [the reused id, the fresh id or null]
 */
function reusedIdLaterStep(string $variant, string $source, Closure $replies): array
{
    $later = reusedIdLaterCalls($variant);
    $replies([reusedIdCallsReply([['call_paris', 'weather', ['city' => 'Paris']]])]);
    $first = reusedIdSession()->send('Weather in Paris?')->pendingApprovals();
    expect($first)->toHaveCount(1);
    $reused = $first[0]->approvalId;

    if ($source === 'model') {
        // The model answers the resumed step with the later calls; the first
        // approval id core issues for them collides with apr_1.
        $replies([reusedIdCallsReply($later)]);
        reusedIdForceNextApprovalId($reused);
        reusedIdSession()->decide([new ToolApprovalResponse($reused, true)]);
        Str::createUlidsNormally();
        $last = reusedIdSession()->thread()->storedMessages()->where('type', 'assistant')->get()->last();
        $issued = array_column($last->payload['tool_approval_requests'] ?? [], 'approval_id');
        expect($issued)->toContain($reused);
        $fresh = array_values(array_diff($issued, [$reused]))[0] ?? null;

        return [$reused, $fresh];
    }

    reusedIdSession()->decide([new ToolApprovalResponse($reused, true)]);
    $fresh = 'apr_'.Str::ulid();
    reusedIdSession()->thread()->record([new AssistantMessage('', array_map(
        static fn (array $call): ToolCall => new ToolCall($call[0], $call[1], $call[2]), $later),
        toolApprovalRequests: [new ToolApprovalRequest($reused, $later[0][0]), new ToolApprovalRequest($fresh, $later[1][0])])]);

    return [$reused, $fresh];
}

/** @return array<string, Closure(Session, string, ?string): void> */
function reusedIdContinuations(): array
{
    $approve = static fn (string ...$ids): array => array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids);

    return [
        'decide the other approval' => fn (Session $s, string $reused, ?string $fresh) => $s->decide($approve($fresh)),
        'streamDecision the other approval' => fn (Session $s, string $reused, ?string $fresh) => iterator_to_array($s->streamDecision($approve($fresh)), false),
        'decide both' => fn (Session $s, string $reused, ?string $fresh) => $s->decide($approve($reused, $fresh)),
        'streamDecision both' => fn (Session $s, string $reused, ?string $fresh) => iterator_to_array($s->streamDecision($approve($reused, $fresh)), false),
        'decide the reused id' => fn (Session $s, string $reused, ?string $fresh) => $s->decide($approve($reused)),
        'send an empty prompt' => fn (Session $s) => $s->send(''),
        'stream an empty prompt' => fn (Session $s) => iterator_to_array($s->stream(''), false),
        'send a new prompt' => fn (Session $s) => $s->send('Go on.'),
        'host-written approval of the reused id, then resume' => function (Session $s, string $reused): void {
            $s->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($reused, true)])]);
            $s->send('');
        },
    ];
}

/** The result recorded for the later call that reuses the old id, or null. */
function reusedIdOutcome(string $variant): ?string
{
    [$call] = reusedIdLaterCalls($variant);
    $outcome = null;
    foreach (reusedIdSession()->thread()->storedMessages()->where('type', 'tool_result')->orderBy('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            // The step-1 call shares the id in one variant; its result has its output.
            if (in_array($result['tool_call_id'] ?? null, [$call[0], 'fc_'.$call[0]], true) && ($result['result'] ?? null) !== 'Sunny in Paris') {
                $outcome = $result['result'] ?? null;
            }
        }
    }

    return $outcome;
}

it('never runs a later call that asks an approval id an earlier step was granted', function (string $source, string $variant, string $continuation): void {
    $replies = function (array $next): void {
        $this->replies = [...$this->replies, ...$next];
    };
    [$reused, $fresh] = reusedIdLaterStep($variant, $source, $replies);
    expect($fresh)->not->toBeNull()->and($this->ran)->toBe(['weather:Paris']);

    // While the later step waits, the reused id is not waiting on anyone.
    expect(reusedIdSession()->thread()->pendingApprovalIds())->not->toContain($reused);

    $refused = false;
    try {
        reusedIdContinuations()[$continuation](reusedIdSession(), $reused, $fresh);
    } catch (ApprovalNotPending) {
        $refused = true;
    }
    // The reused id is NO decision for the later call. A decision naming it is
    // refused with nothing written, and the run stays parked on the step's
    // other approval. A resume answers it as any undecided gated call ("No
    // approval response provided"); a new user turn ends it as it ends the
    // step's other undecided call. Never run, never continued past unanswered.
    expect($refused)->toBe(str_contains($continuation, 'both') || $continuation === 'decide the reused id');
    if ($refused) {
        expect(reusedIdOutcome($variant))->toBeNull()
            ->and(reusedIdSession()->thread()->pendingApprovalIds())->toBe([$fresh])
            ->and($this->ran)->toBe(['weather:Paris']);
    } else {
        expect(reusedIdOutcome($variant))->toBe($continuation === 'send a new prompt'
            ? 'Tool call was not run because a later step replaced it'
            : 'No approval response provided');
    }
    // And once more, as a plain resume.
    reusedIdSession()->send('');
    expect(reusedIdOutcome($variant))->not->toBeNull();

    expect(reusedIdReusedRan($variant, $this->ran))->toBeFalse()
        ->and(array_count_values($this->ran)['weather:Paris'])->toBe(1)
        // The step was resolved, not left alone: the fresh approval's call ran
        // exactly when it, and only it, was approved.
        ->and(in_array('weather:Oslo', $this->ran, true))->toBe(str_ends_with($continuation, 'the other approval'))
        ->and(reusedIdSession()->thread()->pendingApprovalIds())->toBe([]);
})->with(['model', 'host'])
    ->with(['same tool, other arguments', 'same call id and tool, other arguments', 'other tool'])
    ->with(array_keys(reusedIdContinuations()));
