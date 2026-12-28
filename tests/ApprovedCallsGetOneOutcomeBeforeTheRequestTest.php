<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A person approved a call, and the run that continues does not have its tool:
// the turn names other tools, nothing registers it any more, or the
// authorizer refuses it. The call gets its one outcome before the request goes
// out, and the approval does not wait until the tool is back. The provider
// here refuses a request that holds a call without a result, as OpenAI does.
// Read from the requests, the stored rows and the tools' own counts.

const MISSING_TEXT = 'Tool call was not run because its tool is not offered';

function missingSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Which way the turns go: the five that build a request of their own. */
function missingWay(string $way): void
{
    if ($way === 'step stream') {
        config()->set('prism-harness.agent.modes.child', ['system_prompt' => 'A child.', 'tools' => [], 'skills' => [], 'max_steps' => 1]);
        config()->set('prism-harness.agent.modes.chat.subagents', ['run_child' => ['description' => 'Run a child.', 'mode' => 'child', 'max_steps' => 1]]);
    }
    if ($way === 'capped stream') {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    }
}

/**
 * One turn; null, or what it threw.
 *
 * @param  list<string>|null  $tools
 */
function missingTurn(string $way, string $prompt, ?array $tools = null): ?string
{
    try {
        match ($way) {
            'send' => missingSession()->send($prompt, $tools),
            'structured' => missingSession()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']), $tools),
            default => iterator_to_array(missingSession()->stream($prompt, $tools), false),
        };
    } catch (Throwable $thrown) {
        return $thrown::class.': '.$thrown->getMessage();
    }

    return null;
}

/** @param  list<string>  $names */
function missingRegister(object $test, array $names): void
{
    app()->forgetInstance(ToolRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    foreach ($names as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name): string {
            $test->ran[] = $name;

            return "{$name} done";
        }));
    }
}

/**
 * The model asks for these tools, and the person decides each.
 *
 * @param  array<string, bool|string|null>  $decisions  by tool: true, a reason to deny, false for a denial without one, or null for none
 * @return array<string, string> the approval id of each
 */
function missingAsked(object $test, array $decisions): array
{
    $test->calls = array_keys($decisions);
    expect(missingTurn('send', 'go'))->toBeNull();
    $requests = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload'), true)['tool_approval_requests'];
    $ids = array_combine(array_keys($decisions), array_column($requests, 'approval_id'));
    $responses = [];
    foreach (array_filter($decisions, fn (bool|string|null $decision): bool => $decision !== null) as $tool => $decision) {
        $responses[] = new ToolApprovalResponse($ids[$tool], $decision === true, is_string($decision) ? $decision : null);
    }
    if ($responses !== []) {
        missingSession()->thread()->record([new ToolResultMessage([], $responses)]);
    }

    return $ids;
}

/** @return list<string> every stored result of a call of this tool, once each */
function missingStored(string $tool = 'pay'): array
{
    return DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload')
        ->flatMap(fn (string $payload): array => array_filter(json_decode($payload, true)['tool_results'] ?? [], fn (array $result): bool => $result['tool_name'] === $tool))
        ->pluck('result')->unique()->values()->all();
}

/** @return array<string, string> what the last request answers each call with, by call id */
function missingRead(object $test): array
{
    return array_column(array_filter(end($test->requests)['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'ship', 'look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'ship']);
    $this->ran = [];
    $this->requests = [];
    // The tools the next reply calls.
    $this->calls = [];
    missingRegister($this, ['pay', 'ship', 'look']);
    $test = $this;
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode($request->body(), true);
        $ids = fn (string $type): array => array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === $type), 'call_id');
        if (array_diff($ids('function_call'), $ids('function_call_output')) !== []) {
            return Http::response(['error' => ['message' => 'No tool output found for a function call.', 'type' => 'invalid_request_error']], 400);
        }
        [$calls, $test->calls] = [$test->calls, []];
        $output = array_map(fn (string $name): array => ['id' => "fc_{$name}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$name}", 'name' => $name, 'arguments' => '{}'], $calls)
            ?: [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{"title":"done"}', 'annotations' => []]]]];
        $response = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'delta' => '{"title":"done"}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $output[0]],
            ['type' => 'response.completed', 'response' => $response]];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

