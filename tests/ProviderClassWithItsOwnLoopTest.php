<?php

declare(strict_types=1);

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\StartedToolCalls;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\ResponseBuilder as StructuredBuilder;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder as TextBuilder;
use Prism\Prism\Text\Step as TextStep;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Tests\Fixtures\Participant;

// A provider class of the application can run the tool calls of a reply
// itself, without core's own loop, which checks the ids of a step before it
// runs one of its calls. When the ids of such a step are empty or equal, the
// turn ends with an error after its tools ran. The next turn has to tell the
// model what they did, and so it has when the class ends with an error of its
// own. Judged by the tools' own record, and by the messages
// the provider class is given.

/** Answers the first turn with its steps, whose calls it runs itself, and every later one with a text. */
final class OwnLoopProvider extends Provider
{
    /** @var list<list<ToolCall>> the steps to come */
    public array $steps = [];

    /** Whether the tools get their arguments by position. */
    public bool $byPosition = false;

    /** Whether the class goes on when a tool throws. */
    public bool $catches = true;

    /** @var array<int, Tool> the tools of the running request */
    public array $offered = [];

    /** @var list<array<int, object>> the messages of every request */
    public array $given = [];

    /** @param array<int, Tool> $tools */
    private function run(array $tools, ToolCall $call): ToolResult
    {
        $this->offered = $tools;
        foreach ($tools as $tool) {
            if ($tool->name() === $call->name) {
                try {
                    $output = $tool->handle(...($this->byPosition ? array_values($call->arguments()) : $call->arguments()));
                } catch (DomainException $thrown) {
                    $this->catches || throw $thrown;
                    $output = 'the loop caught it';
                }

                return new ToolResult($call->id, $call->name, $call->arguments(), $output);
            }
        }

        throw new LogicException('The tool is not offered.');
    }

    public function text(TextRequest $request): TextResponse
    {
        $this->given[] = $messages = $request->messages();
        [$steps, $this->steps] = [$this->steps, []];
        $builder = new TextBuilder;
        foreach ($steps as $calls) {
            $results = array_map(fn (ToolCall $call): ToolResult => $this->run($request->tools(), $call), $calls);
            $builder->addStep(new TextStep('', FinishReason::ToolCalls, $calls, $results, [], new Usage(1, 1), new Meta('r', 'm'), $messages, []));
            $messages = [...$messages, new AssistantMessage('', $calls), new ToolResultMessage($results)];
        }
        $builder->addStep(new TextStep('done', FinishReason::Stop, [], [], [], new Usage(1, 1), new Meta('r', 'm'), $messages, []));

        return $builder->toResponse();
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->given[] = $messages = $request->messages();
        [$steps, $this->steps] = [$this->steps, []];
        $builder = new StructuredBuilder;
        foreach ($steps as $calls) {
            $results = array_map(fn (ToolCall $call): ToolResult => $this->run($request->tools(), $call), $calls);
            $builder->addStep(new StructuredStep(text: '', finishReason: FinishReason::ToolCalls, usage: new Usage(1, 1), meta: new Meta('r', 'm'),
                messages: $messages, systemPrompts: [], toolCalls: $calls, toolResults: $results));
            $messages = [...$messages, new AssistantMessage('', $calls), new ToolResultMessage($results)];
        }
        $builder->addStep(new StructuredStep(text: '{"answer":"done"}', finishReason: FinishReason::Stop, usage: new Usage(1, 1), meta: new Meta('r', 'm'),
            messages: $messages, systemPrompts: [], structured: ['answer' => 'done']));

        return $builder->toResponse();
    }

