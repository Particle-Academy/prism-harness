<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A run writes back only the session fields it changed itself. What another
// request or a tool stores in the session while the model answers stands when
// the run has ended. The tools that ran are counted by the tools themselves.

function stateDuringRunSession(): Session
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
    $mode = ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9];
    config()->set('prism-harness.agent.modes', [
        'wide' => [...$mode, 'tools' => ['pay', 'wipe', 'narrow'], 'requires_approval' => ['pay']],
        'narrow' => [...$mode, 'tools' => ['pay'], 'requires_approval' => ['pay']],
        'narrower' => [...$mode, 'tools' => ['narrow'], 'requires_approval' => []],
    ]);
    config()->set('prism-harness.agent.default', 'wide');
    $this->ran = [];
    $test = $this;
    foreach (['pay', 'wipe', 'narrow'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name): string {
            $test->ran[] = $name;
            if ($name === 'narrow') {
                stateDuringRunSession()->usingMode('narrow');
            }

            return 'ok';
        }));
    }
    // The tool each reply calls, null for a text reply; and what another
    // request does while the model gives that reply.
    $this->replies = [];
    $this->meanwhile = [];
    $this->requests = 0;
    Http::fake(function (Request $request) use ($test) {
        $n = $test->requests++;
        if (isset($test->meanwhile[$n])) {
            ($test->meanwhile[$n])();
        }
        $name = $test->replies[$n] ?? null;
        $item = $name === null
            ? ['id' => 'm'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]
            : ['id' => 'fc_'.$n, 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_'.$n, 'name' => $name, 'arguments' => '{}'];
        $response = ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if ((json_decode($request->body(), true)['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [
            ['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ...($name === null ? [['type' => 'response.output_text.delta', 'item_id' => 'm'.$n, 'output_index' => 0, 'content_index' => 0, 'delta' => 'done']] : [
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_'.$n, 'output_index' => 0, 'delta' => '{}'],
                ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_'.$n, 'output_index' => 0, 'arguments' => '{}'],
            ]),
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $response],
        ];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

/** Takes one turn of the given form. */
function stateDuringRunTurn(string $form, ?string $approvalId): void
{
    match ($form) {
        'send' => stateDuringRunSession()->send('go'),
        'stream' => iterator_to_array(stateDuringRunSession()->stream('go'), false),
        'streamSteps' => iterator_to_array(stateDuringRunSession()->streamSteps('go'), false),
        'decide' => stateDuringRunSession()->decide([new ToolApprovalResponse((string) $approvalId, true)]),
        'streamDecision' => iterator_to_array(stateDuringRunSession()->streamDecision([new ToolApprovalResponse((string) $approvalId, true)]), false),
    };
}

it('keeps the session fields another request stores while the model answers, and the next turn follows them', function (string $form, bool $switches): void {
    stateDuringRunSession()->usingMode('wide');
    $resumes = in_array($form, ['decide', 'streamDecision'], true);
    $approvalId = null;
    if ($resumes) {
        $this->replies = ['pay'];
        $approvalId = stateDuringRunSession()->send('start')->pendingApprovals()[0]->approvalId;
    }
    $at = $this->requests;
    $switched = 0;
    $this->meanwhile[$at] = function () use (&$switched, $switches): void {
        $switched++;
        if ($switches) {
            stateDuringRunSession()->usingMode('narrow');
        }
    };
    stateDuringRunTurn($form, $approvalId);
    $this->replies[$this->requests] = 'wipe';
    try {
        stateDuringRunSession()->send('next');
    } catch (Throwable) {
        // A reply naming a tool the mode does not offer is refused.
    }

    expect($switched)->toBe(1)
        ->and(stateDuringRunSession()->mode())->toBe($switches ? 'narrow' : 'wide')
        ->and($this->ran)->toBe([...($resumes ? ['pay'] : []), ...($switches ? [] : ['wipe'])]);
})->with(['send', 'stream', 'streamSteps', 'decide', 'streamDecision'])->with(['switched' => [true], 'not switched' => [false]]);

it('keeps the last value written to a session field during one run', function (): void {
    stateDuringRunSession()->usingMode('wide');
    $this->replies = ['wipe'];
    $this->meanwhile = [fn () => stateDuringRunSession()->usingMode('narrow'), fn () => stateDuringRunSession()->usingMode('narrower')];
    stateDuringRunSession()->send('go');

    // The mode the first switch left has no such tool.
    expect($this->requests)->toBe(2)->and($this->ran)->toBe([])
        ->and(stateDuringRunSession()->mode())->toBe('narrower');
});

it('keeps a field a tool of the run stored, unless another request stored it later', function (?string $later, string $kept): void {
    stateDuringRunSession()->usingMode('wide');
    $this->replies = ['narrow'];
    if ($later !== null) {
        $this->meanwhile[1] = fn () => stateDuringRunSession()->usingMode($later);
    }
    stateDuringRunSession()->send('go');

    expect($this->ran)->toBe(['narrow'])->and(stateDuringRunSession()->mode())->toBe($kept);
})->with(['the tool alone' => [null, 'narrow'], 'another request later' => ['narrower', 'narrower']]);

it('keeps the other fields stored during a run, and records the run as completed', function (): void {
    stateDuringRunSession()->usingMode('wide')->usingProvider('openai')->usingModel('gpt-4o')->usingMaxSteps(9);
    $this->meanwhile = [fn () => stateDuringRunSession()->usingProvider('anthropic')->usingModel('other')->usingMaxSteps(2)];
    stateDuringRunSession()->send('go');
    $after = stateDuringRunSession();

    expect([$after->mode(), $after->provider(), $after->model(), $after->maxSteps()])->toBe(['wide', 'anthropic', 'other', 2])
        ->and($after->run()['status'] ?? null)->toBe('completed')
        ->and($after->run()['model'] ?? null)->toBe('gpt-4o');
});

it('does not bring back the state a session was asked to forget during a run', function (string $form): void {
    stateDuringRunSession()->usingMode('narrow')->usingMaxSteps(2);
    $this->meanwhile = [fn () => stateDuringRunSession()->forget()];
    stateDuringRunTurn($form, null);
    $after = stateDuringRunSession();

    expect([$after->mode(), $after->maxSteps()])->toBe([null, null])
        ->and($after->run()['status'] ?? null)->toBe('completed');
})->with(['send', 'stream']);

it('does not bring back an earlier run when a session read before it sets a field', function (): void {
    $before = stateDuringRunSession();
    expect($before->run())->toBeNull();
    stateDuringRunSession()->send('go');
    $before->usingMode('narrow');

    expect(stateDuringRunSession()->run()['status'] ?? null)->toBe('completed')
        ->and(stateDuringRunSession()->mode())->toBe('narrow');
});

it('gains no tool and loses no approval from the default mode when the state is forgotten during a run', function (string $form, string $called): void {
    config()->set('prism-harness.agent.modes.open', ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9, 'tools' => ['pay', 'wipe'], 'requires_approval' => []]);
    config()->set('prism-harness.agent.default', 'open');
    stateDuringRunSession()->usingMode('narrow');
    $this->replies = [$called];
    $this->meanwhile = [fn () => stateDuringRunSession()->forget()];
    try {
        stateDuringRunTurn($form, null);
    } catch (Throwable) {
        // A reply naming a tool the mode does not offer is refused.
    }

    expect($this->requests)->toBeGreaterThan(0)->and($this->ran)->toBe([])
        ->and(stateDuringRunSession()->mode())->toBeNull();

    // The default mode counts from the next run. One that follows an open
    // approval still offers only what the paused step was offered.
    stateDuringRunSession()->send('next');
    $this->replies = [$this->requests => 'wipe'];
    stateDuringRunSession()->send('last');

    expect($this->ran)->toBe(['wipe']);
})->with(['send', 'stream', 'streamSteps'])->with(['a tool only the default offers' => 'wipe', 'a tool only this mode asks for' => 'pay']);

it('takes the stored mode, model and provider in every turn of one session object', function (string $form, string $meanwhile): void {
    $mode = config('prism-harness.agent.modes.wide');
    config()->set('prism-harness.agent.modes.careful', [...$mode, 'requires_approval' => ['pay', 'wipe']]);
    config()->set('prism-harness.agent.default', 'careful');
    $kept = stateDuringRunSession()->usingMode('wide')->usingProvider('openai')->usingModel('gpt-4.1');
    $answers = in_array($form, ['decide', 'streamDecision'], true);
    $this->replies = [$answers ? 'pay' : null, 'wipe'];
    $pending = $kept->send('start')->pendingApprovals();
    $yes = [new ToolApprovalResponse($answers ? $pending[0]->approvalId : '', true)];

    // The object holds a copy of the state when another request changes it.
    expect([$kept->mode(), $kept->provider(), $kept->model()])->toBe(['wide', 'openai', 'gpt-4.1']);
    if ($meanwhile === 'forget()') {
        stateDuringRunSession()->forget();
    } else {
        stateDuringRunSession()->usingMode($meanwhile)->usingModel('gpt-4.1-mini');
    }
    try {
        match ($form) {
            'send' => $kept->send('go'),
            'sendStructured' => $kept->sendStructured('go', new ObjectSchema('answer', 'An answer.', [new StringSchema('text', 'Its text.')], ['text'])),
            'stream' => iterator_to_array($kept->stream('go'), false),
            'streamSteps' => iterator_to_array($kept->streamSteps('go'), false),
            'decide' => $kept->decide($yes),
            'streamDecision' => iterator_to_array($kept->streamDecision($yes), false),
        };
    } catch (Throwable) {
        // A reply naming a tool the mode does not offer is refused, and the
        // faked answer of a structured turn is a plain text.
    }
    $sent = json_decode((string) Http::recorded()[1][0]->body(), true);
    $asked = [];
    foreach (stateDuringRunSession()->thread()->messages() as $message) {
        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
            $asked[] = $message->toolCalls[0]->name;
        }
    }

    expect($this->ran)->toBe($answers ? ['pay'] : [])
        // `sendStructured()` ends with `StructuredSchemaViolation` when a tool call waits for an approval, so it stores no question.
        ->and($asked)->toBe([...($answers ? ['pay'] : []), ...($meanwhile === 'narrow' || $form === 'sendStructured' ? [] : ['wipe'])])
        ->and(array_column($sent['tools'] ?? [], 'name'))->toBe($meanwhile === 'narrow' ? ['pay'] : ['pay', 'wipe', 'narrow'])
        ->and($sent['model'])->toBe($meanwhile === 'forget()' ? 'gpt-4o' : 'gpt-4.1-mini');
})->with(['send', 'sendStructured', 'stream', 'streamSteps', 'decide', 'streamDecision'])->with(['narrow', 'careful', 'forget()']);
