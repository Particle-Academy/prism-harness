<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/ResultsByName.php';

// Providers that pair a result with its call by the tool's name. What a later
// approved call does in a conversation that holds two results for one call.

/** A step the application stored that asks for `pay` once for each of `$calls`, each as [id, who]. @return list<string> the ids of its questions */
function twiceStep(array ...$calls): array
{
    $ids = array_map(static fn (array $call): string => 'apr_'.$call[0].'_'.$call[1], $calls);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage(
        '',
        array_map(static fn (array $call): ToolCall => new ToolCall($call[0], 'pay', ['to' => $call[1]], $call[0]), $calls),
        [Thread::HOST_ROW => true],
        array_map(static fn (array $call, string $id): ToolApprovalRequest => new ToolApprovalRequest($id, $call[0], ToolApprovalRequest::ARGUMENTS_AS_SENT), $calls, $ids),
    )));

    return $ids;
}

/** A stored yes for each of `$approvals`. */
function twiceApproved(string ...$approvals): void
{
    payStore('tool_result', [Thread::RECORDS_STARTS => true, 'tool_results' => [], 'tool_approval_responses' => array_map(static fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $approvals)]);
}

function twiceResult(string $id, string $to, string $text): ToolResult
{
    return new ToolResult($id, 'pay', ['to' => $to], $text, $id);
}

/** The code `$do` is refused with, or null when it is not. */
function twiceRefused(Closure $do): ?string
{
    try {
        $told = $do();
    } catch (Throwable $failure) {
        $told = $failure;
    }

    return $told instanceof Throwable ? ($told instanceof HasErrorCode ? $told->code() : $told::class) : null;
}

it('refuses each turn that would run an approved call beside two results under one id, and reads what stands there after the call is answered', function (string $provider, bool $denied): void {
    byNameSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    twiceStep(['c1', 'ANN']);
    [$bob, $carol] = twiceStep(['c1', 'BOB'], ['c2', 'CAROL']);
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([twiceResult('c1', 'BOB', 'PAID BOB')])), 'run-earlier');
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([twiceResult('c1', 'ANN', 'FROM THE APP')])));
    twiceApproved($bob, $carol);

    expect(twiceRefused(fn () => paySession()->send('next')))->toBe('duplicate_tool_call_id')
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toBe([]);

    $answered = $denied
        ? twiceRefused(static fn (): ?Throwable => payAnswer('decide()', [[$carol, false]]))
        : twiceRefused(static fn () => paySession()->thread()->record([new ToolResultMessage([twiceResult('c2', 'CAROL', 'DONE BY HAND')])]));
    expect($answered)->toBeNull()
        ->and(twiceRefused(fn () => paySession()->send('go on')))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount($denied ? 2 : 1);

    twiceApproved(...twiceStep(['c3', 'DAVE']));
    $refused = twiceRefused(fn () => paySession()->send('and now'));

    // The turn that carried out the denial stored the output of the call again
    // as the harness's own, and that is then the call's only result. A result
    // stored by hand leaves both as they are.
    expect($refused)->toBe($denied ? null : 'duplicate_tool_call_id')
        ->and($this->paid)->toBe($denied ? ['DAVE'] : [])
        ->and($this->requests)->toHaveCount($denied ? 3 : 1);
    if ($denied) {
        expect(json_encode(end($this->requests)))->toContain('PAID DAVE')->toContain('PAID BOB')->not->toContain('FROM THE APP');
    }
})->with(['gemini', 'vertex', 'ollama'])->with(['a denial' => [true], 'a result stored by hand' => [false]]);