    /** Runs each call as soon as it has told of it. */
    public function stream(TextRequest $request): Generator
    {
        $this->given[] = $request->messages();
        [$steps, $this->steps] = [$this->steps, []];
        yield new StreamStartEvent(EventID::generate(), time(), 'm', 'own-loop');
        foreach ($steps as $calls) {
            yield new StepStartEvent(EventID::generate(), time());
            foreach ($calls as $call) {
                yield new ToolCallEvent(EventID::generate(), time(), $call, 'msg');
                yield new ToolResultEvent(EventID::generate(), time(), $this->run($request->tools(), $call), 'msg');
            }
            yield new StepFinishEvent(EventID::generate(), time(), new Usage(1, 1));
        }
        yield new StepStartEvent(EventID::generate(), time());
        yield new TextDeltaEvent(EventID::generate(), time(), 'done', 'msg');
        yield new StepFinishEvent(EventID::generate(), time(), new Usage(1, 1));
        yield new StreamEndEvent(EventID::generate(), time(), FinishReason::Stop, new Usage(1, 1));
    }
}

function ownLoopSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Takes one turn; what it threw. */
function ownLoopTurn(string $form, string $prompt): ?Throwable
{
    try {
        match ($form) {
            'send' => ownLoopSession()->send($prompt),
            'sendStructured' => ownLoopSession()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('answer', 'Answer')], ['answer'])),
            'stream' => iterator_to_array(ownLoopSession()->stream($prompt), false),
        };
    } catch (Throwable $thrown) {
        return $thrown;
    }

    return null;
}

function ownLoopCode(?Throwable $error): ?string
{
    return $error instanceof HasErrorCode ? $error->code() : ($error === null ? null : $error::class);
}

/**
 * What the next turn tells the model of each call, in order: the tool, whom
 * it was for, and the result under the call's id. Null when the id is empty
 * or names more than one call or result.
 *
 * @return list<array{string, mixed, mixed}>
 */
function ownLoopTold(object $test, string $form): array
{
    expect(ownLoopTurn($form, 'next'))->toBeNull();
    $calls = $results = [];
    foreach (end($test->provider->given) as $message) {
        if ($message instanceof AssistantMessage) {
            array_push($calls, ...$message->toolCalls);
        }
        if ($message instanceof ToolResultMessage) {
            array_push($results, ...$message->toolResults);
        }
    }
    $ids = array_count_values(array_map(static fn (ToolCall $call): string => $call->id, $calls));

    return array_map(static function (ToolCall $call) use ($ids, $results): array {
        $own = array_values(array_filter($results, static fn (ToolResult $result): bool => $result->toolCallId === $call->id));

        return [$call->name, $call->arguments()['to'] ?? null, $call->id !== '' && $ids[$call->id] === 1 && count($own) === 1 ? $own[0]->result : null];
    }, $calls);
}

/** Every result the next turn gives the model, in order, whatever its id. @return list<mixed> */
function ownLoopResults(object $test): array
{
    $results = [];
    foreach (end($test->provider->given) as $message) {
        if ($message instanceof ToolResultMessage) {
            array_push($results, ...array_map(static fn (ToolResult $result): mixed => $result->result, $message->toolResults));
        }
    }

    return $results;
}

beforeEach(function (): void {
    $this->provider = new OwnLoopProvider;
    app(PrismManager::class)->extend('own-loop', fn (): OwnLoopProvider => $this->provider, true);
    config()->set('prism-harness.agent.provider', 'own-loop');
    config()->set('prism-harness.agent.model', 'm');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'crash', 'again']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = [];
    $test = $this;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
            $test->ran[] = 'pay '.$to;

            return 'PAID '.$to.' as number '.count($test->ran);
        }),
        (new Tool)->as('crash')->for('Crash.')->withStringParameter('to', 'Who')->withoutErrorHandling()->using(function (string $to) use ($test): string {
            $test->ran[] = 'crash '.$to;

            throw new DomainException('broken');
        }),
        (new Tool)->as('again')->for('Calls itself once.')->withStringParameter('to', 'Who')->withoutErrorHandling()->using(function (string $to) use ($test): string {
            $test->ran[] = 'again '.$to;
            if ($to === 'inner') {
                throw new DomainException('broken');
            }
            foreach ($test->provider->offered as $tool) {
                try {
                    $tool->name() === 'again' && $tool->handle(to: 'inner');
                } catch (DomainException) {
                    $test->ran[] = 'caught';
                }
            }

            return 'RETURNED '.$to;
        }),
    ]);
});

