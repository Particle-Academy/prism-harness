<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// An application changes a mode under the name it has while a run of that
// mode goes on: the tool "wipe" needs approval from then on. The run keeps the
// mode it began with, and the next run has the change. To stop the calls of
// the run itself, the session is switched to another mode, or the run is
// cancelled. The change is made by the first call of a reply, and the second
// call of the same reply is "wipe". The tools count their own runs.
//
// A named agent has modes of its own: a change to the application's other
// modes does not reach it, one made in its own registry does.

/** The mode "work", with these tools asking for approval. */
function sameNameMode(array $asks): array
{
    return ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9, 'tools' => ['change', 'back', 'wipe'], 'requires_approval' => $asks];
}

/** A session of its own for every use, as another request would have. */
function sameNameSession(?string $agent = null): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->forAgent($agent)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Whether the mode of that name asks for "wipe" now, as a run that begins now reads it. */
function sameNameAsks(string $mode, ?string $agent = null): bool
{
    return app(ModeRegistry::class)->forAgent($agent)->resolve($mode)->needsApproval('wipe');
}

/** Takes one turn; how many questions are open after it. */
function sameNameTurn(string $form, ?RunContext $run = null, ?string $agent = null): int
{
    if ($form === 'stream') {
        iterator_to_array(sameNameSession($agent)->stream('go', context: $run), false);
    } else {
        sameNameSession($agent)->send('go', context: $run);
    }
    $questions = 0;
    foreach (sameNameSession($agent)->thread()->storedMessages()->where('type', 'assistant')->get() as $row) {
        $questions += count($row->payload['tool_approval_requests'] ?? []);
    }

    return $questions;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes', ['work' => sameNameMode([]), 'careful' => sameNameMode(['wipe'])]);
    config()->set('prism-harness.agent.default', 'work');
    config()->set('prism-harness.agents', ['support' => ['owner' => 'support', 'default' => 'work', 'modes' => ['work' => sameNameMode([])]]]);
    $this->ran = [];
    // Whether the mode asked before the change and after it.
    $this->asks = [];
    // What the application does besides, right after the change.
    $this->then = static fn (): null => null;
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('change')->for('change')->using(function () use ($test): string {
        $test->ran[] = 'change';
        $test->asks[] = sameNameAsks('work');
        app(ModeRegistry::class)->register('work', sameNameMode(['wipe']));
        $test->asks[] = sameNameAsks('work');
        ($test->then)();

        return 'ok';
    }));
    app(ToolRegistry::class)->register((new Tool)->as('wipe')->for('wipe')->using(function () use ($test): string {
        $test->ran[] = 'wipe';

        return 'ok';
    }));
    app(ToolRegistry::class)->register((new Tool)->as('back')->for('back')->using(function () use ($test): string {
        $test->ran[] = 'back';
        sameNameSession()->usingMode('work');

        return 'ok';
    }));
    // The tools each reply calls, none for a text.
    $this->replies = [];
    $this->sent = [];
    Http::fake(function (Request $request) use ($test) {
        $n = count($test->sent);
        $test->sent[] = $request->body();
        $items = [];
        foreach ($test->replies[$n] ?? [] as $at => $name) {
            $items[] = ['id' => "fc_{$n}_{$at}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$n}_{$at}", 'name' => $name, 'arguments' => '{}'];
        }
        $items = $items !== [] ? $items : [['id' => 'm'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];
        $reply = ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if ((json_decode($request->body(), true)['stream'] ?? false) !== true) {
            return Http::response($reply);
        }
        $events = [['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]]];
        foreach ($items as $index => $item) {
            $events = [...$events, ...($item['type'] === 'message' ? [['type' => 'response.output_text.delta', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => 'done']] : [
                ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']],
                ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']],
            ]), ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item]];
        }
        $events[] = ['type' => 'response.completed', 'response' => $reply];

        return Http::response(implode('', array_map(static fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

dataset('same name turns', ['send', 'stream']);

it('uses a mode changed under its own name from the next run on', function (string $form): void {
    // The rest of this reply and the next reply of the same run.
    $this->replies = [['change', 'wipe'], ['wipe'], [], ['wipe']];
    $during = sameNameTurn($form);

    expect($this->asks)->toBe([false, true])
        ->and($this->ran)->toBe(['change', 'wipe', 'wipe'])
        ->and($during)->toBe(0)
        ->and($this->sent)->toHaveCount(3);

    $after = sameNameTurn($form);

    expect($this->ran)->toBe(['change', 'wipe', 'wipe'])
        ->and($after)->toBe(1)
        ->and($this->sent)->toHaveCount(4);
})->with('same name turns');

it('stops the calls of the run when the session is switched to another mode that asks', function (string $form): void {
    $this->replies = [['change', 'wipe'], ['wipe']];
    $this->then = static fn () => sameNameSession()->usingMode('careful');
    $questions = sameNameTurn($form);

    expect($this->asks)->toBe([false, true])
        ->and(sameNameAsks('careful'))->toBeTrue()
        ->and($this->ran)->toBe(['change'])
        ->and($this->sent)->toHaveCount(2)
        ->and($this->sent[1])->toContain("Not run: wipe now needs a person's approval.")
        // The reply after it asks.
        ->and($questions)->toBe(1);
})->with('same name turns');

it('has the rules the run began with again when the session is switched back to the first name', function (string $form): void {
    $this->replies = [['change', 'wipe', 'back', 'wipe'], [], ['wipe']];
    $this->then = static fn () => sameNameSession()->usingMode('careful');
    $during = sameNameTurn($form);

    // The first call of "wipe" did not run, the one behind the switch back did.
    expect($this->asks)->toBe([false, true])
        ->and(sameNameAsks('work'))->toBeTrue()
        ->and($this->ran)->toBe(['change', 'back', 'wipe'])
        ->and(substr_count($this->sent[1], "Not run: wipe now needs a person's approval."))->toBe(1)
        ->and($during)->toBe(0);

    // The next run has the change.
    expect(sameNameTurn($form))->toBe(1)
        ->and($this->ran)->toBe(['change', 'back', 'wipe'])
        ->and($this->sent)->toHaveCount(3);
})->with('same name turns');

it('stops the calls of the run when the run is cancelled', function (string $form): void {
    $this->replies = [['change', 'wipe'], ['wipe']];
    $run = RunContext::root('same-name', new RunBudget(9));
    $this->then = static fn () => $run->ledger->cancel();
    $error = null;
    try {
        sameNameTurn($form, $run);
    } catch (RunNotPermitted $error) {
        // The application is told that the run was cancelled.
    }

    expect($error)->not->toBeNull()
        ->and($this->asks)->toBe([false, true])
        ->and($this->ran)->toBe(['change'])
        ->and($this->sent)->toHaveCount(1);

    // The next run has the change.
    expect(sameNameTurn($form))->toBe(1)
        ->and($this->ran)->toBe(['change'])
        ->and($this->sent)->toHaveCount(2);
})->with('same name turns');

/** Give the named agent the tools of its mode. "change" does what the application does in the run. */
function sameNameAgentTools(object $test, Closure $change): void
{
    foreach (['wipe' => static fn (): null => null, 'back' => static fn (): null => null, 'change' => $change] as $name => $does) {
        app(ToolRegistry::class)->forAgent('support')->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name, $does): string {
            $test->ran[] = $name;
            $does();

            return 'ok';
        }), 'support');
    }
}

it('does not reach a named agent with a change to the application\'s other modes', function (string $form): void {
    sameNameAgentTools($this, static fn (): null => null);
    $this->replies = [['wipe'], [], ['wipe'], []];
    expect(sameNameTurn($form, agent: 'support'))->toBe(0)
        ->and($this->ran)->toBe(['wipe']);

    app(ModeRegistry::class)->register('work', sameNameMode(['wipe']));
    config()->set('prism-harness.agents.support.modes.work', sameNameMode(['wipe']));

    expect(sameNameAsks('work'))->toBeTrue()
        ->and(sameNameTurn($form, agent: 'support'))->toBe(0)
        ->and($this->ran)->toBe(['wipe', 'wipe'])
        ->and($this->sent)->toHaveCount(4);
})->with('same name turns');

it('uses a mode replaced in the registry of a named agent from the next run on', function (string $form): void {
    sameNameAgentTools($this, static fn () => app(ModeRegistry::class)->forAgent('support')->replace('work', sameNameMode(['wipe']), 'support', 'support'));
    $this->replies = [['change', 'wipe'], [], ['wipe']];
    expect(sameNameAsks('work', 'support'))->toBeFalse()
        ->and(sameNameTurn($form, agent: 'support'))->toBe(0)
        ->and(sameNameAsks('work', 'support'))->toBeTrue()
        ->and($this->ran)->toBe(['change', 'wipe']);

    expect(sameNameTurn($form, agent: 'support'))->toBe(1)
        ->and($this->ran)->toBe(['change', 'wipe'])
        ->and($this->sent)->toHaveCount(3);
})->with('same name turns');
