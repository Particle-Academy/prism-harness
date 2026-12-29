<?php

declare(strict_types=1);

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

// The thread replays each call's own result. In a step whose call ids
// repeat, results that share a call id but not their arguments are different
// calls' results, so a later one never replaces an earlier one.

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
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')->using(fn (string $city): string => "Noon in {$city}"),
    ]);

    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    $call = function (string $name, string $city): array {
        $sent = ReleasedSteps::sent('w');

        return ['id' => $sent, 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode(['city' => $city]), 'call_id' => $sent, 'name' => $name];
    };
    // Each reply is built when it is requested, so a test can choose the ids
    // it carries (see ReleasedSteps).
    $n = 0;
    Http::fake(function () use (&$n, $call, $usage) {
        $n++;
        if ($n === 1) {
            return Http::response(['id' => 'resp_r', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [$call('weather', 'Paris'), $call('clock', 'Rome'), $call('clock', 'Oslo')], 'usage' => $usage]);
        }

        return Http::response(['id' => 'resp_r_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_r', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]);
    });
});

function replayOwnSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

it('no longer sends a step whose call ids repeat, and each call keeps its one stored result', function (): void {
    // The step as the release that kept repeated ids stored it.
    replayOwnSession()->send('Weather in Paris, time in Rome and Oslo?');
    ReleasedSteps::stored();
    $pending = ReleasedSteps::pending(replayOwnSession());
    // An approval of a call that shares its id with another call of its step
    // throws ApprovalNotPending.
    expect(fn () => replayOwnSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)]))->toThrow(ApprovalNotPending::class);
    expect(replayOwnSession()->send('Again?')->text())->toBe('Done.');

    $replayed = [];
    foreach (replayOwnSession()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $replayed[] = $result->toolName.' '.($result->args['city'] ?? '?');
            }
        }
    }
    $replayed = array_values(array_unique($replayed));
    sort($replayed);

    $stored = [];
    foreach (replayOwnSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        $message = $row->toPrismMessage();
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $stored[] = $result->toolName.' '.($result->args['city'] ?? '?');
            }
        }
    }
    $stored = array_values(array_unique($stored));
    sort($stored);

    expect($replayed)->toBe([])
        ->and($stored)->toBe(['clock Oslo', 'clock Rome', 'weather Paris'])
        ->and($this->ran)->toBe([]);
});

it('refuses such a step when it is received: nothing is stored, no gated call runs, and the next send works', function (): void {
    $code = ReleasedSteps::asGiven(fn (): ?string => ReleasedSteps::failure(fn () => replayOwnSession()->send('Weather in Paris, time in Rome and Oslo?')));

    expect($code)->toBe('duplicate_tool_call_id')
        ->and(replayOwnSession()->thread()->storedMessages()->count())->toBe(0);

    expect(replayOwnSession()->send('Again?')->text())->toBe('Done.')
        ->and(replayOwnSession()->thread()->storedMessages()->pluck('type')->all())->toBe(['user', 'assistant']);
});
