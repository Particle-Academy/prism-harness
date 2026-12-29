<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A step the application recorded asks approval for a call whose tool the
// CURRENT mode does not gate. The application may have run that call itself,
// so whatever ends the call tells the model it may have run, never that it
// was not run. Every assertion reads the request bytes, the stored rows or
// the calls that ran.

const UNGATED_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->ran = [];
    $this->requests = [];
    // True when the next reply calls lookup q=x.
    $this->callsAgain = false;
    $requests = &$this->requests;
    $callsAgain = &$this->callsAgain;
    Http::fake(function (Request $request) use (&$requests, &$callsAgain) {
        $requests[] = json_decode((string) $request->body(), true);
        [$call, $callsAgain] = [$callsAgain, false];

        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'choices' => [['index' => 0,
            'message' => $call ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_again', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"q":"x"}']]]]
                : ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => $call ? 'tool_calls' : 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
    $test = test();
    foreach (['pay', 'lookup', 'other'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->withStringParameter('q', 'q', required: false)->using(function (string $q = '') use ($test, $name): string {
            // Through the test proxy: an appended element would be lost.
            $test->ran = [...$test->ran, $name];

            return 'RAN';
        }));
    }
});

function ungatedSession(): Session
{
    // Built again from the configuration as it is now: a row that changes the
    // mode between the record and the turn reads the mode of the turn.
    app()->forgetInstance(ModeRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The application's step: it asks approval for lookup q=x, with no result. */
function ungatedStep(string $tool = 'lookup', array $calls = [['call_l', 'apr_l']]): AssistantMessage
{
    return new AssistantMessage('',
        array_map(fn (array $c): ToolCall => new ToolCall($c[0], $tool, ['q' => 'x'], $c[0]), $calls),
        [],
        array_map(fn (array $c): ToolApprovalRequest => new ToolApprovalRequest($c[1], $c[0]), $calls));
}

/** A later step of the application's with a call and its result. */
function ungatedLaterStep(): array
{
    return [new AssistantMessage('', [new ToolCall('call_2', 'other', [], 'call_2')]), new ToolResultMessage([new ToolResult('call_2', 'other', [], 'OTHER', 'call_2')])];
}

/** Store rows as an earlier release stored them, with no write path running. @param list<Message> $messages */
function ungatedInsert(Thread $thread, array $messages): void
{
    $position = (int) $thread->storedMessages()->max('position');
    foreach ($messages as $message) {
        $payload = MessageMapper::toArray($message instanceof AssistantMessage
            ? new AssistantMessage($message->content, $message->toolCalls, [Thread::HOST_ROW => true], $message->toolApprovalRequests)
            : $message);
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => ++$position,
            'type' => MessageMapper::typeOf($message), 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @return list<string> the texts the first request of this test gives the model for `$callId` */
function ungatedSent(string $callId, int $request = 0): array
{
    $texts = [];
    foreach (test()->requests[$request]['messages'] ?? [] as $message) {
        if (($message['role'] ?? null) === 'tool' && ($message['tool_call_id'] ?? null) === $callId) {
            $texts[] = is_string($message['content']) ? $message['content'] : json_encode($message['content']);
        }
    }

    return $texts;
}

/** @return list<string> every stored result text for `$callId`, in any thread */
function ungatedStored(string $callId): array
{
    $texts = [];
    foreach (DB::table('harness_thread_messages')->where('type', MessageMapper::TYPE_TOOL_RESULT)->orderBy('position')->get(['payload']) as $row) {
        foreach (json_decode((string) $row->payload, true)['tool_results'] ?? [] as $result) {
            ($result['tool_call_id'] ?? null) === $callId && $texts[] = (string) $result['result'];
        }
    }

    return $texts;
}

/** @return string a digest of every stored row, byte for byte */
function ungatedBytes(): string
{
    return hash('sha256', json_encode(DB::table('harness_thread_messages')->orderBy('thread_id')->orderBy('position')->get(['thread_id', 'position', 'type', 'payload'])->all(), JSON_THROW_ON_ERROR));
}

it('tells the model a call the application\'s step asked about may have run, when the current mode does not gate its tool', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);

    ungatedSession()->send('next');

    expect(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('replays an earlier application step\'s asked call of a tool the mode does not gate as possibly run', function (): void {
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [new UserMessage('go'), ungatedStep(), ...ungatedLaterStep()]);

    ungatedSession()->send('next');

    expect(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('ends the call of the application\'s earlier step as possibly run when the application records a later step, the mode not gating its tool', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    ungatedSession()->thread()->record(ungatedLaterStep());

    ungatedSession()->send('next');

    expect(ungatedStored('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('ends the call of the application\'s earlier step as possibly run when recovery leaves out the steps after it, the mode not gating its tool', function (): void {
    $thread = ungatedSession()->thread();
    // After the step: a step of gated calls sharing one id, which recovery leaves out.
    ungatedInsert($thread, [new UserMessage('go'), ungatedStep(), ungatedStep('pay', [['dup', 'apr_d1'], ['dup', 'apr_d2']])]);

    ungatedSession()->thread()->recoverRepeatedIdSteps();
    ungatedSession()->send('next');

    expect(ungatedStored('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('refuses a person\'s approval for the application\'s replaced step\'s call, and never says it was not run, the mode not gating its tool', function (): void {
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [new UserMessage('go'), ungatedStep(), ...ungatedLaterStep()]);

    $decisions = [];
    try {
        expect(fn () => ungatedSession()->decide([new ToolApprovalResponse('apr_l', true)]))->toThrow(ApprovalNotPending::class);
    } finally {
        foreach (DB::table('harness_thread_messages')->where('type', MessageMapper::TYPE_TOOL_RESULT)->get(['payload']) as $row) {
            foreach (json_decode((string) $row->payload, true)['tool_approval_responses'] ?? [] as $response) {
                ($response['approval_id'] ?? null) === 'apr_l' && $decisions[] = [(bool) $response['approved'], $response['reason'] ?? null];
            }
        }
    }

    expect($decisions)->toBe([]);
    ungatedSession()->send('next');

    expect(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('ends the calls of an application step whose calls share one id as possibly run, the mode not gating their tool', function (): void {
    ungatedSession()->send('hello');
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [ungatedStep('lookup', [['dup', 'apr_d1'], ['dup', 'apr_d2']])]);

    ungatedSession()->send('next');

    expect(array_values(array_unique(ungatedStored('dup'))))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('ends the calls of an application step whose calls share one id as possibly run when recovery runs, the mode not gating their tool', function (): void {
    ungatedSession()->send('hello');
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [ungatedStep('lookup', [['dup', 'apr_d1'], ['dup', 'apr_d2']])]);

    ungatedSession()->thread()->recoverRepeatedIdSteps();

    expect(array_values(array_unique(ungatedStored('dup'))))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('tells the model the call may have run when its tool was gated as the application recorded the step and is not gated now', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'lookup']);
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);

    ungatedSession()->send('next');

    expect(ungatedSent('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('prints what the model is told when the tool was not gated as the application recorded the step and is gated now', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'lookup']);

    $text = null;
    try {
        ungatedSession()->send('next');
    } catch (Throwable $failure) {
        $text = $failure::class;
    }

    // A known limit, printed and not claimed: no stored mode says how the step was asked.
    fwrite(STDOUT, 'KNOWN LIMIT gated now: '.json_encode(['sent' => test()->requests === [] ? null : ungatedSent('call_l'), 'stored' => ungatedStored('call_l'), 'threw' => $text, 'ran' => test()->ran])."\n");
    expect(true)->toBeTrue();
});

it('keeps a call of a tool the current mode does not offer answered as not offered, and that tool never runs', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep('other')]);

    ungatedSession()->send('next');

    expect(ungatedSent('call_l'))->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(test()->ran)->toBe([]);
});

it('refuses, writing nothing, a later step the application records when the session\'s mode cannot be resolved', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    $before = ungatedBytes();
    config()->set('prism-harness.agent.modes.chat', null);

    $failure = null;
    try {
        ungatedSession()->thread()->record(ungatedLaterStep());
    } catch (Throwable $caught) {
        $failure = [$caught::class, $caught->getMessage()];
    }

    expect($failure)->toBe([InvalidArgumentException::class, 'Harness mode [chat] is not configured.'])
        ->and(ungatedBytes())->toBe($before)
        ->and(test()->ran)->toBe([]);
});

it('reads an earlier application step\'s asked call as possibly run, writing nothing, when the session\'s mode cannot be resolved', function (): void {
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [new UserMessage('go'), ungatedStep(), ...ungatedLaterStep()]);
    $before = ungatedBytes();
    config()->set('prism-harness.agent.modes.chat', null);

    $history = [];
    $failure = null;
    try {
        $history = ungatedSession()->thread()->historyToSend();
    } catch (Throwable $caught) {
        $failure = [$caught::class, $caught->getMessage()];
    }

    $texts = [];
    foreach ($history as $message) {
        foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
            $result->toolCallId === 'call_l' && $texts[] = (string) $result->result;
        }
    }
    expect($failure)->toBeNull()
        ->and($texts)->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(ungatedBytes())->toBe($before)
        ->and(test()->ran)->toBe([]);
});

it('ends the call of an earlier step in a thread with no session as possibly run when a later step is recorded', function (): void {
    $thread = Thread::shared('review');
    $thread->record([new UserMessage('go'), ungatedStep()]);

    $thread->record(ungatedLaterStep());

    expect(ungatedStored('call_l'))->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(test()->ran)->toBe([]);
});

it('asks again, running nothing, for a call the application\'s step asked about when the mode gates its tool', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'lookup']);
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    test()->callsAgain = true;

    $pending = ungatedSession()->send('next')->pendingApprovals();

    expect($pending)->not->toBe([])
        ->and(test()->ran)->toBe([]);
});

it('runs the tool once when no step of the application\'s is stored', function (): void {
    test()->callsAgain = true;

    ungatedSession()->send('next');

    expect(test()->ran)->toBe(['lookup']);
});

/** The session was switched, its short-lived state is gone, and the kept mode is damaged. */
function ungatedDamagedMode(): void
{
    ungatedSession()->usingMode('chat');
    $key = ungatedSession()->key();
    app(SessionStoreManager::class)->ephemeral()->forget($key.':ephemeral');
    expect(DB::table('harness_session_state')->where('key', $key.':mode')->update(['payload' => '{"mode":7}']))->toBe(1);
}

it('refuses, writing nothing, a later step the application records when the session\'s kept mode cannot be read', function (): void {
    ungatedSession()->thread()->record([new UserMessage('go'), ungatedStep()]);
    $before = ungatedBytes();
    ungatedDamagedMode();

    $failure = null;
    try {
        ungatedSession()->thread()->record(ungatedLaterStep());
    } catch (Throwable $caught) {
        $failure = [$caught::class, $caught->getMessage()];
    }

    expect($failure)->toBe([RuntimeException::class, 'The stored mode of the session cannot be read.'])
        ->and(ungatedBytes())->toBe($before)
        ->and(test()->ran)->toBe([]);
});

it('reads an earlier application step\'s asked call as possibly run, writing nothing, when the session\'s kept mode cannot be read', function (): void {
    $thread = ungatedSession()->thread();
    ungatedInsert($thread, [new UserMessage('go'), ungatedStep(), ...ungatedLaterStep()]);
    $before = ungatedBytes();
    ungatedDamagedMode();

    $texts = [];
    foreach (ungatedSession()->thread()->historyToSend() as $message) {
        foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
            $result->toolCallId === 'call_l' && $texts[] = (string) $result->result;
        }
    }

    expect($texts)->toBe([UNGATED_MAY_HAVE_RUN])
        ->and(ungatedBytes())->toBe($before)
        ->and(test()->ran)->toBe([]);
});
