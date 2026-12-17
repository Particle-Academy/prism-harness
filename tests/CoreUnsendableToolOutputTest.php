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
 * silently; the harness floor is ^0.157 for this release.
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
