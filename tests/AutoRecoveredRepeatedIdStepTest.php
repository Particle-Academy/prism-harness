<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// A stored step whose calls share an id is no longer sent: before a turn
// reads the conversation it is marked recovered, with ONE appended row and
// no stored row rewritten, and the conversation continues. Every assertion
// reads the request bytes, the calls that ran or the stored rows.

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
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    Http::fakeSequence()
        ->push(['id' => 'resp_ar', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => array_map(fn (string $city): array => [
                'id' => $sent = ReleasedSteps::sent('w'), 'type' => 'function_call', 'status' => 'completed',
                'arguments' => json_encode(['city' => $city]), 'call_id' => $sent, 'name' => 'weather',
            ], ['Paris', 'Oslo']), 'usage' => $usage])
        ->whenEmpty(Http::response(['id' => 'resp_ar_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_ar', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
});

function autoRecoveredSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<string> the body of every request sent after the first */
function autoRecoveredLaterBodies(): array
{
    return array_values(array_map(fn (array $pair): string => $pair[0]->body(), array_slice(Http::recorded(fn (Request $request): bool => true)->all(), 1)));
}

/** @return list<array<string, mixed>> the payload of each recovery row */
function autoRecoveredMarks(): array
{
    $marks = [];
    foreach (autoRecoveredSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        if (is_array($row->payload) && isset($row->payload['unreplayable'])) {
            $marks[] = $row->payload['unreplayable'];
        }
    }

    return $marks;
}

/** @return array<string, list<string>> each call's distinct outcomes, by city */
function autoRecoveredOutcomes(): array
{
    $outcomes = [];
    foreach (autoRecoveredSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        $message = $row->toPrismMessage();
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $outcomes[$result->args['city'] ?? '?'][] = (string) $result->result;
            }
        }
    }

    return array_map(fn (array $results): array => array_values(array_unique($results)), $outcomes);
}

it('no longer sends a stored step whose calls share an id: it is marked recovered once and the conversation continues', function (string $resume): void {
    $pending = ReleasedSteps::pending((function (): Session {
        autoRecoveredSession()->send('Weather in Paris and Oslo?');
        ReleasedSteps::stored();

        return autoRecoveredSession();
    })());
    expect($pending)->toHaveCount(2);

    if ($resume === 'decide') {
        // An approval of a call that shares its id with another call of its
        // step throws ApprovalNotPending. Call `send('')` to go on.
        expect(fn () => autoRecoveredSession()->decide(array_map(fn ($request) => new ToolApprovalResponse($request->approvalId, true), $pending)))->toThrow(ApprovalNotPending::class)
            ->and($this->ran)->toBe([]);
    }
    $text = autoRecoveredSession()->send($resume === 'decide' ? '' : 'Never mind.')->text();
    $next = autoRecoveredSession()->send('And tomorrow?')->text();

    $bodies = autoRecoveredLaterBodies();
    expect($text)->toBe('Done.')
        ->and($next)->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and($bodies)->toHaveCount(2)
        ->and(array_filter($bodies, fn (string $body): bool => str_contains($body, '"call_id":"w"')))->toBe([])
        ->and(array_filter($bodies, fn (string $body): bool => str_contains($body, '"function_call')))->toBe([])
        ->and(array_column(autoRecoveredMarks(), 'reason'))->toBe(['repeated_call_id'])
        ->and(autoRecoveredOutcomes())->toBe([
            'Paris' => ['Tool call was not run because another call in this step has the same id'],
            'Oslo' => ['Tool call was not run because another call in this step has the same id'],
        ]);
})->with(['decide', 'a new message']);
