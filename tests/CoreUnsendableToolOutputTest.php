<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\UnserialisableResult;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolPolicy;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolOutput;
use Tests\Fixtures\Participant;

/*
 * A tool whose output has no JSON form, of the two kinds the harness does not
 * wrap itself: a tool subclass with state of its own, and a tool that runs
 * concurrently. Core classifies every result it runs (particle-academy/prism
 * 0.157), so the model is told the tool failed, with the fixed text, and the
 * run carries on. Entered at send(), with the next request read off the wire.
 *
 * Needs core 0.157: on 0.156 core does not classify such a result, and the run
 * ends with the coded refusal instead. Skipped BY NAME on an older core, never
 * silently; composer.json allows core ^0.156, so a run resolved to 0.156
 * reports these tests as skipped.
 */

const CORE_UNSENDABLE_SKIP = 'Needs particle-academy/prism 0.157: core 0.156 does not turn a tool result with no JSON form into the fixed failure text.';

class CoreUnsendableStatefulTool extends Tool
{
    public string $note = 'state of its own';
}

function coreUnsendableMissing(): bool
{
    return ! method_exists(CallsTools::class, 'withSendableOutput');
}

function coreUnsendableReply(bool $toolCall): string
{
    return (string) json_encode(['id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $toolCall ? [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'x']]] : [['type' => 'text', 'text' => 'done']],
        'stop_reason' => $toolCall ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

it('tells the model a tool whose output has no JSON form failed, with the fixed text, and the run carries on', function (string $kind, string $route): void {
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    // In-process, so the call runs under the test; core takes the same
    // classify step for every driver.
    config()->set('concurrency.default', 'sync');

    $tool = $kind === 'stateful' ? new CoreUnsendableStatefulTool : new Tool;
    $tool->as('lookup')->for('Look up')->withStringParameter('q', 'Q')->using(fn (string $q): string => "bad \xB1\x31");
    if ($kind === 'concurrent') {
        $tool->concurrent();
    }
    app(ToolRegistry::class)->registerMany([$tool]);

    if ($route === 'authorized') {
        config()->set('prism-harness.agent.authorize_tools', true);
        app()->forgetInstance(ToolAuthorizer::class);
        app()->forgetInstance(AgentRuntime::class);
        Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    }
    if ($route === 'policy-gated') {
        config()->set('prism-harness.agent.modes.chat.requires_approval', ['lookup']);
        app(AgentRuntime::class)->setToolPolicy(ToolPolicy::fromArray(['revision' => 'r1', 'allow' => [['tool' => 'lookup']], 'honor' => true]));
    }

    Http::preventStrayRequests();
    Http::fakeSequence()->push(coreUnsendableReply(true))->push(coreUnsendableReply(false));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->send('go');

    $requests = Http::recorded()->all();
    expect($requests)->toHaveCount(2);
    $sent = [];
    foreach (json_decode((string) $requests[1][0]->body(), true)['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $sent[] = $block['content'];
            }
        }
    }

    expect($sent)->toBe([UnserialisableResult::MESSAGE])
        ->and((string) $requests[1][0]->body())->not->toContain('bad ');
})->with(['stateful', 'concurrent'])
    ->with(['bare', 'authorized', 'policy-gated'])
    ->skip(fn (): bool => coreUnsendableMissing(), CORE_UNSENDABLE_SKIP);

/**
 * Every function_call_output an OpenAI request carried, by call id, oldest
 * request first.
 *
 * @return list<array<string, string>>
 */
function coreUnsendableOutputsSent(): array
{
    $sent = [];
    foreach (Http::recorded()->all() as [$request]) {
        $outputs = [];
        foreach (json_decode((string) $request->body(), true)['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call_output') {
                $outputs[(string) $item['call_id']] = (string) $item['output'];
            }
        }
        $sent[] = $outputs;
    }

    return $sent;
}

it('keeps each approved call of a step with its own result, the next request and the stored turn alike', function (string $kind, string $value): void {
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    config()->set('concurrency.default', 'sync');

    $ran = ['search' => 0, 'weather' => 0];
    $tool = fn (): Tool => $kind === 'stateful' ? new CoreUnsendableStatefulTool : new Tool;
    $search = $tool()->as('search')->for('Search.')->withStringParameter('query', 'Query')
        ->using(function (string $query) use (&$ran): string {
            $ran['search']++;

            return 'The game is at 3pm';
        });
    $weather = $tool()->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran, $value): string|ToolOutput {
            $ran['weather']++;

            return match ($value) {
                'text that is not UTF-8' => "bad \xB1\x31",
                'a resource' => new ToolOutput('bad', [new Artifact('d', 'text/plain', ['r' => fopen('php://memory', 'r')])]),
                default => (function (): ToolOutput {
                    // A value that holds itself.
                    $metadata = ['x' => 1];
                    $metadata['self'] = &$metadata;

                    return new ToolOutput('bad', [new Artifact('d', 'text/plain', $metadata)]);
                })(),
            };
        });
    if ($kind === 'concurrent') {
        $search->concurrent();
        $weather->concurrent();
    }
    app(ToolRegistry::class)->registerMany([$search, $weather]);

    $fixture = fn (string $name): string => (string) file_get_contents(__DIR__.'/Fixtures/openai/'.$name.'.json');
    Http::preventStrayRequests();
    Http::fakeSequence()->push($fixture('tool-calls'))->push($fixture('after-tools'))->push($fixture('text-reply'));
    $session = fn () => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');

    $pending = $session()->send('What time is the game, and do I need a coat?')->pendingApprovals();
    expect($pending)->toHaveCount(2);

    $session()->decide(array_map(fn (ToolApprovalRequest $request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $pending));
    // The next turn replays the step from the stored thread.
    $session()->send('Thanks.');

    $search = 'call_AZkZynIOpPQwJ4fyZETY4eTP';
    $weather = 'call_huHZrdh8RFUy8a8Uqbb2qV1x';
    $expected = [$search => 'The game is at 3pm', $weather => UnserialisableResult::MESSAGE];
    $sent = coreUnsendableOutputsSent();

    expect($ran)->toBe(['search' => 1, 'weather' => 1])
        ->and($sent)->toHaveCount(3)
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected);
})->with(['stateful', 'concurrent'])
    ->with(['text that is not UTF-8', 'a resource', 'a value that holds itself'])
    ->skip(fn (): bool => coreUnsendableMissing(), CORE_UNSENDABLE_SKIP);