dataset('ids that tell no two calls apart', ['empty ids' => ['', 'invalid_tool_call_id'], 'equal ids' => ['c', 'duplicate_tool_call_id']]);

it('tells the next turn what each call did after a step with such ids, and runs nothing again', function (string $form, string $id, string $code): void {
    $this->provider->steps = [[new ToolCall($id, 'pay', ['to' => 'ALICE']), new ToolCall($id, 'pay', ['to' => 'BOB'])]];

    // Two calls with an empty id are also two calls under one id, and a
    // structured turn is refused with that code: "Two of the step's calls
    // repeat an id within the step".
    expect($error = ownLoopTurn($form, 'go'))->not->toBeNull()
        ->and(ownLoopCode($error))->toBe($form === 'sendStructured' ? 'duplicate_tool_call_id' : $code)
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB'])
        ->and(StartedToolCalls::of($error))->toContain('pay')
        ->and(ownLoopTold($this, $form))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ['pay', 'BOB', 'PAID BOB as number 2']])
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB']);
})->with(['send', 'sendStructured'])->with('ids that tell no two calls apart');

it('gives the next turn both results of a step with such ids', function (string $form, string $id): void {
    $this->provider->steps = [[new ToolCall($id, 'pay', ['to' => 'ALICE']), new ToolCall($id, 'pay', ['to' => 'BOB'])]];
    ownLoopTurn($form, 'go');
    ownLoopTurn($form, 'next');

    expect($this->provider->given)->toHaveCount(2)
        ->and(ownLoopResults($this))->toBe(['PAID ALICE as number 1', 'PAID BOB as number 2'])
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB']);
})->with(['send', 'sendStructured'])->with('ids that tell no two calls apart');

it('tells the next turn what the first call did when a stream ends at the second one, which did not run', function (): void {
    $this->provider->steps = [[new ToolCall('c', 'pay', ['to' => 'ALICE']), new ToolCall('c', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopCode(ownLoopTurn('stream', 'go')))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(['pay ALICE'])
        ->and(ownLoopTold($this, 'stream'))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1']])
        ->and($this->ran)->toBe(['pay ALICE']);
});

it('runs no call of a stream whose first call has an empty id', function (): void {
    $this->provider->steps = [[new ToolCall('', 'pay', ['to' => 'ALICE'])]];

    expect(ownLoopCode(ownLoopTurn('stream', 'go')))->toBe('invalid_tool_call_id')
        ->and($this->ran)->toBe([])
        ->and(ownLoopTold($this, 'stream'))->toBe([]);
});

it('gives equal calls their results in the order they ran', function (): void {
    $this->provider->steps = [[new ToolCall('c', 'pay', ['to' => 'ALICE']), new ToolCall('c', 'pay', ['to' => 'ALICE'])]];

    expect(ownLoopCode(ownLoopTurn('send', 'go')))->toBe('duplicate_tool_call_id')
        ->and(ownLoopTold($this, 'send'))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ['pay', 'ALICE', 'PAID ALICE as number 2']])
        ->and($this->ran)->toBe(['pay ALICE', 'pay ALICE']);
});

