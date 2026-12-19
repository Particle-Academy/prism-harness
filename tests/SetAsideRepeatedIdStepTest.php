<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\StepsSetAside;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A step stored before its calls' ids were checked can hold calls that share
// an id, and a provider can refuse every later request that replays it. A
// host sets such a step aside: the step and what was recorded for it are left
// out of every later request, each row is kept with a mark saying so, an event
// reports it, and none of the step's calls runs, then or after.
//
// The rows in Fixtures/repeated-id-steps were written by the RELEASED
// prism-harness 0.26.11 (on prism 0.156.0) through Session::send().

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);

    $this->ran = [];
    $this->requests = [];
    $ran = &$this->ran;
    $requests = &$this->requests;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);

    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_n', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]);
    });
});

/**
 * A fresh session whose thread holds the fixture's rows exactly as stored.
 *
 * @return array{session: Session, fixture: array<string, mixed>}
 */
function setAsideSession(string $name): array
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/repeated-id-steps/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    $provider = str_starts_with((string) $fixture['transport'], 'anthropic') ? 'anthropic' : 'openai';
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-test' : 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.requires_approval', str_contains($name, 'gated-parked') ? ['weather'] : []);

    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ($fixture['rows'] as $index => $row) {
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $row['payload']]);
    }

    // As another worker would: the thread is read back from the database.
    app()->forgetInstance(PrismHarness::class);

    return ['session' => app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat'), 'fixture' => $fixture];
}

/** Every tool call id, tool use id or tool result id a request body carries. */
function setAsideWireCallIds(array $body): array
{
    $ids = [];
    foreach ($body['input'] ?? [] as $item) {
        if (in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)) {
            $ids[] = $item['type'].':'.$item['call_id'];
        }
    }
    foreach ($body['messages'] ?? [] as $message) {
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) {
                $ids[] = $block['type'].':'.($block['id'] ?? $block['tool_use_id']);
            }
        }
    }

    return $ids;
}

/** Every text a request body sends from the conversation, in order (the mode's system prompt aside). */
function setAsideWireTexts(array $body): array
{
    $texts = [];
    foreach ([...($body['input'] ?? []), ...($body['messages'] ?? [])] as $item) {
        foreach (is_array($item['content'] ?? null) ? $item['content'] : [['text' => $item['content'] ?? null]] as $part) {
            if (is_string($part['text'] ?? null) && ! in_array($item['role'] ?? null, ['system', 'developer'], true)) {
                $texts[] = ($item['role'] ?? '?').':'.$part['text'];
            }
        }
    }

    return $texts;
}

dataset('stored repeated-id steps', [
    'an OpenAI step parked for approval' => ['v0.26.11-openai-gated-parked', [2], ['user:Weather in Paris and Rome?', 'user:Again?']],
    'an OpenAI step whose calls ran' => ['v0.26.11-openai-ungated-finished', [2, 3], ['user:Weather in Paris and Rome?', 'assistant:Done.', 'user:Again?']],
    'an Anthropic step parked for approval' => ['v0.26.11-anthropic-gated-parked', [2], ['user:Weather in Paris and Rome?', 'user:Again?']],
]);

it('sets a stored repeated-id step aside, and the next send leaves it out', function (string $name, array $positions, array $texts): void {
    ['session' => $session] = setAsideSession($name);
    Event::fake([StepsSetAside::class]);

    expect($session->setAsideRepeatedIdSteps())->toBe(1);

    expect($session->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and(count($this->requests))->toBe(1)
        ->and(setAsideWireCallIds($this->requests[0]))->toBe([])
        ->and(setAsideWireTexts($this->requests[0]))->toBe($texts);

    Event::assertDispatched(StepsSetAside::class, fn (StepsSetAside $event): bool => $event->sessionKey === $session->key() && $event->positions === [2]);
})->with('stored repeated-id steps');

it('keeps every row of a set-aside step, marked, with what it held', function (string $name, array $positions): void {
    ['session' => $session, 'fixture' => $fixture] = setAsideSession($name);

    $session->setAsideRepeatedIdSteps();

    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    foreach ($rows as $row) {
        $payload = json_decode((string) $row->payload, true);
        $original = $fixture['rows'][$row->position - 1];
        if (in_array((int) $row->position, $positions, true)) {
            expect($row->type)->toBe($original['type'])
                ->and($payload['harness_set_aside'])->toBe(['reason' => 'repeated_call_id', 'step' => 2, 'payload' => $original['payload']])
                ->and($payload['tool_calls'] ?? [])->toBe([])
                ->and($payload['tool_results'] ?? [])->toBe([])
                ->and($payload['tool_approval_requests'] ?? [])->toBe([])
                ->and($payload['tool_approval_responses'] ?? [])->toBe([]);
        } else {
            expect($payload)->toBe($original['payload']);
        }
    }
    expect($rows)->toHaveCount(count($fixture['rows']));
})->with('stored repeated-id steps');

it('runs no call of a set-aside step when its approvals are answered afterwards', function (string $name, bool $approved): void {
    ['session' => $session, 'fixture' => $fixture] = setAsideSession($name);
    $approvals = array_column($fixture['rows'][1]['payload']['tool_approval_requests'], 'approval_id');

    $session->setAsideRepeatedIdSteps();

    try {
        $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, $approved), $approvals));
    } catch (Throwable) {
        // Refused or answered: either way nothing may run.
    }

    expect($this->ran)->toBe([]);
    foreach ($this->requests as $body) {
        expect(setAsideWireCallIds($body))->toBe([]);
    }
})->with(['v0.26.11-openai-gated-parked', 'v0.26.11-anthropic-gated-parked'])->with(['approved' => [true], 'denied' => [false]]);

it('sets nothing aside, and dispatches nothing, when no step repeats an id', function (): void {
    ['session' => $session] = setAsideSession('v0.26.11-openai-gated-parked');
    $session->setAsideRepeatedIdSteps();
    Event::fake([StepsSetAside::class]);
    $before = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all();

    expect($session->setAsideRepeatedIdSteps())->toBe(0)
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all())->toBe($before);

    Event::assertNotDispatched(StepsSetAside::class);
});
