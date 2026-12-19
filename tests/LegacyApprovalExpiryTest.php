<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// Approvals stored by earlier releases carry no marker. On a tool with a
// parameter named `input` or `raw`, core cannot tell a real call from one an
// earlier version stored unparsed under that name, so the approval expires:
// the call does not run, and the model is told to call again.
//
// The rows in Fixtures/legacy-approvals were written by the RELEASED
// prism-harness 0.26.4 (on prism 0.151.1) and 0.26.5 (on prism 0.152.0),
// through Session::send() and Session::stream(). Each test enters through
// Session::approve() or deny(), as an application resuming them would.

const LEGACY_EXPIRED = 'was recorded by an earlier version and has expired';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['translate']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['translate']);

    $this->received = [];
    $received = &$this->received;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('translate')->for('Translate.')->withStringParameter('input', 'Text')
            ->using(function (string $input) use (&$received): string {
                $received[] = $input;

                return 'Bonjour';
            }),
    ]);
});

/**
 * @return array{approval_id: string, provider: string, rows: list<array{type: string, payload: array<string, mixed>}>}
 */
function legacyFixture(string $name): array
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/legacy-approvals/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    $fixture['provider'] = str_contains((string) ($fixture['transport'] ?? ''), 'anthropic') ? 'anthropic' : 'openai';

    return $fixture;
}

/**
 * A fresh session whose thread holds the fixture's rows exactly as stored.
 *
 * @param  array{provider: string, rows: list<array{type: string, payload: array<string, mixed>}>}  $fixture
 * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $edit
 */
function legacySession(array $fixture, ?callable $edit = null): Session
{
    config()->set('prism-harness.agent.provider', $fixture['provider']);
    config()->set('prism-harness.agent.model', $fixture['provider'] === 'anthropic' ? 'claude-test' : 'gpt-4o');

    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ($fixture['rows'] as $index => $row) {
        $payload = $row['type'] === 'assistant' && $edit !== null ? $edit($row['payload']) : $row['payload'];
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $payload]);
    }

    // As another worker would: the thread is read back from the database.
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');
}

/** @return array<string, mixed> */
function legacyUsage(): array
{
    return ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
}

/** @return array<string, mixed> */
function openAiText(string $id): array
{
    return ['id' => $id, 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => legacyUsage(), 'output' => [
        ['id' => 'msg_'.$id, 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]],
    ]];
}

/** @return array<string, mixed> */
function openAiCall(string $id, string $callId, string $arguments): array
{
    return ['id' => $id, 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => legacyUsage(), 'output' => [
        ['id' => 'fc_'.$id, 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => $callId, 'name' => 'translate'],
    ]];
}

/** @return array<string, mixed> */
function anthropicText(): array
{
    return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

/** The text of every tool result the thread now stores. */
function legacyToolResults(Session $session): string
{
    return (string) json_encode($session->thread()->storedMessages()->where('type', 'tool_result')->get()->pluck('payload')->all());
}

it('expires the unparsed call 0.26.4 stored instead of running it with that text', function (): void {
    $fixture = legacyFixture('v0.26.4-streamed-truncated-input');
    Http::fakeSequence()->push(anthropicText());

    $session = legacySession($fixture);
    $session->approve($fixture['approval_id']);

    expect($this->received)->toBe([])
        ->and(legacyToolResults($session))->toContain(LEGACY_EXPIRED)
        ->and(legacyToolResults($session))->not->toContain('Par');
})->skip(fn (): bool => legacyCoreRefusesItsContent(), 'This core refuses to send the step back; see the recovery tests below.');

/** Whether the installed core refuses to send back the stored content 0.26.4 kept for an unparsed call (it does from 0.156.2). */
function legacyCoreRefusesItsContent(): bool
{
    return InstalledVersions::satisfies(new VersionParser, 'particle-academy/prism', '>=0.156.2');
}

/** Every stored row as [position, type, payload], oldest first. */
function legacyRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()
        ->map(fn ($row): array => [(int) $row->position, $row->type, json_decode((string) $row->payload, true)])->all();
}