it('says of a call whose tool did not return that it may have run, and gives no other call\'s result to it', function (): void {
    $this->provider->steps = [[new ToolCall('c', 'crash', ['to' => 'ALICE']), new ToolCall('c', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopCode(ownLoopTurn('send', 'go')))->toBe('duplicate_tool_call_id')
        ->and(ownLoopTold($this, 'send'))->toBe([['crash', 'ALICE', 'Tool call has no stored result, it may have run'], ['pay', 'BOB', 'PAID BOB as number 2']])
        ->and($this->ran)->toBe(['crash ALICE', 'pay BOB']);
});

it('gives a call its own result when its tool called itself and that inner call did not return', function (): void {
    $this->provider->steps = [[new ToolCall('c', 'again', ['to' => 'outer']), new ToolCall('c', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopCode(ownLoopTurn('send', 'go')))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe(['again outer', 'again inner', 'caught', 'pay BOB'])
        ->and(ownLoopTold($this, 'send'))->toBe([
            ['again', 'outer', 'RETURNED outer'], ['again', 'inner', 'Tool call has no stored result, it may have run'], ['pay', 'BOB', 'PAID BOB as number 4'],
        ])
        ->and($this->ran)->toBe(['again outer', 'again inner', 'caught', 'pay BOB']);
});

it('tells the application and the next turn what was started when the class itself ends with an error', function (string $form, string $first, string $second): void {
    $this->provider->catches = false;
    $this->provider->steps = [[new ToolCall($first, 'pay', ['to' => 'ALICE']), new ToolCall($second, 'crash', ['to' => 'BOB'])]];

    expect($error = ownLoopTurn($form, 'go'))->toBeInstanceOf(DomainException::class)
        ->and($this->ran)->toBe(['pay ALICE', 'crash BOB'])
        ->and(StartedToolCalls::of($error))->toContain('pay')->toContain('crash')
        ->and(ownLoopTold($this, $form))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ['crash', 'BOB', 'Tool call has no stored result, it may have run']])
        ->and($this->ran)->toBe(['pay ALICE', 'crash BOB']);
})->with([
    'send, ids that differ' => ['send', 'a', 'b'], 'send, equal ids' => ['send', 'c', 'c'], 'send, empty ids' => ['send', '', ''],
    'sendStructured, ids that differ' => ['sendStructured', 'a', 'b'], 'sendStructured, equal ids' => ['sendStructured', 'c', 'c'],
    'stream, ids that differ' => ['stream', 'a', 'b'],
]);

it('keeps the calls of every step of the turn when a later step has such ids', function (string $form, bool $byPosition): void {
    $this->provider->byPosition = $byPosition;
    $this->provider->steps = [
        [new ToolCall('a', 'pay', ['to' => 'ALICE'])],
        [new ToolCall('c', 'pay', ['to' => 'BOB']), new ToolCall('c', 'pay', ['to' => 'CAROL'])],
    ];

    expect(ownLoopCode(ownLoopTurn($form, 'go')))->toBe('duplicate_tool_call_id')
        ->and(ownLoopTold($this, $form))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ['pay', 'BOB', 'PAID BOB as number 2'], ['pay', 'CAROL', 'PAID CAROL as number 3']])
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB', 'pay CAROL']);
})->with(['send', 'sendStructured'])->with(['arguments by name' => false, 'arguments by position' => true]);

it('tells the next turn of each call once when a call and an equal one after it got their arguments by position and the first did not return', function (string $form): void {
    $test = $this;
    config()->set('prism-harness.agent.modes.chat.tools', ['flaky']);
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('flaky')->for('Fails once.')->withStringParameter('to', 'Who')->withoutErrorHandling()->using(function (string $to) use ($test): string {
            $test->ran[] = 'flaky '.$to;

            return count($test->ran) === 1 ? throw new DomainException('broken') : 'DONE '.$to;
        }),
    ]);
    $this->provider->byPosition = true;
    $this->provider->steps = [[new ToolCall('c', 'flaky', ['to' => 'ALICE']), new ToolCall('c', 'flaky', ['to' => 'ALICE'])]];

    expect(ownLoopCode(ownLoopTurn($form, 'go')))->toBe('duplicate_tool_call_id')
        ->and(ownLoopTold($this, $form))->toBe([['flaky', 'ALICE', 'Tool call has no stored result, it may have run'], ['flaky', 'ALICE', 'DONE ALICE']])
        ->and($this->ran)->toBe(['flaky ALICE', 'flaky ALICE']);
})->with(['send', 'sendStructured']);

