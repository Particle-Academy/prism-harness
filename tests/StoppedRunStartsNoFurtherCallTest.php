<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A run that is cancelled or out of time starts no further call of the reply
// it is in, also when nobody has to approve the call. The model reads that it
// did not run. The tool counts its own runs.

const STOPPED_BEFORE = 'Not run: this run was stopped before this call was started. Call the tool again if it is still needed.';

function haltedSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $mode = ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9, 'requires_approval' => []];
    config()->set('prism-harness.agent.modes', [
        'chat' => [...$mode, 'tools' => ['note'], 'subagents' => ['helper' => ['description' => 'Helps.', 'mode' => 'child', 'max_steps' => 2]]],
        'child' => [...$mode, 'tools' => []],
    ]);
    config()->set('prism-harness.agent.default', 'chat');
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    $this->ran = [];
    // What happens once, inside the first call or while its policy is asked.
    $this->inTool = null;
    $this->inPolicy = null;
    $test = $this;
    Gate::define(ToolAuthorizer::ABILITY, static fn (?Participant $user, Session $session, Tool $tool): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (?Participant $user, Session $session, Tool $tool, array $arguments) use ($test): bool {
        [$once, $test->inPolicy] = [$test->inPolicy, null];
        if ($once !== null) {
            $once();
        }

        return true;
    });
    app(ToolRegistry::class)->register((new Tool)->as('note')->for('Note.')->withStringParameter('what', 'What')->using(function (string $what) use ($test): string {
        $test->ran[] = $what;
        [$once, $test->inTool] = [$test->inTool, null];
        if ($once !== null) {
            $once();
        }

        return 'noted '.$what;
    }));
    // The calls of the first reply; every later reply is a text.
    $this->calls = [['note', '{"what":"one"}'], ['note', '{"what":"two"}'], ['note', '{"what":"three"}']];
    $this->sent = [];
    Http::fake(function (Request $request) use ($test) {
        $test->sent[] = $request->body();
        $items = [];
        foreach ($test->calls as $at => [$name, $arguments]) {
            $items[] = ['id' => 'fc_'.$at, 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_'.$at, 'name' => $name, 'arguments' => $arguments];
        }
        $test->calls = [];
        $text = '{"answer":"done"}';
        $items = $items !== [] ? $items : [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]];
        $reply = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if ((json_decode($request->body(), true)['stream'] ?? false) !== true) {
            return Http::response($reply);
        }
        $events = [['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]]];
        foreach ($items as $index => $item) {
            $events = [...$events, ...($item['type'] === 'message' ? [['type' => 'response.output_text.delta', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => $text]] : [
                ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']],
                ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']],
            ]), ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item]];
        }
        $events[] = ['type' => 'response.completed', 'response' => $reply];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

function haltedRun(string $form, ?int $seconds = null): RunContext
{
    return RunContext::root('halted', new RunBudget(9, str_ends_with($form, 'capped') ? 1000.0 : null, $seconds, 100),
        ['openai' => ['gpt-4o' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 300]]]);
}

/** Takes one turn of the given form; the class of the error the application gets, or null. */
function haltedTurn(string $form, RunContext $run): ?string
{
    try {
        match (true) {
            str_starts_with($form, 'sendStructured') => haltedSession()->sendStructured('go', new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer']), context: $run),
            str_starts_with($form, 'stream') => iterator_to_array(haltedSession()->stream('go', context: $run), false),
            default => haltedSession()->send('go', context: $run),
        };
    } catch (Throwable $told) {
        return $told::class;
    }

    return null;
}

/** @return array<string, string> what the next turn tells the model of each call, by call id */
function haltedTold(): array
{
    haltedSession()->send('again');
    $sent = test()->sent;

    return array_column(array_filter(json_decode((string) end($sent), true)['input'], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');
}

dataset('halted turns', ['send', 'send, capped', 'sendStructured', 'stream', 'stream, capped']);

it('starts no further call once the first one cancelled the run', function (string $form): void {
    $run = haltedRun($form);
    $this->inTool = fn () => $run->ledger->cancel('the person closed the window');
    $error = haltedTurn($form, $run);

    expect($this->ran)->toBe(['one'])->and($error)->toBe(RunNotPermitted::class)->and($this->sent)->toHaveCount(1)
        ->and(haltedTold())->toBe(['call_0' => 'noted one', 'call_1' => STOPPED_BEFORE, 'call_2' => STOPPED_BEFORE])
        ->and($this->ran)->toBe(['one']);
})->with('halted turns');

it('starts no call once the run was cancelled while a policy was asked about the first one', function (string $form): void {
    $run = haltedRun($form);
    $this->inPolicy = fn () => $run->ledger->cancel();
    $error = haltedTurn($form, $run);

    expect($this->ran)->toBe([])->and($error)->toBe(RunNotPermitted::class)->and($this->sent)->toHaveCount(1)
        ->and(haltedTold())->toBe(['call_0' => STOPPED_BEFORE, 'call_1' => STOPPED_BEFORE, 'call_2' => STOPPED_BEFORE])
        ->and($this->ran)->toBe([]);
})->with('halted turns');

it('starts no further call once the time of the run is over', function (string $form, string $during): void {
    $run = haltedRun($form, 3);
    $this->{$during} = function () use ($run): void {
        while ($run->ledger->elapsedSeconds() < 3) {
            usleep(50_000);
        }
    };
    $error = haltedTurn($form, $run);

    expect($this->ran)->toBe($during === 'inTool' ? ['one'] : [])->and($error)->toBe(RunNotPermitted::class)->and($this->sent)->toHaveCount(1)
        ->and(array_slice(haltedTold(), 1))->toBe(['call_1' => STOPPED_BEFORE, 'call_2' => STOPPED_BEFORE]);
})->with([
    'send, during a call' => ['send', 'inTool'],
    'send, during a policy' => ['send', 'inPolicy'],
    'sendStructured, during a call' => ['sendStructured', 'inTool'],
    'stream, during a call' => ['stream', 'inTool'],
]);

it('runs every call of a run that is not stopped', function (string $form): void {
    $error = haltedTurn($form, haltedRun($form, 600));

    expect($this->ran)->toBe(['one', 'two', 'three'])->and($error)->toBeNull()->and($this->sent)->toHaveCount(2)
        ->and(haltedTold())->toBe(['call_0' => 'noted one', 'call_1' => 'noted two', 'call_2' => 'noted three']);
})->with('halted turns');

it('leaves a subagent the stopped run did not start to its own check', function (): void {
    $this->calls = [['note', '{"what":"one"}'], ['helper', '{"task":"help"}']];
    $run = haltedRun('send');
    $this->inTool = fn () => $run->ledger->cancel();
    $error = haltedTurn('send', $run);

    expect($this->ran)->toBe(['one'])->and($error)->toBe(RunNotPermitted::class)->and($this->sent)->toHaveCount(1);

    $told = haltedTold();
    expect($told['call_1'])->not->toBe(STOPPED_BEFORE)
        ->and($told['call_1'])->toContain('cancelled');
});