it('refuses each later approved call once one record() stored two results for a call, also after a denial', function (string $provider): void {
    byNameSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    twiceApproved(...twiceStep(['c1', 'ANN']));

    expect(twiceRefused(static fn () => paySession()->thread()->record([new ToolResultMessage([twiceResult('c1', 'ANN', 'FIRST'), twiceResult('c1', 'ANN', 'SECOND')])])))->toBeNull()
        // Nothing would run: the turn goes out with what is stored.
        ->and(twiceRefused(fn () => paySession()->send('next')))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(json_encode(end($this->requests)))->toContain('FIRST')->toContain('SECOND');

    [$bob] = twiceStep(['c2', 'BOB']);
    twiceApproved($bob);
    foreach (['more', 'again'] as $prompt) {
        expect(twiceRefused(fn () => paySession()->send($prompt)))->toBe('duplicate_tool_call_id')
            ->and($this->paid)->toBe([])
            ->and($this->requests)->toHaveCount(1);
    }

    // The denied call does not run and this turn goes out. The next approved call is refused again.
    expect(twiceRefused(static fn (): ?Throwable => payAnswer('decide()', [[$bob, false]])))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(2);

    twiceApproved(...twiceStep(['c3', 'DAVE']));
    expect(twiceRefused(fn () => paySession()->send('and now')))->toBe('duplicate_tool_call_id')
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(2);
})->with(['gemini', 'vertex', 'ollama']);

it('runs nothing while the first of two calls of a subagent that no longer needs approval has no answer', function (string $provider): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.gemini.api_key', 'sk-test');
    config()->set('prism.providers.vertex', ['project_id' => 'p', 'region' => 'us-central1', 'access_token' => 'sk-test']);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'ollama' ? 'm' : 'gemini-3-pro');
    config()->set('prism-harness.agent.modes.child', ['system_prompt' => 'You are the helper.', 'tools' => [], 'requires_approval' => [], 'skills' => [], 'max_steps' => 2]);
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'helper']);
    config()->set('prism-harness.agent.modes.chat.subagents', ['helper' => ['description' => 'Helps.', 'mode' => 'child', 'max_steps' => 2]]);
    $this->paid = $this->parent = $this->child = [];
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to): string {
        $this->paid = [...$this->paid, $to];

        return "PAID {$to}";
    }));
    $calls = [['helper', ['task' => 'Task one.']], ['helper', ['task' => 'Task two.']], ['pay', ['to' => 'CAROL']]];
    Http::fake(function (Request $request) use ($provider, $calls) {
        $raw = (string) $request->body();
        $isChild = str_contains($raw, 'You are the helper.');
        $asks = ! $isChild && $this->parent === [];
        $isChild ? $this->child = [...$this->child, $raw] : $this->parent = [...$this->parent, $raw];

        return Http::response($provider === 'ollama'
            ? ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $asks ? '' : 'done', ...($asks ? ['tool_calls' => array_map(static fn (array $call): array => ['function' => ['name' => $call[0], 'arguments' => $call[1]]], $calls)] : [])], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => $asks ? array_map(static fn (array $call): array => ['functionCall' => ['name' => $call[0], 'args' => $call[1]]], $calls) : [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });

    [$one, $two, $carol] = payAsk();
    expect($this->paid)->toBe([])->and($this->child)->toBe([])->and($this->parent)->toHaveCount(1);

    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    app()->forgetInstance(ModeRegistry::class);

    foreach ([
        static fn (): ?Throwable => payAnswer('decide()', [[$two, true], [$carol, true]]),
        static fn () => paySession()->send(''),
    ] as $turn) {
        expect(twiceRefused($turn))->toBe('duplicate_tool_call_id')
            ->and($this->paid)->toBe([])
            ->and($this->child)->toBe([])
            ->and($this->parent)->toHaveCount(1);
    }

    // Every call has an answer now: the denied one does not start, the approved ones do, once.
    expect(twiceRefused(static fn (): ?Throwable => payAnswer('decide()', [[$one, false]])))->toBeNull()
        ->and($this->paid)->toBe(['CAROL'])
        ->and($this->child)->toHaveCount(1)
        ->and($this->child[0])->toContain('Task two.')->not->toContain('Task one.')
        ->and($this->parent)->toHaveCount(2)
        ->and($this->parent[1])->toContain('PAID CAROL')->toContain('User denied tool execution');
})->with(['gemini', 'vertex', 'ollama']);