it('answers an approved call whose tool this run does not have before the request goes out, and never runs it later', function (string $way, string $gone, string $prompt): void {
    missingWay($way);
    $yes = new ToolApprovalResponse(missingAsked($this, ['pay' => true])['pay'], true);
    $tools = null;
    if ($gone === 'not in the list') {
        $tools = ['look'];
    } elseif ($gone === 'not registered') {
        missingRegister($this, ['ship', 'look']);
    } else {
        $offers = false;
        config()->set('prism-harness.agent.authorize_tools', true);
        Gate::define(ToolAuthorizer::ABILITY, function (?Participant $user, Session $session, Tool $tool) use (&$offers): bool {
            return $offers || $tool->name() !== 'pay';
        });
        app()->forgetInstance(ToolAuthorizer::class);
        app()->forgetInstance(AgentRuntime::class);
    }

    expect(missingTurn($way, $prompt, $tools))->toBeNull()
        ->and(missingRead($this))->toBe(['call_pay' => MISSING_TEXT])
        ->and($this->ran)->toBe([]);

    // The tool is back.
    $offers = true;
    missingRegister($this, ['pay', 'ship', 'look']);
    foreach (['', 'later'] as $next) {
        expect(missingTurn($way, $next))->toBeNull();
    }
    expect(fn () => missingSession()->decide([$yes]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([])
        ->and(missingRead($this))->toBe(['call_pay' => MISSING_TEXT])
        ->and(missingStored())->toBe([MISSING_TEXT]);
})->with(['send', 'structured', 'stream', 'step stream', 'capped stream'])
    ->with(['not in the list', 'not registered', 'refused by the authorizer'])
    ->with(['no message' => '', 'a message' => 'next']);

it('runs the approved call whose tool is there once, and answers the other', function (string $way): void {
    missingWay($way);
    missingAsked($this, ['pay' => true, 'ship' => true]);

    expect(missingTurn($way, '', ['ship']))->toBeNull()
        ->and(missingTurn($way, 'later'))->toBeNull()
        ->and($this->ran)->toBe(['ship'])
        ->and(missingRead($this))->toEqualCanonicalizing(['call_pay' => MISSING_TEXT, 'call_ship' => 'ship done']);
})->with(['send', 'structured', 'stream', 'step stream', 'capped stream']);

it('keeps the reason a person gave for a denial as the call\'s outcome, whether or not its tool is offered', function (string $gone, string|false $reason): void {
    missingAsked($this, ['pay' => $reason]);
    if ($gone === 'the mode has no such tool') {
        config()->set('prism-harness.agent.modes.chat.tools', ['ship', 'look']);
        app()->forgetInstance(ModeRegistry::class);
        app()->forgetInstance(AgentRuntime::class);
        expect(app(ModeRegistry::class)->resolve('chat')->tools)->toBe(['ship', 'look']);
    }

    // Without a reason two texts are right, and both say that the call did not
    // run. Stored: its tool is not offered. Sent: the person's no, as the
    // core's docs, "Human in the loop", say: "An explicit denial without a
    // reason produces `User denied tool execution`".
    expect(missingTurn('send', '', $gone === 'not in the list' ? ['look'] : null))->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(missingRead($this))->toBe(['call_pay' => $reason ?: 'User denied tool execution'])
        ->and(missingStored())->toBe([$reason ?: MISSING_TEXT]);
})->with(['not in the list', 'the mode has no such tool'])->with(['a reason' => 'Not on production.', 'no reason' => false]);

it('closes a call nobody decided when a message goes out without its tool', function (): void {
    $approval = missingAsked($this, ['pay' => null])['pay'];

    expect(missingTurn('send', 'next', ['look']))->toBeNull()
        ->and(missingRead($this))->toBe(['call_pay' => MISSING_TEXT]);

    expect(fn () => missingSession()->decide([new ToolApprovalResponse($approval, true)]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([])
        ->and(missingRead($this))->toBe(['call_pay' => MISSING_TEXT]);
});

it('never says a call that was started was not run', function (): void {
    $approval = missingAsked($this, ['pay' => true])['pay'];
    $thread = DB::table('harness_thread_messages')->value('thread_id');
    $step = (int) DB::table('harness_thread_messages')->where('type', 'assistant')->value('position');
    DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'position' => (int) DB::table('harness_thread_messages')->max('position') + 1, 'type' => 'tool_result', 'run_id' => 'run_other',
        'payload' => json_encode(['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => 'fc_pay', 'tool_name' => 'pay', 'approval_id' => $approval], 'harness_answers_step' => ['position' => $step]]),
        'created_at' => now(), 'updated_at' => now()]);

    expect(missingTurn('send', 'next', ['look']))->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(missingRead($this))->toBe(['call_pay' => 'Tool call has no stored result, it may have run'])
        ->and(json_encode(missingStored()))->not->toContain('was not run');
});

it('stores nothing and keeps the approval when the tools of a run cannot be built', function (): void {
    missingAsked($this, ['pay' => true]);
    $rows = DB::table('harness_thread_messages')->count();
    app()->forgetInstance(ToolRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    app(ToolRegistry::class)->registerFactory('pay', fn (): Tool => throw new RuntimeException('The vault is closed.'));

    expect(missingTurn('send', 'next'))->toContain('The vault is closed.')
        ->and($this->requests)->toHaveCount(1)
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows);

    missingRegister($this, ['pay', 'ship', 'look']);

    expect(missingTurn('send', ''))->toBeNull()
        ->and($this->ran)->toBe(['pay'])
        ->and(missingRead($this))->toBe(['call_pay' => 'pay done']);
});