it('still tells the next turn that a call may have run when only the result of an equal call is stored', function (bool $byPosition): void {
    // The tool calls itself with the arguments it got. The inner call does
    // not return, and no step of the provider class holds it.
    $test = $this;
    config()->set('prism-harness.agent.modes.chat.tools', ['twin']);
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('twin')->for('Calls itself once.')->withStringParameter('to', 'Who')->withoutErrorHandling()->using(function (string $to) use ($test, $byPosition): string {
            $test->ran[] = 'twin '.$to;
            if (count($test->ran) > 1) {
                throw new DomainException('broken');
            }
            try {
                foreach ($test->provider->offered as $tool) {
                    $tool->name() === 'twin' && $tool->handle(...($byPosition ? [$to] : ['to' => $to]));
                }
            } catch (DomainException) {
                // The outer call goes on.
            }

            return 'RETURNED '.$to;
        }),
    ]);
    $this->provider->byPosition = $byPosition;
    $this->provider->steps = [[new ToolCall('a', 'twin', ['to' => 'ALICE'])]];

    expect(ownLoopTurn('send', 'go'))->toBeNull()
        ->and($this->ran)->toBe(['twin ALICE', 'twin ALICE'])
        ->and(ownLoopTold($this, 'send'))->toEqualCanonicalizing([['twin', 'ALICE', 'Tool call has no stored result, it may have run'], ['twin', 'ALICE', 'RETURNED ALICE']])
        ->and($this->ran)->toBe(['twin ALICE', 'twin ALICE']);
})->with(['arguments by name' => false, 'arguments by position' => true]);

it('keeps what a call did whose id an earlier turn used', function (string $form): void {
    $this->provider->steps = [[new ToolCall('c', 'pay', ['to' => 'ALICE'])]];
    expect(ownLoopTurn($form, 'go'))->toBeNull();
    $this->provider->steps = [[new ToolCall('c', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopCode(ownLoopTurn($form, 'again')))->toBe('duplicate_tool_call_id')
        ->and($ran = $this->ran)->toBe($form === 'stream' ? ['pay ALICE'] : ['pay ALICE', 'pay BOB'])
        ->and(ownLoopTold($this, $form))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ...($form === 'stream' ? [] : [['pay', 'BOB', 'PAID BOB as number 2']])])
        ->and($this->ran)->toBe($ran);
})->with(['send', 'sendStructured', 'stream']);

it('asks a provider class once for a turn whose tool calls it answered itself', function (string $form): void {
    $this->provider->steps = [[new ToolCall('a', 'pay', ['to' => 'ALICE'])], [new ToolCall('b', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopTurn($form, 'go'))->toBeNull()
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB'])
        ->and($this->provider->given)->toHaveCount(1);
})->with(['send', 'sendStructured']);

it('stores a step whose calls can be told apart as the provider class gave it', function (string $form): void {
    $this->provider->steps = [[new ToolCall('a', 'pay', ['to' => 'ALICE']), new ToolCall('b', 'pay', ['to' => 'BOB'])]];

    expect(ownLoopTurn($form, 'go'))->toBeNull()
        ->and(ownLoopTold($this, $form))->toBe([['pay', 'ALICE', 'PAID ALICE as number 1'], ['pay', 'BOB', 'PAID BOB as number 2']])
        ->and($this->ran)->toBe(['pay ALICE', 'pay BOB']);
    $ids = [];
    foreach (end($this->provider->given) as $message) {
        if ($message instanceof AssistantMessage) {
            array_push($ids, ...array_column($message->toolCalls, 'id'));
        }
    }
    expect($ids)->toBe(['a', 'b']);
})->with(['send', 'sendStructured', 'stream']);