/** The error code a turn ended with, or the class of a failure without one. */
function legacyFailure(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

it('refuses a decision on the unparsed call 0.26.4 stored, with a code, and runs nothing, on a core that will not send its content back', function (string $decision): void {
    $fixture = legacyFixture('v0.26.4-streamed-truncated-input');
    Http::fakeSequence()->push(anthropicText());

    $session = legacySession($fixture);

    expect(legacyFailure(fn () => $session->{$decision}($fixture['approval_id'])))->toBe('unreplayable_stored_content')
        ->and($this->received)->toBe([]);
})->with(['approve', 'deny'])->skip(fn (): bool => ! legacyCoreRefusesItsContent(), 'This core sends the step back; see the expiry tests above.');

it('recovers the step 0.26.4 stored for an unparsed call, then sends without it and runs nothing', function (): void {
    $fixture = legacyFixture('v0.26.4-streamed-truncated-input');
    Http::fake(['*' => Http::response(anthropicText())]);

    $session = legacySession($fixture);
    $before = legacyRows();

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()))->toBe([
        ['thread_id' => $session->thread()->getKey(), 'session_key' => $session->key(), 'position' => 2, 'call_ids' => ['toolu_1']],
    ]);

    $rows = legacyRows();
    $recovery = $rows[count($before)][2];
    $recovery['unreplayable']['recovered_at'] = 'AT';
    $reason = 'Tool call was not run because its step cannot be replayed: its stored content does not match its calls';
    expect(array_slice($rows, 0, count($before)))->toBe($before)
        ->and($recovery)->toBe([
            'tool_results' => [['tool_call_id' => 'toolu_1', 'tool_name' => 'translate', 'args' => ['input' => '{"city": "Par'], 'result' => $reason,
                'tool_call_result_id' => null, 'artifacts' => [], 'code' => 'recovered_unreplayable']],
            'tool_approval_responses' => [['approval_id' => $fixture['approval_id'], 'approved' => false, 'reason' => $reason, 'code' => 'recovered_unreplayable']],
            'harness_answers_step' => ['position' => 2],
            'recovery_denial' => ['code' => 'recovered_unreplayable'],
            'unreplayable' => ['reason' => 'stored_content_mismatch', 'recovered_at' => 'AT', 'position' => 2],
            'harness' => true,
        ]);

    expect($session->send('Again?')->text())->toBe('Done.')
        ->and($this->received)->toBe([]);
    Http::assertSent(fn (Request $request): bool => ! str_contains((string) $request->body(), 'toolu_1')
        && str_contains((string) $request->body(), 'Again?'));
})->skip(fn (): bool => ! legacyCoreRefusesItsContent(), 'This core sends the step back, so nothing marks it.');

it('expires once an approval an earlier release stored on a real call, then asks again and runs the new approval once', function (string $name): void {
    $fixture = legacyFixture($name);
    Http::fakeSequence()
        ->push(openAiCall('resp_2', 'call_2', '{"input":"Hello"}'))
        ->push(openAiText('resp_3'));

    $session = legacySession($fixture);
    $paused = $session->approve($fixture['approval_id']);

    expect($this->received)->toBe([])
        ->and(legacyToolResults($session))->toContain(LEGACY_EXPIRED)
        ->and($paused->pendingApprovals())->toHaveCount(1);

    app()->forgetInstance(PrismHarness::class);
    $again = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');
    $again->approve($paused->pendingApprovals()[0]);

    expect($this->received)->toBe(['Hello']);
})->with(['v0.26.4-genuine-input', 'v0.26.5-genuine-input']);

it('treats a marker it does not recognise as none', function (mixed $marker): void {
    $fixture = legacyFixture('v0.26.5-genuine-input');
    Http::fakeSequence()->push(openAiText('resp_2'));

    $session = legacySession($fixture, function (array $payload) use ($marker): array {
        $payload['tool_approval_requests'][0]['arguments_format'] = $marker;

        return $payload;
    });
    $session->approve($fixture['approval_id']);

    expect($this->received)->toBe([])
        ->and(legacyToolResults($session))->toContain(LEGACY_EXPIRED);
    // No float: the payload column is JSON written with json_encode(), which
    // stores 1.0 as 1, so a float never reaches the stored row.
})->with(['a string' => '1', 'zero' => 0, 'a future version' => 99, 'true' => true]);

it('leaves a denied legacy approval denied', function (): void {
    $fixture = legacyFixture('v0.26.4-streamed-truncated-input');
    Http::fakeSequence()->push(anthropicText());

    $session = legacySession($fixture);
    $session->deny($fixture['approval_id']);

    expect($this->received)->toBe([])
        ->and(legacyToolResults($session))->not->toContain(LEGACY_EXPIRED);
})->skip(fn (): bool => legacyCoreRefusesItsContent(), 'This core refuses to send the step back; see the recovery tests above.');
