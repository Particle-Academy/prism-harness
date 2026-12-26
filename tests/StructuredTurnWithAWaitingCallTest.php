<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\StructuredAgentResponse;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// One reply of a structured turn can hold a document and tool calls. A turn
// whose call waits for a person has no answer yet, whatever the reply says it
// ended with. "look" runs without asking, "pay" asks. Each tool counts its runs.

const WAITING_NOT_RUN = 'Not run: this run was stopped before this call was started. Call the tool again if it is still needed.';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openrouter.api_key', 'sk-test');
    config()->set('prism.providers.requesty.api_key', 'sk-test');
    config()->set('prism-harness.agent.model', 'some/model');
    config()->set('prism-harness.agent.modes.chat.tools', ['look', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 1);
    $this->ran = [];
    $this->sent = [];
    $this->reply = [];
    $test = $this;
    foreach (['look', 'pay'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name): string {
            $test->ran[] = $name;

            return 'did '.$name;
        }));
    }
    Http::fake(function (Request $request) use ($test) {
        $test->sent[] = json_decode($request->body(), true);
        [$finish, $text, $names] = $test->reply;
        $calls = array_map(static fn (string $name): array => ['id' => 'call_'.$name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']], $names);

        return Http::response(['id' => 'gen_1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'some/model',
            'choices' => [['index' => 0, 'finish_reason' => $finish, 'message' => ['role' => 'assistant', 'content' => $text, ...($calls === [] ? [] : ['tool_calls' => $calls])]]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
    $this->failed = $this->finished = 0;
    Event::listen(RunFailed::class, function () use ($test): void {
        $test->failed++;
    });
    Event::listen(RunFinished::class, function () use ($test): void {
        $test->finished++;
    });
});

function waitingSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @param  list<string>  $calls */
function waitingTurn(object $test, string $provider, string $finish, array $calls): StructuredAgentResponse|Throwable
{
    config()->set('prism-harness.agent.provider', $provider);
    $test->reply = [$finish, '{"answer":"done"}', $calls];
    try {
        return waitingSession()->sendStructured('go', new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer']));
    } catch (Throwable $told) {
        return $told;
    }
}

/** @return array<string, string> what the next request tells the model of each call, by call id */
function waitingTold(object $test): array
{
    $test->reply = ['stop', 'fine', []];
    waitingSession()->send('and now?');

    return array_column(array_filter(end($test->sent)['messages'], static fn (array $message): bool => $message['role'] === 'tool'), 'content', 'tool_call_id');
}

dataset('waiting providers', ['openrouter', 'requesty']);

it('ends with the error of a turn without an answer when a call waits, also beside a document', function (string $provider, string $finish): void {
    $told = waitingTurn($this, $provider, $finish, ['pay']);

    expect($told)->toBeInstanceOf(StructuredSchemaViolation::class)
        ->and($told->code())->toBe('structured_unreadable')
        ->and($told->getMessage())->toBe("A tool call of a structured turn waits for an approval or for the application, and a structured turn cannot wait. The model's text is on this exception as document().")
        ->and($told->document())->toBe('{"answer":"done"}')
        ->and($this->ran)->toBe([])
        ->and([$this->failed, $this->finished])->toBe([1, 0])
        ->and(waitingSession()->run()['status'] ?? null)->toBe('failed')
        // No call was started: none is stored.
        ->and(waitingTold($this))->toBe([])
        ->and($this->ran)->toBe([]);
})->with('waiting providers')->with(['stop', 'tool_calls']);

it('stores a step whose first call ran, and that the waiting one did not', function (string $provider, string $finish): void {
    $told = waitingTurn($this, $provider, $finish, ['look', 'pay']);

    expect($told)->toBeInstanceOf(StructuredSchemaViolation::class)
        ->and($this->ran)->toBe(['look'])
        ->and([$this->failed, $this->finished])->toBe([1, 0])
        ->and(DB::table('harness_thread_messages')->where('type', 'tool_result')->count())->toBe(1)
        ->and(waitingTold($this))->toBe(['call_look' => 'did look', 'call_pay' => WAITING_NOT_RUN])
        ->and($this->ran)->toBe(['look']);
})->with('waiting providers')->with(['stop', 'tool_calls']);

it('finishes with the document when every call of the reply ran', function (string $provider): void {
    $answer = waitingTurn($this, $provider, 'stop', ['look']);

    expect($answer)->toBeInstanceOf(StructuredAgentResponse::class)
        ->and($answer->structured())->toBe(['answer' => 'done'])
        ->and($this->ran)->toBe(['look'])
        ->and([$this->failed, $this->finished])->toBe([0, 1])
        ->and(waitingTold($this))->toBe(['call_look' => 'did look']);
})->with('waiting providers');

it('finishes with the document of a reply without a call', function (string $provider): void {
    $answer = waitingTurn($this, $provider, 'stop', []);

    expect($answer)->toBeInstanceOf(StructuredAgentResponse::class)
        ->and($answer->structured())->toBe(['answer' => 'done'])
        ->and([$this->failed, $this->finished])->toBe([0, 1]);
})->with('waiting providers');
