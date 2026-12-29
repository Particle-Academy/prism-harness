<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\ResultRowIgnored;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\FallbackCalls;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/ResultsByName.php';

// A result the application records names its call by the call's id, or by the
// call id the wire pairs it by. The tool name beside it can be empty or another
// one: the result is still that call's. Questions and answers name a call the
// same way.

/** The tools `pay` and `ship`, which need approval, and `look`, which does not, on `$provider`. */
function namedSetUp(object $test, string $provider): void
{
    if ($provider === 'openai') {
        paySetUp($test);
        $test->names = [];
        app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->using(static fn (): string => 'LOOKED'));
    } else {
        byNameSetUp($test, $provider);
    }
    app(ToolRegistry::class)->register((new Tool)->as('ship')->for('Ship.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid = [...$test->paid, 'ship '.$to];

        return "SHIPPED {$to}";
    }));
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'ship', 'look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'ship']);
    $test->ended = null;
}

/** The provider calls pay for ALICE. @return array{0: array<string, mixed>, 1: string} the stored call and the id of its question */
function namedAsk(object $test, string $provider): array
{
    if ($provider === 'openai') {
        $test->names = ['ALICE'];
    } else {
        $test->asks = true;
    }
    paySession()->send('go');
    $step = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->value('payload'), true);

    return [$step['tool_calls'][0], $step['tool_approval_requests'][0]['approval_id']];
}

/** @param list<ToolResult> $results @param list<ToolApprovalResponse> $beside what the application records; the refusal's code, or null when it is stored */
function namedTell(array $results, array $beside = []): ?string
{
    try {
        paySession()->thread()->record([new ToolResultMessage($results, $beside)]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** The application records the call's result under the tool name `$tool`; the refusal's code, or null when it is stored. */
function namedRecord(array $call, string $tool, ?string $beside = null): ?string
{
    return namedTell([new ToolResult($call['id'], $tool, ['to' => 'ALICE'], 'FROM THE APP', $call['result_id'] ?? null)], $beside === null ? [] : [new ToolApprovalResponse($beside, true)]);
}

/** A step the application stored that asks for each of `$calls`, each as [id, tool, arguments, call id]. @return list<string> the ids of its questions */
function namedStep(array ...$calls): array
{
    $ids = array_map(static fn (int $at): string => 'apr_'.DB::table('harness_thread_messages')->count().'_'.$at, array_keys($calls));
    $asked = array_map(static fn (array $call, string $id): ToolApprovalRequest => new ToolApprovalRequest($id, $call[0], ToolApprovalRequest::ARGUMENTS_AS_SENT), $calls, $ids);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', array_map(static fn (array $call): ToolCall => new ToolCall($call[0], $call[1], $call[2], $call[3] ?? $call[0]), $calls), [Thread::HOST_ROW => true], $asked)));

    return $ids;
}

function namedResult(string $id, string $tool, array $arguments): void
{
    namedKeep(new ToolResult($id, $tool, $arguments, 'FROM THE APP', $id));
}

/** `$result` in a row of its own, past every check. */
function namedKeep(ToolResult $result): void
{
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([$result])));
}

/** The next turn. What ends it early is kept for namedOutcome(). */
function namedSend(object $test, string $prompt = 'next'): void
{
    try {
        paySession()->send($prompt);
    } catch (Throwable $failure) {
        $test->ended = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }
}

/** @return list<array{0: string, 1: list<string>}> each call in the last request: its arguments, and the texts sent behind it */
function namedRead(object $test): array
{
    $calls = [];
    $body = end($test->requests) ?: [];
    foreach ($body['input'] ?? $body['contents'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[$item['call_id']] = [implode('', json_decode((string) $item['arguments'], true)), []];
        } elseif (($item['type'] ?? null) === 'function_call_output') {
            $calls[$item['call_id']][1][] = (string) $item['output'];
        }
        // Without ids: the n-th answer of a turn is for the n-th call before it.
        $answers = 0;
        foreach ($item['parts'] ?? [] as $part) {
            if (isset($part['functionCall'])) {
                $calls[] = [implode('', (array) ($part['functionCall']['args'] ?? [])), []];
                $asked = ($item['role'] ?? null) === 'model' ? ($asked ?? array_key_last($calls)) : null;
            } elseif (isset($part['functionResponse'])) {
                $text = $part['functionResponse']['response']['content'] ?? '';
                $calls[($asked ?? 0) + $answers++][1][] = (string) (json_decode((string) $text) ?? $text);
            }
        }
        if ($answers > 0) {
            $asked = null;
        }
    }
    // Ollama has neither ids nor turns: the n-th tool message is for the n-th call before it.
    [$first, $answers] = [0, 0];
    foreach ($body['messages'] ?? [] as $item) {
        if (($item['tool_calls'] ?? []) !== []) {
            [$first, $answers] = [count($calls), 0];
            foreach ($item['tool_calls'] as $call) {
                $calls[] = [implode('', (array) ($call['function']['arguments'] ?? [])), []];
            }
        } elseif (($item['role'] ?? null) === 'tool') {
            $calls[$first + $answers++][1][] = (string) $item['content'];
        }
    }

    return array_values($calls);
}

/** Which calls ran, checked first, and what the last request says of each call. A failure names both. */
function namedOutcome(object $test, array $ran, ?array $read = null): void
{
    $said = 'ran '.json_encode($test->paid).', read '.json_encode(namedRead($test)).($test->ended === null ? '' : ', the turn ended with '.$test->ended);
    expect($test->paid)->toBe($ran, $said);
    if ($read !== null) {
        expect(namedRead($test))->toBe($read, $said);
    }
}

it('holds an approved call whose result the application recorded under any tool name', function (string $provider, string $tool, bool $held): void {
    namedSetUp($this, $provider);
    [$call, $approval] = namedAsk($this, $provider);
    if ($held) {
        byNameApprove($approval);
    } else {
        paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($approval, true)])]);
    }

    // Where results pair by the tool's name, such a result is taken beside a decision only.
    expect(namedRecord($call, $tool, $provider === 'gemini' ? $approval : null))->toBeNull();

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
    }
})->with([
    'openai, empty name, yes recorded' => ['openai', '', false],
    'openai, empty name, yes given while the session is held' => ['openai', '', true],
    'openai, name of no tool, yes recorded' => ['openai', 'other', false],
    'openai, name of no tool, yes given while the session is held' => ['openai', 'other', true],
    'gemini, empty name, yes recorded' => ['gemini', '', false],
    'gemini, empty name, yes given while the session is held' => ['gemini', '', true],
    'gemini, name of no tool, yes recorded' => ['gemini', 'other', false],
    'gemini, name of no tool, yes given while the session is held' => ['gemini', 'other', true],
]);

it('refuses such a result while its call waits, or holds the call with it', function (string $provider, string $tool): void {
    namedSetUp($this, $provider);
    [$call, $approval] = namedAsk($this, $provider);

    $refused = namedRecord($call, $tool);
    payAnswer('decide()', [[$approval, true]]);
    namedSend($this);

    expect($refused)->toBeIn([null, 'approval_pending']);
    namedOutcome($this, $refused === null ? [] : ['ALICE']);
})->with([
    'openai, empty name' => ['openai', ''],
    'openai, name of no tool' => ['openai', 'other'],
    'gemini, empty name' => ['gemini', ''],
    'gemini, name of no tool' => ['gemini', 'other'],
]);

it('gives a result named after the tool of another call of the step to the call with its id', function (string $provider): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['c1', 'pay', ['to' => 'ANN']], ['c2', 'ship', ['to' => 'BOB']]);
    byNameApprove($ann);
    namedResult('c1', 'ship', ['to' => 'ANN']);

    payAnswer('decide()', [[$bob, true]]);
    namedSend($this);

    namedOutcome($this, ['ship BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['SHIPPED BOB']]]);
})->with(['openai' => ['openai'], 'gemini' => ['gemini']]);

it('starts neither of two calls of one step that share the id of such a result', function (string $provider, string $tool): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['c1', 'pay', ['to' => 'ANN']], ['c1', 'ship', ['to' => 'BOB']]);
    namedResult('c1', $tool, ['to' => 'ANN']);

    payAnswer('decide()', [[$ann, true], [$bob, true]]);
    payAnswer('decide()', [[$bob, true]]);
    namedSend($this);

    namedOutcome($this, []);
})->with([
    'openai, name of no tool' => ['openai', 'other'],
    'openai, name of the first' => ['openai', 'pay'],
    'gemini, name of no tool' => ['gemini', 'other'],
    'gemini, name of the first' => ['gemini', 'pay'],
]);

it('gives such a result behind a later step with the same id to the later call', function (string $provider, string $tool): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'look', [], 'c1')], [Thread::HOST_ROW => true])));
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'look', [], 'LOOKED', 'c1')])));
    [$ann] = namedStep(['c1', 'pay', ['to' => 'ANN']]);
    payWhileHeld(static fn (): ?Throwable => payAnswer('decide()', [[$ann, true]]));
    namedResult('c1', $tool, ['to' => 'ANN']);

    namedSend($this);

    // Where results pair by call id, a step that takes the id of an earlier one is not sent.
    namedOutcome($this, [], $provider === 'gemini' ? [['', ['LOOKED']], ['ANN', ['FROM THE APP']]] : null);
})->with([
    'openai, empty name' => ['openai', ''],
    'openai, name of no tool' => ['openai', 'other'],
    'gemini, empty name' => ['gemini', ''],
    'gemini, name of no tool' => ['gemini', 'other'],
]);

/** The result of the first call, with the ids the application stores it under. */
function namedOther(string $form): ToolResult
{
    [$id, $key] = ['its own id' => ['fc_1', 'call_1'], 'the call id alone' => ['call_1', null], 'the call id twice' => ['call_1', 'call_1'], 'an unknown id beside it' => ['mine', 'call_1'],
        'the id of the second call beside it' => ['fc_2', 'call_1'], 'its own id beside the second call id' => ['fc_1', 'call_2'], 'the call ids of both' => ['call_2', 'call_1'], 'an unknown id' => ['mine', 'mine']][$form];

    return new ToolResult($id, 'pay', ['to' => 'ALICE'], 'FROM THE APP', $key);
}

it('holds an approved call whose result names it by its call id, recorded beside an approval', function (string $form): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    expect(namedTell([namedOther($form)], [new ToolApprovalResponse($approval, true)]))->toBeNull();

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
    }
})->with(['the call id alone' => ['the call id alone'], 'the call id twice' => ['the call id twice'], 'an unknown id beside it' => ['an unknown id beside it']]);

it('takes a result that names an approved call by its call id, and does not run the call', function (string $form): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);

    $told = namedTell([namedOther($form)]);
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
    }
    expect($told)->toBeNull();
})->with(['the call id alone' => ['the call id alone'], 'the call id twice' => ['the call id twice'], 'an unknown id beside it' => ['an unknown id beside it']]);

it('refuses a result that names a waiting call by either id, and stores nothing of it', function (string $form): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    $rows = DB::table('harness_thread_messages')->count();

    $told = namedTell([namedOther($form)]);
    $kept = DB::table('harness_thread_messages')->count() - $rows;
    payAnswer('decide()', [[$approval, true]]);

    expect($told)->toBe('approval_pending', 'record() said '.json_encode($told).', stored '.$kept.' rows, then a yes: ran '.json_encode($this->paid))
        ->and($kept)->toBe(0);
    namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']]]);
})->with(['its own id' => ['its own id'], 'the call id alone' => ['the call id alone'], 'the call id twice' => ['the call id twice'], 'an unknown id beside it' => ['an unknown id beside it']]);

it('tells the model the reason of a denial given after such a refusal', function (string $form): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');

    $told = namedTell([namedOther($form)]);
    expect($told)->toBe('approval_pending', 'record() said '.json_encode($told));
    paySession()->deny($approval, 'The application has already done this.');
    namedSend($this);

    namedOutcome($this, [], [['ALICE', ['The application has already done this.']]]);
})->with(['its own id' => ['its own id'], 'the call id alone' => ['the call id alone']]);

it('refuses a result whose ids name two waiting calls, and leaves both as they were', function (string $form, string $code): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    $rows = DB::table('harness_thread_messages')->count();

    $told = namedTell([namedOther($form)]);
    $kept = DB::table('harness_thread_messages')->count() - $rows;
    payAnswer('decide()', [[$alice, true], [$bob, false]]);
    namedSend($this);

    expect($told)->toBe($code, 'record() said '.json_encode($told).', stored '.$kept.' rows, then a yes for ALICE and a no for BOB: ran '.json_encode($this->paid))
        ->and($kept)->toBe(0);
    namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']], ['BOB', ['User denied tool execution']]]);
})->with([
    'the id of the second call beside it' => ['the id of the second call beside it', 'unresolved_tool_result'],
    'its own id beside the second call id' => ['its own id beside the second call id', 'unresolved_tool_result'],
    'the call ids of both' => ['the call ids of both', 'approval_pending'],
]);

it('holds a call whose result was stored under its call id before its approval', function (string $form): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    namedKeep(namedOther($form));

    payAnswer('decide()', [[$approval, true]]);
    namedSend($this);

    namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
})->with(['the call id alone' => ['the call id alone'], 'the call id twice' => ['the call id twice'], 'an unknown id beside it' => ['an unknown id beside it']]);

it('holds the call when a reply without calls stands before a result under its call id', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('One moment.')));
    namedKeep(namedOther('the call id twice'));

    namedSend($this);

    namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
});

it('holds the one call a result names by its call id, and carries out the other', function (): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    byNameApprove($alice);
    namedKeep(namedOther('the call id alone'));

    payAnswer('decide()', [[$bob, true]]);
    namedSend($this);

    namedOutcome($this, ['BOB'], [['ALICE', ['FROM THE APP']], ['BOB', ['PAID BOB']]]);
});

it('holds the call a result names by its call id beside the tool of another call', function (): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1'], ['fc_2', 'ship', ['to' => 'BOB'], 'call_2']);
    byNameApprove($ann);
    namedKeep(new ToolResult('call_1', 'ship', ['to' => 'ANN'], 'FROM THE APP'));

    payAnswer('decide()', [[$bob, true]]);
    namedSend($this);

    namedOutcome($this, ['ship BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['SHIPPED BOB']]]);
});

it('gives a result to the call that has its id as its own before one that has it as its call id', function (): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['x1', 'pay', ['to' => 'ANN'], 'x2'], ['x2', 'pay', ['to' => 'BOB'], 'x3']);
    payWhileHeld(static fn (): ?Throwable => payAnswer('decide()', [[$bob, true]]));
    namedKeep(new ToolResult('x2', 'pay', ['to' => 'BOB'], 'FROM THE APP', 'x3'));

    payAnswer('decide()', [[$ann, true]]);
    namedSend($this);

    namedOutcome($this, ['ANN']);
});

it('starts neither call when the ids of a result name two', function (string $form): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    namedKeep(namedOther($form));

    payAnswer('decide()', [[$alice, true], [$bob, true]]);
    payAnswer('decide()', [[$alice, true]]);
    payAnswer('decide()', [[$bob, true]]);

    namedOutcome($this, []);
    expect(json_encode($this->requests))->not->toContain('FROM THE APP');
})->with(['the id of the second call beside it' => ['the id of the second call beside it'], 'its own id beside the second call id' => ['its own id beside the second call id'], 'the call ids of both' => ['the call ids of both']]);

it('tells the model that both calls may have run when the ids of a result name two', function (string $form): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    namedKeep(namedOther($form));

    payAnswer('decide()', [[$alice, true], [$bob, true]]);
    namedSend($this);

    $text = 'Tool call was interrupted, it may have run';
    namedOutcome($this, [], [['ALICE', [$text]], ['BOB', [$text]]]);
})->with(['the id of the second call beside it' => ['the id of the second call beside it'], 'its own id beside the second call id' => ['its own id beside the second call id'], 'the call ids of both' => ['the call ids of both']]);

it('holds a call that has one id only with a result under it', function (): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['call_1', 'pay', ['to' => 'ANN']]);
    namedKeep(namedOther('the call id alone'));
    payAnswer('decide()', [[$ann, true]]);

    namedOutcome($this, []);
});

it('does not run the call when a no is stored under its call id', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'call_1', 'approved' => false, 'reason' => null]]]);

    payAnswer('decide()', [[$approval, true]]);
    namedSend($this);

    namedOutcome($this, []);
});

/** A second question, which names the call by its call id: in the newest step, or in a later row of its own. */
function namedAskAgain(string $approval, bool $later = false, string $about = 'call_1'): void
{
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first();
    $payload = json_decode((string) $row->payload, true);
    $question = [...$payload['tool_approval_requests'][0], 'approval_id' => $approval, 'tool_call_id' => $about];
    if ($later) {
        payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [$question]]);

        return;
    }
    $payload['tool_approval_requests'][] = $question;
    DB::table('harness_thread_messages')->where('position', $row->position)->update(['payload' => json_encode($payload)]);
}

it('holds an approved call while a question that names it by its call id is open', function (bool $later): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    namedAskAgain('apr_second', $later);

    namedSend($this);

    namedOutcome($this, []);
})->with(['in the step' => [false], 'in a later row' => [true]]);

it('does not run a call when a question that names it by its call id is answered with a no', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    namedAskAgain('apr_second');
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_second', 'approved' => false, 'reason' => 'Stop.']]]);

    namedSend($this);

    namedOutcome($this, []);
});

it('starts nothing on a yes to a question that names a call only by its call id', function (): void {
    namedSetUp($this, 'openai');
    namedAsk($this, 'openai');
    namedAskAgain('apr_second');
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_second', 'approved' => true, 'reason' => null]]]);

    namedSend($this);

    namedOutcome($this, []);
});

it('carries out an approved call when a stored result has the id of no call', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    namedKeep(namedOther('an unknown id'));

    payAnswer('decide()', [[$approval, true]]);
    namedSend($this);

    namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']]]);
});

it('leaves a result with the id and the tool of an earlier call with that call', function (): void {
    namedSetUp($this, 'gemini');
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'look', [], 'c1')], [Thread::HOST_ROW => true])));
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'look', [], 'LOOKED', 'c1')])));
    [$ann] = namedStep(['c1', 'pay', ['to' => 'ANN']]);
    namedResult('c1', 'look', []);

    payAnswer('decide()', [[$ann, true]]);
    namedSend($this);

    namedOutcome($this, ['ANN']);
});

it('carries out an approved call beside a late result of an earlier call with its id only where results pair by the tool name', function (string $provider, array $ran, array $read): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    // The application runs the first call itself: nobody is asked about it.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'ANN'], 'c1')], [Thread::HOST_ROW => true])));
    [$bob] = namedStep(['c1', 'ship', ['to' => 'BOB']]);
    namedAnswers([$bob, true]);
    namedResult('c1', 'pay', ['to' => 'ANN']);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $ran, $read);
    }
})->with([
    'gemini' => ['gemini', ['ship BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['SHIPPED BOB']]]],
    'vertex' => ['vertex', ['ship BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['SHIPPED BOB']]]],
    'ollama' => ['ollama', ['ship BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['SHIPPED BOB']]]],
    // The later step is not sent, and the result behind it is not sent either.
    'openai' => ['openai', [], [['ANN', ['Tool call has no stored result, it may have run']]]],
]);

it('says that an earlier call may have run when its result lies behind a later step with its id and another tool', function (bool $ended): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['c1', 'pay', ['to' => 'ANN']]);
    if ($ended) {
        // What an earlier version stored for the call when the later step came.
        payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'ANN'], 'Tool call was not run because a later step replaced it', 'c1')])),
            'harness_replaced' => ['approval_ids' => [$ann]], 'harness_new_outcomes' => true]);
    }
    [$bob] = namedStep(['c1', 'ship', ['to' => 'BOB']]);
    namedAnswers([$bob, true]);
    namedResult('c1', 'pay', ['to' => 'ANN']);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', ['Tool call has no stored result, it may have run']]]);
    }
})->with(['it was stored as not run' => [true], 'it has no outcome' => [false]]);

it('does not run an approved call after a result for an earlier call with its id and tool, and takes that result without an error', function (): void {
    namedSetUp($this, 'gemini');
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['c1', 'pay', ['to' => 'ANN']]);
    // What the harness stored for the call when the later step came.
    payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'ANN'], 'Tool call was not run because a later step replaced it', 'c1')])),
        'harness_replaced' => ['approval_ids' => [$ann]], 'harness_new_outcomes' => true]);
    [$bob] = namedStep(['c1', 'pay', ['to' => 'BOB']]);
    namedAnswers([$bob, true]);

    expect(namedTell([new ToolResult('c1', 'pay', ['to' => 'ANN'], 'FROM THE APP', 'c1')]))->toBeNull();
    namedSend($this);
    namedSend($this, 'again');

    namedOutcome($this, [], [['ANN', ['Tool call was not run because a later step replaced it']], ['BOB', ['FROM THE APP']]]);
    expect($this->ended)->toBeNull();
});

it('holds the call with a result under its own tool name, and carries it out without a result', function (string $provider, bool $result): void {
    namedSetUp($this, $provider);
    [$call, $approval] = namedAsk($this, $provider);
    byNameApprove($approval);
    if ($result) {
        expect(namedRecord($call, 'pay'))->toBeNull();
    }

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $result ? [] : ['ALICE'], [['ALICE', [$result ? 'FROM THE APP' : 'PAID ALICE']]]);
    }
})->with([
    'openai, a result' => ['openai', true],
    'openai, no result' => ['openai', false],
    'gemini, a result' => ['gemini', true],
    'gemini, no result' => ['gemini', false],
]);

/** What a call reads beside a second question about it, and beside a question that names no call of its step. */
const NAMED_TWO_QUESTIONS = 'Not run: this call has more than one question, so it is not clear which answer belongs to it.';
const NAMED_NO_CALL = 'Not run: a question or an answer stored for this step cannot be read, so it is not clear whether this call may run.';

it('closes an approved call beside a later question that can mean it, and starts it in no later turn', function (string $about, bool $answered, string $text): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => 'apr_second', 'tool_call_id' => $about, 'arguments_format' => 1]]]);
    if ($answered) {
        payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_second', 'approved' => true, 'reason' => null]]]);
    }

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', [$text]]]);
    }
})->with([
    'its call id, open' => ['call_1', false, NAMED_TWO_QUESTIONS],
    'its call id, answered yes' => ['call_1', true, NAMED_TWO_QUESTIONS],
    'no call, open' => ['fc_9', false, NAMED_NO_CALL],
    'no call, answered yes' => ['fc_9', true, NAMED_NO_CALL],
]);

it('answers a call nobody decided beside a question about no call, and a later approval does not run it', function (bool $later): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    namedAskAgain('apr_second', $later, 'fc_9');

    namedSend($this);
    payAnswer('decide()', [[$approval, true]]);
    namedSend($this, 'again');

    namedOutcome($this, [], [['ALICE', ['No approval response provided']]]);
})->with(['in the step' => [false], 'in a later row' => [true]]);

it('carries out an approved call beside a later question about another call of its step', function (): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice] = payAsk();
    byNameApprove($alice);
    payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => 'apr_third', 'tool_call_id' => 'fc_2', 'arguments_format' => 1]]]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ALICE']);
    }
});

it('takes a result with the id of an approved call under any tool name, and does not run the call', function (string $tool): void {
    namedSetUp($this, 'gemini');
    [$call, $approval] = namedAsk($this, 'gemini');
    byNameApprove($approval);

    $told = namedRecord($call, $tool);
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
    }
    expect($told)->toBeNull();
})->with(['empty name' => [''], 'name of no tool' => ['other']]);

it('leaves a result that was stored before its call to an earlier use of the id', function (): void {
    namedSetUp($this, 'gemini');
    payStore('user', ['content' => 'go']);
    namedResult('c1', 'pay', ['to' => 'ANN']);
    [$ann] = namedStep(['c1', 'pay', ['to' => 'ANN']]);

    payAnswer('decide()', [[$ann, true]]);
    namedSend($this);

    namedOutcome($this, ['ANN']);
});

it('holds an approved call whose result lies in a row with a copied mark', function (array $row, ?string $run, ?string $read): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], ...$row], $run);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', [$read ?? 'Tool call has no stored result, it may have run']]]);
    }
})->with(function (): array {
    $own = ['tool_call_id' => 'fc_1', 'tool_call_result_id' => 'call_1', 'args' => ['to' => 'ALICE'], 'result' => 'FROM THE APP', 'artifacts' => []];
    $start = ['harness_started' => ['tool_call_id' => 'fc_9', 'tool_name' => 'pay', 'approval_id' => 'apr_9'], 'harness_answers_step' => ['position' => 2]];

    return [
        'a start mark' => [['tool_results' => [['tool_name' => 'pay'] + $own]] + $start, 'run_app', 'FROM THE APP'],
        'a start mark, another tool name' => [['tool_results' => [['tool_name' => 'other'] + $own]] + $start, 'run_app', 'FROM THE APP'],
        'a start mark, no tool name' => [['tool_results' => [$own]] + $start, 'run_app', null],
        'a start mark, beside the list' => [['tool_name' => 'pay'] + $own + $start, 'run_app', null],
        'a start mark, beside the list, no run' => [['tool_name' => 'pay'] + $own + $start, null, null],
        'the mark of a version that records starts' => [['tool_results' => [['tool_name' => 'pay'] + $own], 'harness_records_starts' => true], null, 'FROM THE APP'],
    ];
});

/** A step whose second call has the first one's own id as its call id. @return list<string> the ids of its questions */
function namedShared(object $test, string $provider = 'openai'): array
{
    namedSetUp($test, $provider);
    payStore('user', ['content' => 'go']);

    return namedStep(['call_1', 'pay', ['to' => 'ANN'], 'call_9'], ['fc_2', 'pay', ['to' => 'BOB'], 'call_1']);
}

/** A row of answers past every check, each as [approval id, value], with the mark the session's own answers carry. */
function namedAnswers(array ...$answers): void
{
    payStore('tool_result', [Thread::RECORDS_STARTS => true, 'tool_results' => [], 'tool_approval_responses' => array_map(static fn (array $answer): array => ['approval_id' => $answer[0], 'approved' => $answer[1], 'reason' => null], $answers)]);
}

/** A row without calls that asks `$approval` for `$about`. */
function namedLater(string $approval, string $about): void
{
    payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => $approval, 'tool_call_id' => $about, 'arguments_format' => 1]]]);
}

it('holds both calls when the id of a result is the own id of one and the call id of the other', function (string $provider, string $id, ?string $key): void {
    [$ann, $bob] = namedShared($this, $provider);
    namedAnswers([$ann, true], [$bob, true]);
    namedKeep(new ToolResult($id, 'pay', ['to' => 'ANN'], 'FROM THE APP', $key));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', ['FROM THE APP']], ['BOB', ['Tool call was interrupted, it may have run']]]);
    }
})->with([
    'openai, beside an unknown id' => ['openai', 'mine', 'call_1'],
    'gemini, the id twice' => ['gemini', 'call_1', 'call_1'],
    'gemini, the id alone' => ['gemini', 'call_1', null],
]);

it('carries out the other call of such a step when both ids of the result fit the first', function (): void {
    [$ann, $bob] = namedShared($this);
    namedKeep(new ToolResult('call_1', 'pay', ['to' => 'ANN'], 'FROM THE APP', 'call_9'));
    namedAnswers([$ann, true], [$bob, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['PAID BOB']]]);
    }
});

it('reads a result under an id that one call has as its own and a later one as its call id for neither', function (string $provider, string $own): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    namedStep(['call_1', 'pay', ['to' => 'ANN'], 'call_9']);
    if ($own === 'the earlier one') {
        namedKeep(new ToolResult('call_1', 'pay', ['to' => 'ANN'], 'PAID ANN', 'call_9'));
    }
    [$bob] = namedStep(['fc_2', 'pay', ['to' => 'BOB'], 'call_1']);
    namedAnswers([$bob, true]);
    $paid = new ToolResult('fc_2', 'pay', ['to' => 'BOB'], 'PAID BOB', 'call_1');
    if ($own === 'the later one, before it') {
        namedKeep($paid);
    }
    // Only the id both calls have says which call it is for.
    namedKeep($provider === 'openai' ? new ToolResult('mine', 'pay', ['to' => 'ANN'], 'FROM THE APP', 'call_1') : new ToolResult('call_1', 'pay', ['to' => 'ANN'], 'FROM THE APP'));
    if ($own === 'the later one, after it') {
        namedKeep($paid);
    }

    $text = 'Tool call was interrupted, it may have run';
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', [$own === 'the earlier one' ? 'PAID ANN' : $text]], ['BOB', [str_starts_with($own, 'the later one') ? 'PAID BOB' : $text]]]);
    }
})->with(['openai', 'gemini'])->with(['neither has its own' => ['neither'], 'the earlier one has' => ['the earlier one'], 'the later one has, stored before it' => ['the later one, before it'], 'the later one has, stored after it' => ['the later one, after it']]);

it('starts no call under a result with one id twice that is both ids of an earlier call and the call id of a later one', function (string $provider, array $read): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    // The application runs the first call itself: nobody is asked about it.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('call_1', 'pay', ['to' => 'ANN'], 'call_1')], [Thread::HOST_ROW => true])));
    [$bob] = namedStep(['fc_2', 'pay', ['to' => 'BOB'], 'call_1']);
    namedAnswers([$bob, true]);
    namedResult('call_1', 'pay', ['to' => 'BOB']);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], $read);
    }
})->with([
    'gemini' => ['gemini', [['ANN', ['Tool call was interrupted, it may have run']], ['BOB', ['Tool call was interrupted, it may have run']]]],
    // The later step takes the call id of an earlier one: it is not sent, and the result behind it is not sent either.
    'openai' => ['openai', [['ANN', ['Tool call has no stored result, it may have run']]]],
]);

it('gives a result under the second id of an earlier call to that call, and runs the later one with its id once', function (string $provider, string $id, ?string $key, bool $ended): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    if ($ended) {
        // What an earlier version stored for the call when the later step came.
        payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'Tool call was not run because a later step replaced it', 'call_1')])),
            'harness_replaced' => ['approval_ids' => [$ann]], 'harness_new_outcomes' => true]);
    }
    [$bob] = namedStep(['fc_1', 'pay', ['to' => 'BOB'], 'call_2']);
    namedAnswers([$bob, true]);
    namedKeep(new ToolResult($id, 'pay', ['to' => 'ANN'], 'FROM THE APP', $key));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['PAID BOB']]]);
    }
    expect($this->ended)->toBeNull();
})->with(['openai', 'gemini'])->with(['the second id alone' => ['call_1', null], 'the second id twice' => ['call_1', 'call_1'], 'both ids' => ['fc_1', 'call_1']])
    ->with(['the earlier call has no outcome' => [false], 'the earlier call was stored as not run' => [true]]);

it('reads a result without an id for the call that has its call id as such, and holds the one that has it as its own id', function (string $provider): void {
    [$ann, $bob] = namedShared($this, $provider);
    namedAnswers([$ann, true], [$bob, true]);
    namedKeep(new ToolResult('', 'pay', ['to' => 'BOB'], 'FROM THE APP', 'call_1'));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', ['Tool call was interrupted, it may have run']], ['BOB', ['FROM THE APP']]]);
    }
})->with(['openai', 'gemini']);

it('reads a result without an id once for the only call its call id fits, and carries out the other call of the step', function (): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1'], ['fc_2', 'pay', ['to' => 'BOB'], 'call_2']);
    namedAnswers([$ann, true], [$bob, true]);
    namedKeep(new ToolResult('', 'pay', ['to' => 'BOB'], 'FROM THE APP', 'call_2'));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ANN'], [['ANN', ['PAID ANN']], ['BOB', ['FROM THE APP']]]);
    }
});

it('never reads a result that names a call by its call id only in place of the output its tool gave', function (string $provider, array $earlier, array $later, bool $behind, string $ann): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    // The application runs the first call itself: nobody is asked about it.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall($earlier[0], 'pay', ['to' => 'ANN'], $earlier[1])], [Thread::HOST_ROW => true])));
    [$bob] = namedStep([$later[0], 'pay', ['to' => 'BOB'], $later[1]]);
    namedAnswers([$bob, true]);
    // What an earlier version stored for the call it ran names no step.
    $rows = [
        [MessageMapper::toArray(new ToolResultMessage([new ToolResult($later[0], 'pay', ['to' => 'BOB'], 'PAID BOB', $later[1])])), 'run-earlier'],
        [MessageMapper::toArray(new ToolResultMessage([new ToolResult('mine', 'pay', ['to' => 'BOB'], 'FROM THE APP', 'call_1')])), null],
    ];
    foreach ($behind ? $rows : array_reverse($rows) as [$row, $run]) {
        payStore('tool_result', $row, $run);
    }

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', [$ann]], ['BOB', ['PAID BOB']]]);
    }
})->with([
    'openai, the own id of the earlier call, behind the output' => ['openai', ['call_1', 'call_9'], ['fc_2', 'call_1'], true, 'Tool call was interrupted, it may have run'],
    'openai, the own id of the earlier call, before the output' => ['openai', ['call_1', 'call_9'], ['fc_2', 'call_1'], false, 'Tool call was interrupted, it may have run'],
    'gemini, the own id of the earlier call, behind the output' => ['gemini', ['call_1', 'call_9'], ['fc_2', 'call_1'], true, 'Tool call was interrupted, it may have run'],
    'gemini, the own id of the earlier call, before the output' => ['gemini', ['call_1', 'call_9'], ['fc_2', 'call_1'], false, 'Tool call was interrupted, it may have run'],
    'openai, the own id of the later call, behind the output' => ['openai', ['fc_1', 'call_1'], ['call_1', 'call_2'], true, 'Tool call has no stored result, it may have run'],
    'openai, the own id of the later call, before the output' => ['openai', ['fc_1', 'call_1'], ['call_1', 'call_2'], false, 'Tool call has no stored result, it may have run'],
    'gemini, the own id of the later call, behind the output' => ['gemini', ['fc_1', 'call_1'], ['call_1', 'call_2'], true, 'Tool call has no stored result, it may have run'],
    'gemini, the own id of the later call, before the output' => ['gemini', ['fc_1', 'call_1'], ['call_1', 'call_2'], false, 'Tool call has no stored result, it may have run'],
    'gemini, the call id of both, behind the output' => ['gemini', ['fc_1', 'call_1'], ['fc_2', 'call_1'], true, 'Tool call has no stored result, it may have run'],
    'gemini, the call id of both, before the output' => ['gemini', ['fc_1', 'call_1'], ['fc_2', 'call_1'], false, 'Tool call has no stored result, it may have run'],
]);

it('reads a result under the own id of a call beside the output of its tool as before', function (string $provider, string $read): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedAnswers([$ann, true]);
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'PAID ANN', 'call_1')])), 'run-earlier');
    namedKeep(new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'FROM THE APP', 'call_1'));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ANN', [$read]]]);
    }
})->with([
    'gemini, the later one' => ['gemini', 'FROM THE APP'],
    'openai, the first one' => ['openai', 'PAID ANN'],
]);

it('keeps the output of an earlier call when a result for it lies behind a later step with its id, and reads that result without one', function (string $provider, string $id, ?string $key, bool $paid): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    if ($paid) {
        // What an earlier version stored for the call it ran names no step.
        namedAnswers([$ann, true]);
        payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'PAID ANN', 'call_1')])), 'run-earlier');
    }
    [$bob] = namedStep(['fc_1', 'pay', ['to' => 'BOB'], 'call_2']);
    namedAnswers([$bob, true]);
    namedKeep(new ToolResult($id, 'pay', ['to' => 'ANN'], 'FROM THE APP', $key));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['BOB'], [['ANN', [$paid ? 'PAID ANN' : 'FROM THE APP']], ['BOB', ['PAID BOB']]]);
    }
})->with(['openai', 'gemini'])->with(['the call id alone' => ['call_1', null], 'the call id twice' => ['call_1', 'call_1'], 'both ids' => ['fc_1', 'call_1']])->with(['its output is stored' => [true], 'nothing is stored for it' => [false]]);

/** How many stored results hold the application's text. */
function namedStoredTimes(): int
{
    return substr_count(DB::table('harness_thread_messages')->where('type', 'tool_result')->pluck('payload')->implode(' '), 'FROM THE APP');
}

it('never stores a result that names a call by its call id only again when it answers another call of the step', function (string $provider, ?string $key, ?bool $answer, array $ran, string $read): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1'], ['fc_2', 'pay', ['to' => 'BOB'], 'call_2']);
    namedKeep(new ToolResult('call_1', 'pay', ['to' => 'ANN'], 'FROM THE APP', $key));
    namedAnswers([$ann, true], ...($answer === null ? [] : [[$bob, $answer]]));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $ran, [['ANN', ['FROM THE APP']], ['BOB', [$read]]]);
    }
    expect(namedStoredTimes())->toBe(1);
})->with(['openai', 'gemini'])->with(['the call id alone' => [null], 'the call id twice' => ['call_1']])->with([
    'the other call approved' => [true, ['BOB'], 'PAID BOB'],
    'the other call denied' => [false, [], 'User denied tool execution'],
    'the other call unanswered' => [null, [], 'No approval response provided'],
]);

it('never stores a result for an earlier call again under a later step with its id whose call has an output', function (?bool $answer, array $ran, ?string $read): void {
    namedSetUp($this, 'gemini');
    payStore('user', ['content' => 'go']);
    namedStep(['c1', 'pay', ['to' => 'ANN']]);
    [$bob, $carol] = namedStep(['c1', 'pay', ['to' => 'BOB']], ['c2', 'pay', ['to' => 'CAROL']]);
    // What an earlier version stored for the call it ran names no step.
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'BOB'], 'PAID BOB', 'c1')])), 'run-earlier');
    namedResult('c1', 'pay', ['to' => 'ANN']);
    namedAnswers([$bob, true], ...($answer === null ? [] : [[$carol, $answer]]));

    namedSend($this);
    namedSend($this, 'again');

    namedOutcome($this, $ran);
    expect(namedStoredTimes())->toBe(1);
    if ($read !== null) {
        expect(array_slice(namedRead($this), 1))->toBe([['BOB', ['PAID BOB']], ['CAROL', [$read]]]);
    }
})->with([
    'the other call denied' => [false, [], 'User denied tool execution'],
    'the other call unanswered' => [null, [], null],
]);

it('leaves no result out behind a later step whose call has the arguments of the earlier one too', function (): void {
    namedSetUp($this, 'gemini');
    $ignored = [];
    Event::listen(ResultRowIgnored::class, static function (ResultRowIgnored $event) use (&$ignored): void {
        $ignored[] = $event->position;
    });
    payStore('user', ['content' => 'go']);
    namedStep(['c1', 'pay', ['to' => 'ANN']]);
    [$ann, $carol] = namedStep(['c1', 'pay', ['to' => 'ANN']], ['c2', 'pay', ['to' => 'CAROL']]);
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'ANN'], 'PAID ANN', 'c1')])), 'run-earlier');
    namedResult('c1', 'pay', ['to' => 'ANN']);
    namedAnswers([$ann, true], [$carol, false]);

    namedSend($this);
    namedSend($this, 'again');

    // The two results are for one call by all they say: the later one is read.
    // The call of the earlier step waited for an answer when the later step came.
    namedOutcome($this, []);
    expect($ignored)->toBe([])
        ->and(namedStoredTimes())->toBe(1)
        ->and(namedRead($this))->toBe([['ANN', ['Tool call was not run because a later step replaced it']], ['ANN', ['FROM THE APP']], ['CAROL', ['User denied tool execution']]]);
});

// A known limit, not the wanted result: while a call of the later step is open,
// the result for the call of the earlier step is still sent, behind the others
// and with no call of its own.
it('leaves no result out behind a later step while one of its calls has none', function (): void {
    namedSetUp($this, 'gemini');
    $ignored = [];
    Event::listen(ResultRowIgnored::class, static function (ResultRowIgnored $event) use (&$ignored): void {
        $ignored[] = $event->position;
    });
    payStore('user', ['content' => 'go']);
    namedStep(['c1', 'pay', ['to' => 'ANN']]);
    // Nobody is asked about the call of look, so it stays open.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'BOB'], 'c1'), new ToolCall('c2', 'look', [], 'c2')], [Thread::HOST_ROW => true],
        [new ToolApprovalRequest('apr_bob', 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'BOB'], 'PAID BOB', 'c1')])), 'run-earlier');
    namedResult('c1', 'pay', ['to' => 'ANN']);
    namedAnswers(['apr_bob', true]);

    namedSend($this);
    namedSend($this, 'again');

    // Each call reads its own text at its place. The result that is left stands behind them.
    namedOutcome($this, []);
    expect($ignored)->toBe([])
        ->and(namedStoredTimes())->toBe(1)
        ->and(array_slice(namedRead($this), 1))->toBe([['BOB', ['PAID BOB']], ['', ['Tool call has no stored result, it may have run']], [1 => ['FROM THE APP']]]);
});

// The result for the first call stands behind the later step that uses its id
// again. Core cannot tell which call each result belongs to, so it starts
// nothing. The conversation goes on once no approved call is left.
it('refuses the turn that would run an approved call of a step that uses an earlier id again, until the call is denied or the application stores its result', function (string $provider, string $way): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    namedStep(['c1', 'pay', ['to' => 'ANN']]);
    [$bob, $carol] = namedStep(['c1', 'pay', ['to' => 'BOB']], ['c2', 'pay', ['to' => 'CAROL']]);
    payStore('tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('c1', 'pay', ['to' => 'BOB'], 'PAID BOB', 'c1')])), 'run-earlier');
    namedResult('c1', 'pay', ['to' => 'ANN']);
    namedAnswers([$bob, true], [$carol, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);
        expect($this->paid)->toBe([])
            ->and($this->ended)->toBe('duplicate_tool_call_id')
            ->and($this->requests)->toBe([]);
        $this->ended = null;
    }

    if ($way === 'a denial') {
        expect(payAnswer('decide()', [[$carol, false]]))->toBeNull();
    } else {
        expect(namedTell([new ToolResult('c2', 'pay', ['to' => 'CAROL'], 'DONE BY HAND', 'c2')]))->toBeNull();
    }
    namedSend($this, 'go on');

    expect($this->paid)->toBe([])
        ->and($this->ended)->toBeNull()
        ->and($this->requests)->toHaveCount($way === 'a denial' ? 2 : 1)
        ->and(str_contains((string) json_encode($this->requests), 'DONE BY HAND'))->toBe($way !== 'a denial');
})->with(['gemini', 'vertex', 'ollama'])->with(['a denial', 'a result of the application']);

it('stores a result under both ids of its call, or one of the harness, once when a run answers another call of the step', function (string $provider, bool $harness): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1'], ['fc_2', 'pay', ['to' => 'BOB'], 'call_2']);
    $step = (int) DB::table('harness_thread_messages')->max('position');
    payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'FROM THE APP', 'call_1')])),
        ...($harness ? ['harness_answers_step' => ['position' => $step]] : [])], $harness ? 'run-earlier' : null);
    namedAnswers([$ann, true], [$bob, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['BOB'], [['ANN', ['FROM THE APP']], ['BOB', ['PAID BOB']]]);
    }
    expect(namedStoredTimes())->toBe(1);
})->with(['openai', 'gemini'])->with(['of the application' => [false], 'of the harness' => [true]]);

it('never stores the output of an earlier call again when a run answers a later step with its id', function (string $provider, string $form, string $read): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ANN'], 'call_1')], [Thread::HOST_ROW => true])));
    $step = (int) DB::table('harness_thread_messages')->max('position');
    // Recorded while the first call ran: only the second call of this step is asked about.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'BOB'], 'call_2'), new ToolCall('fc_3', 'pay', ['to' => 'CAROL'], 'call_3')], [Thread::HOST_ROW => true],
        [new ToolApprovalRequest('apr_carol', 'fc_3', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ANN'], 'PAID ANN', 'call_1')])), 'harness_answers_step' => ['position' => $step]], 'run-earlier');
    if ($form === 'of the application') {
        namedKeep(new ToolResult('fc_1', 'pay', [], 'FROM THE APP', 'call_2'));
    } elseif ($form === 'of the harness') {
        payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'BOB'], 'PAID BOB', 'call_2')])), 'harness_answers_step' => ['position' => $step + 1]], 'run-later');
    }
    namedAnswers(['apr_carol', true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['CAROL'], [['ANN', ['PAID ANN']], ['BOB', [$read]], ['CAROL', ['PAID CAROL']]]);
    }
    expect(substr_count(DB::table('harness_thread_messages')->where('type', 'tool_result')->pluck('payload')->implode(' '), 'PAID ANN'))->toBe(1);
})->with([
    'openai, the later call has a result of the application' => ['openai', 'of the application', 'FROM THE APP'],
    'gemini, the later call has a result of the application' => ['gemini', 'of the application', 'FROM THE APP'],
    'openai, the later call has its own output' => ['openai', 'of the harness', 'PAID BOB'],
    'gemini, the later call has its own output' => ['gemini', 'of the harness', 'PAID BOB'],
    'openai, the later call has no result' => ['openai', 'none', 'Tool call has no stored result, it may have run'],
]);

it('reads the output of the second call for the second call when the first has no result', function (string $provider): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    // Nobody was asked about the first call.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'BOB'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'CAROL'], 'call_2')], [Thread::HOST_ROW => true],
        [new ToolApprovalRequest('apr_carol', 'fc_2', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    namedAnswers(['apr_carol', true]);

    foreach (['next', 'again', 'last'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['CAROL'], [
            ['BOB', ['Tool call has no stored result, it may have run']],
            ['CAROL', ['PAID CAROL']],
        ]);
    }
})->with(['gemini', 'ollama', 'openai']);

it('runs neither call after a no under an id that is the own id of one and the call id of the other', function (bool $first): void {
    [$ann, $bob] = namedShared($this);
    $first ? namedAnswers(['call_1', false], [$ann, true], [$bob, true]) : namedAnswers([$ann, true], [$bob, true], ['call_1', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
})->with(['before the approvals' => [true], 'after them' => [false]]);

it('leaves the other call alone when a no is stored under an id only one call has', function (): void {
    [$ann, $bob] = namedShared($this);
    namedAnswers([$ann, true], [$bob, true], ['fc_2', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ANN']);
    }
});

it('does not run a call after a no under its call id when that id was answered before the step', function (bool $between): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    namedAnswers(['call_1', false]);
    if ($between) {
        payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_0', 'look', [], 'call_0')], [Thread::HOST_ROW => true])));
        namedKeep(new ToolResult('fc_0', 'look', [], 'LOOKED', 'call_0'));
    }
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedAnswers([$ann, true], ['call_1', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
})->with(['directly before it' => [false], 'before a step between them' => [true]]);

it('starts neither call beside a later question under an id that both have', function (): void {
    [$ann, $bob] = namedShared($this);
    namedAnswers([$ann, true], [$bob, true]);
    namedLater('apr_second', 'call_1');

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
});

it('does not start a call whose approval id a later question about no call repeats, and carries out the other', function (): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    namedLater($alice, 'fc_9');
    namedAnswers([$alice, true], [$bob, true], [$alice, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['BOB']);
    }
});

it('stores and sends the same for a second question under the call id as for one under the own id', function (): void {
    namedSetUp($this, 'openai');
    $seen = [];
    foreach (['fc_1', 'call_1'] as $about) {
        // A participant of its own: a session and a conversation nothing was stored in.
        Participant::query()->update(['name' => 'Old']);
        DB::table('harness_thread_messages')->delete();
        $this->requests = [];
        [, $approval] = namedAsk($this, 'openai');
        namedAskAgain('apr_second', about: $about);
        namedAnswers([$approval, true]);
        $step = (int) DB::table('harness_thread_messages')->max('position');

        namedSend($this);
        namedSend($this, 'again');

        expect($this->ended)->toBeNull()->and($this->paid)->toBe([])->and($this->requests)->toHaveCount(3);
        $rows = DB::table('harness_thread_messages')->where('position', '>', $step)->orderBy('position')->get(['type', 'payload'])->all();
        $text = str_replace($approval, 'apr_first', json_encode([$rows, array_slice($this->requests, 1)], JSON_THROW_ON_ERROR));
        // The id of a run is another one each time, and so is the moment a step was marked.
        $seen[] = preg_replace(['/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|\b01[0-9a-hjkmnp-tv-z]{24}\b/i', '/(recovered_at\W+)[\dTZ:.-]+/'], ['run', '$1time'], $text);
    }

    expect($seen[1])->toBe($seen[0]);
});

it('keeps a result whose ids name two calls in the conversation, and sends one text for each call instead', function (string $form): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    namedKeep(namedOther($form));
    $kept = DB::table('harness_thread_messages')->orderByDesc('position')->first(['id', 'payload']);
    namedAnswers([$alice, true], [$bob, true]);

    $text = 'Tool call was interrupted, it may have run';
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, [], [['ALICE', [$text]], ['BOB', [$text]]]);
        expect($this->ended)->toBeNull()
            ->and(json_encode($this->requests))->not->toContain('FROM THE APP')
            ->and(DB::table('harness_thread_messages')->where('id', $kept->id)->value('payload'))->toBe($kept->payload);
    }
})->with(['the id of the second call beside it' => ['the id of the second call beside it'], 'its own id beside the second call id' => ['its own id beside the second call id']]);

it('starts no call of a step that also asks about a call it does not have', function (array $about, ?bool $answer): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    foreach ($about as $at => $id) {
        namedAskAgain('apr_more_'.$at, about: $id);
    }
    namedAnswers([$approval, true], ...($answer === null ? [] : [['apr_more_0', $answer]]));

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
    expect($this->ended)->toBeNull()->and($this->requests)->toHaveCount(3);
})->with([
    'one question' => [['fc_8'], null],
    'one, answered yes' => [['fc_8'], true],
    'one, answered no' => [['fc_8'], false],
    'two, about two such calls' => [['fc_8', 'fc_9'], null],
    'two, about the same one' => [['fc_9', 'fc_9'], null],
]);

it('starts no call beside a later question about no call that is answered with a no', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    namedLater('apr_second', 'fc_9');
    namedAnswers([$approval, true], ['apr_second', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
});

it('goes on after a step held by a question about no call, and carries out a new call the person approves', function (bool $later): void {
    namedSetUp($this, 'gemini');
    [, $approval] = namedAsk($this, 'gemini');
    namedAskAgain('apr_second', $later, 'fc_9');
    namedAnswers([$approval, true]);

    namedSend($this);
    namedSend($this, 'again');
    namedOutcome($this, []);
    expect($this->ended)->toBeNull()->and($this->requests)->toHaveCount(3);

    [, $new] = namedAsk($this, 'gemini');
    expect(payAnswer('decide()', [[$new, true]]))->toBeNull();
    namedSend($this, 'last');

    namedOutcome($this, ['ALICE']);
})->with(['in the step' => [false], 'in a later row' => [true]]);

/** A finished step that asked `apr_old` about its call fc_0. */
function namedFinished(): void
{
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_0', 'pay', ['to' => 'CAROL'], 'call_0')], [Thread::HOST_ROW => true], [new ToolApprovalRequest('apr_old', 'fc_0', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    namedAnswers(['apr_old', true]);
    namedKeep(new ToolResult('fc_0', 'pay', ['to' => 'CAROL'], 'PAID CAROL', 'call_0'));
}

it('carries out an approved call beside a question under the approval id of an earlier step', function (): void {
    namedSetUp($this, 'openai');
    namedFinished();
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedLater('apr_old', 'fc_9');
    namedAnswers([$ann, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ANN']);
    }
});

it('carries out the approved call of the model that was served when the step also asks about a call of the one before it, and about no other', function (array $asked, bool $kept, array $ran): void {
    namedSetUp($this, 'openai');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    $use = static fn (string $id, string $to): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'pay', 'input' => ['to' => $to]];
    $call = static fn (string $id, string $to): array => ['id' => $id, 'name' => 'pay', 'arguments' => ['to' => $to], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null];
    $question = static fn (string $approval, string $id): array => ['approval_id' => $approval, 'tool_call_id' => $id, 'arguments_format' => 1];
    payStore('user', ['content' => 'go']);
    payStore('assistant', [
        'content' => 'Checking.', 'tool_calls' => [...($kept ? [$call('toolu_1', 'ANN')] : []), $call('toolu_2', 'BOB')], Thread::RECORDS_STARTS => true,
        'additional_content' => ['stop_reason' => 'tool_use', 'content_blocks' => [$use('toolu_1', 'ANN'), ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']], ['type' => 'text', 'text' => 'Checking.'], $use('toolu_2', 'BOB')]],
        'tool_approval_requests' => [...array_map(static fn (string $id): array => $question('apr_'.$id, $id), $asked), $question('apr_2', 'toolu_2')],
    ]);
    namedAnswers(['apr_2', true]);

    // The made-up reply is one of another provider: only what ran is looked at.
    namedSend($this);

    namedOutcome($this, $ran);
})->with([
    'the call before the fallback' => [['toolu_1'], true, ['BOB']],
    'the same, that call no longer stored' => [['toolu_1'], false, ['BOB']],
    'a call nobody made' => [['toolu_9'], true, []],
    'both' => [['toolu_1', 'toolu_9'], true, []],
]);

it('keeps the provider options and the cache hint of a step whose call before the fallback is dropped', function (array $calls, array $asked): void {
    $use = static fn (string $id): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'pay', 'input' => ['to' => 'ANN']];
    $step = new AssistantMessage('Checking.', array_map(static fn (string $id): ToolCall => new ToolCall($id, 'pay', ['to' => 'ANN']), $calls),
        ['content_blocks' => [$use('toolu_1'), ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']], $use('toolu_2')]],
        array_map(static fn (string $id): ToolApprovalRequest => new ToolApprovalRequest('apr_'.$id, $id, ToolApprovalRequest::ARGUMENTS_AS_SENT), $asked));
    $step->withProviderOptions(['cacheType' => 'ephemeral']);
    $step->withCacheHint(CacheStability::Stable, '1h');

    $kept = FallbackCalls::served($step);

    expect($kept)->toBeInstanceOf(AssistantMessage::class)
        ->and(array_map(static fn (ToolCall $call): string => $call->id, $kept->toolCalls))->toBe(['toolu_2'])
        ->and(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $kept->toolApprovalRequests))->toBe(['toolu_2'])
        ->and($kept->additionalContent)->toBe($step->additionalContent)
        ->and($kept->providerOptions())->toBe(['cacheType' => 'ephemeral'])
        ->and($kept->cacheStability())->toBe(CacheStability::Stable)
        ->and($kept->cacheTtl())->toBe('1h');
})->with([
    'its call' => [['toolu_1', 'toolu_2'], ['toolu_2']],
    'its call and its question' => [['toolu_1', 'toolu_2'], ['toolu_1', 'toolu_2']],
    'its question only' => [['toolu_2'], ['toolu_1', 'toolu_2']],
]);

it('does not run a call after a no with a space behind the id of its question', function (string $way, bool $first): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    if (! $first) {
        byNameApprove($approval);
    }

    try {
        match ($way) {
            'deny()' => paySession()->deny($approval.' '),
            'decide()' => paySession()->decide([new ToolApprovalResponse($approval.' ', false)]),
            'record()' => paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($approval.' ', false)])]),
        };
        $told = null;
    } catch (Throwable $failure) {
        $told = $failure::class;
    }
    if ($first) {
        payAnswer('decide()', [[$approval, true]]);
    }
    namedSend($this);

    namedOutcome($this, []);
    expect($told)->toBeNull();
})->with(['deny()', 'decide()', 'record()'])->with(['before the approval' => [true], 'after it' => [false]]);

it('takes a no under the call id of an approved call, and does not run the call', function (): void {
    namedSetUp($this, 'openai');
    [, $approval] = namedAsk($this, 'openai');
    byNameApprove($approval);

    $told = namedTell([], [new ToolApprovalResponse('call_1', false)]);
    namedSend($this);

    namedOutcome($this, []);
    expect($told)->toBeNull();
});

it('stops only the call a no names by its call id, and carries out the one approved beside it', function (string $way, bool $first): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice] = payAsk();
    $answers = [new ToolApprovalResponse($alice, true), new ToolApprovalResponse('call_2', false, 'Not today.')];
    $answers = $first ? array_reverse($answers) : $answers;

    match ($way) {
        'decide()' => paySession()->decide($answers),
        'streamDecision()' => iterator_to_array(paySession()->streamDecision($answers), false),
        'record()' => paySession()->thread()->record([new ToolResultMessage([], $answers)]),
    };
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']], ['BOB', ['Not today.']]]);
    }
})->with(['decide()', 'streamDecision()', 'record()'])->with(['the no first' => [true], 'the yes first' => [false]]);

it('stops only the call that deny() names by its call id', function (): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice] = payAsk();
    byNameApprove($alice);

    paySession()->deny('call_2', 'Not today.');
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']], ['BOB', ['Not today.']]]);
    }
});

it('carries out only the other of two approved calls when a no names one by its call id', function (bool $first): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    $first ? namedAnswers(['call_2', false], [$alice, true], [$bob, true]) : namedAnswers([$alice, true], [$bob, true], ['call_2', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, ['ALICE']);
    }
})->with(['before the approvals' => [true], 'after them' => [false]]);

it('stops only the call whose question names it by its call id', function (bool $byApproval): void {
    namedSetUp($this, 'openai');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first();
    $payload = json_decode((string) $row->payload, true);
    $payload['tool_approval_requests'][1]['tool_call_id'] = 'call_2';
    DB::table('harness_thread_messages')->where('position', $row->position)->update(['payload' => json_encode($payload)]);
    payStore('tool_result', [Thread::RECORDS_STARTS => true, 'tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null], ['approval_id' => $byApproval ? $bob : 'call_2', 'approved' => false, 'reason' => 'Not today.']]]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        // That the model does not read the person's reason here is a known limit.
        namedOutcome($this, ['ALICE'], [['ALICE', ['PAID ALICE']], ['BOB', ['No approval response provided']]]);
    }
})->with(['a no under its approval id' => [true], 'a no under the call id' => [false]]);

it('runs neither of two calls of a step that share the call id a no names', function (string $provider): void {
    namedSetUp($this, $provider);
    payStore('user', ['content' => 'go']);
    [$ann, $bob] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_9'], ['fc_2', 'pay', ['to' => 'BOB'], 'call_9']);
    namedAnswers([$ann, true], [$bob, true], ['call_9', false]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, []);
    }
})->with(['openai' => ['openai'], 'gemini' => ['gemini']]);

it('holds an approved call beside a question about a call of an earlier step only while it is open behind the step', function (string $form, array $ran): void {
    namedSetUp($this, 'openai');
    namedFinished();
    if ($form === 'before the step') {
        namedLater('apr_second', 'fc_0');
    }
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedAnswers([$ann, true]);
    if ($form !== 'before the step') {
        namedAskAgain('apr_second', ! str_ends_with($form, 'in the step'), 'fc_0');
    }
    if (str_starts_with($form, 'answered')) {
        namedAnswers(['apr_second', str_starts_with($form, 'answered yes')]);
    }

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $ran);
    }
})->with([
    'open' => ['open', []],
    'answered yes' => ['answered yes', ['ANN']],
    'answered no' => ['answered no', ['ANN']],
    'before the step' => ['before the step', ['ANN']],
    'open, in the step' => ['open, in the step', []],
    'answered yes, in the step' => ['answered yes, in the step', ['ANN']],
    'answered no, in the step' => ['answered no, in the step', ['ANN']],
]);

it('starts no call when the question about an earlier call is answered after the conversation went on', function (?string $between, array $ran): void {
    namedSetUp($this, 'openai');
    namedFinished();
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedLater('apr_second', 'fc_0');
    if ($between !== null) {
        payStore($between, $between === 'user' ? ['content' => 'And now?'] : MessageMapper::toArray(new AssistantMessage('One moment.')));
    }
    namedAnswers(['apr_second', true]);
    namedAnswers([$ann, true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $ran);
    }
})->with(['a user message between' => ['user', []], 'a reply between' => ['assistant', []], 'nothing between' => [null, ['ANN']]]);

it('gives a held call its text in the turn that holds it, and starts it in no later one', function (bool $approved): void {
    namedSetUp($this, 'openai');
    namedFinished();
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    // A second call of the step that nobody was asked about.
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first();
    $payload = json_decode((string) $row->payload, true);
    $payload['tool_calls'][] = [...$payload['tool_calls'][0], 'id' => 'fc_2', 'result_id' => 'call_2', 'arguments' => ['to' => 'BOB']];
    // The tools offered with the step, which record() stores beside each question.
    $payload['harness_tool_names'] = ['pay'];
    DB::table('harness_thread_messages')->where('position', $row->position)->update(['payload' => json_encode($payload)]);
    if ($approved) {
        namedAnswers([$ann, true]);
    }
    namedLater('apr_second', 'fc_0');

    namedSend($this);
    namedAnswers(['apr_second', true]);
    namedAnswers([$ann, true]);
    namedSend($this, 'again');

    namedOutcome($this, []);
    expect(namedRead($this)[1])->toBe(['ANN', [$approved ? NAMED_NO_CALL : 'No approval response provided']]);
})->with(['approved before' => [true], 'approved after' => [false]]);

it('carries out a held call after requests that failed, when the other question is answered', function (): void {
    namedSetUp($this, 'openai');
    namedFinished();
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedAskAgain('apr_second', about: 'fc_0');
    namedAnswers([$ann, true]);
    $answering = Http::getFacadeRoot();
    Http::swap(new Factory(app('events')));
    Http::fake(function (Request $request) {
        $this->requests = [...$this->requests, json_decode((string) $request->body(), true)];

        return Http::response(['error' => ['message' => 'down', 'type' => 'server_error']], 500);
    });

    namedSend($this, '');
    namedSend($this, '');
    namedOutcome($this, []);
    expect($this->ended)->not->toBeNull()->and($this->requests)->toHaveCount(2);

    namedAnswers(['apr_second', true]);
    namedSend($this, '');
    namedSend($this, '');
    namedOutcome($this, ['ANN']);
    expect($this->requests)->toHaveCount(4);

    Http::swap($answering);
    $this->ended = null;
    namedSend($this, '');

    namedOutcome($this, ['ANN'], [['CAROL', ['PAID CAROL']], ['ANN', ['PAID ANN']]]);
    expect($this->ended)->toBeNull();
});

it('carries out a held call once on its own yes after requests that failed, when the other question is answered with a no', function (string $way): void {
    namedSetUp($this, 'openai');
    namedFinished();
    [$ann] = namedStep(['fc_1', 'pay', ['to' => 'ANN'], 'call_1']);
    namedAskAgain('apr_second', about: 'fc_0');
    namedAnswers([$ann, true]);
    $answering = Http::getFacadeRoot();
    Http::swap(new Factory(app('events')));
    Http::fake(static fn () => Http::response(['error' => ['message' => 'down', 'type' => 'server_error']], 500));

    namedSend($this, '');
    namedSend($this, '');
    expect($this->paid)->toBe([])->and($this->ended)->not->toBeNull();

    Http::swap($answering);
    $this->ended = null;
    namedAnswers(['apr_second', false]);
    expect(payAnswer($way, [[$ann, true]]))->toBeNull();
    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        // The call the no names ran before all this, and does not run again.
        namedOutcome($this, ['ANN'], [['CAROL', ['PAID CAROL']], ['ANN', ['PAID ANN']]]);
    }
    expect($this->ended)->toBeNull();
})->with(['decide()', 'streamDecision()']);

it('starts no call under the approval id of a step that is no longer sent', function (bool $again, array $ran): void {
    namedSetUp($this, 'openai');
    payStore('user', ['content' => 'go']);
    [$old] = namedStep(['c1', 'pay', ['to' => 'ANN']], ['c1', 'pay', ['to' => 'BOB']]);
    namedAnswers([$old, true]);
    // Two calls of that step share an id: this turn ends it, and it is left out from here on.
    namedSend($this);
    namedOutcome($this, []);

    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_5', 'pay', ['to' => 'CAROL'], 'call_5')], [Thread::HOST_ROW => true],
        [new ToolApprovalRequest($again ? $old : 'apr_fresh', 'fc_5', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    namedAnswers([$again ? $old : 'apr_fresh', true]);

    foreach (['next', 'again'] as $prompt) {
        namedSend($this, $prompt);

        namedOutcome($this, $ran);
        expect(array_column(namedRead($this), 0))->toBe(['CAROL']);
    }
})->with(['the same id' => [true, []], 'an id of its own' => [false, ['CAROL']]]);

it('reads every stored row as it lies when each result has the id and the tool of its call', function (string $provider): void {
    namedSetUp($this, $provider);
    [$call, $approval] = namedAsk($this, $provider);
    byNameApprove($approval);
    expect(namedRecord($call, 'pay'))->toBeNull();
    namedSend($this);
    if ($provider === 'gemini') {
        // Its calls of two steps have one id here; on the other provider they would have two.
        [, $second] = namedAsk($this, $provider);
        payAnswer('decide()', [[$second, false]]);
        namedSend($this, 'last');
    }
    $rows = paySession()->thread()->storedMessages()->get()->keyBy('position')->all();

    $read = iterator_to_array((new ReflectionMethod(Thread::class, 'callsNamed'))->invoke(null, $rows));

    expect(array_keys($read))->toBe(array_keys($rows));
    foreach ($rows as $at => $row) {
        expect($read[$at])->toBe($row);
    }
})->with(['gemini' => ['gemini'], 'openai' => ['openai']]);

// A mode, or a subagent's declaration, can name another provider than the
// settings do. What the application records between two turns is read the way
// the provider of those turns pairs a result, not the way of the settings.

const ELSEWHERE_MODELS = ['openai' => 'gpt-4o', 'gemini' => 'gemini-3-pro'];

/** The settings name `$default`; the mode of session `solo`, or the subagent under `chat`, sends to `$other`. */
function elsewhereSetUp(object $test, string $who, string $default, string $other): void
{
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism.providers.gemini.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', $default);
    config()->set('prism-harness.agent.model', ELSEWHERE_MODELS[$default]);
    $named = ['provider' => $other, 'model' => ELSEWHERE_MODELS[$other]];
    config()->set('prism-harness.agent.modes.paying', ['system_prompt' => 'Pay.', 'tools' => ['pay'], 'skills' => [], 'max_steps' => 8, 'requires_approval' => ['pay'], ...($who === 'a mode' ? $named : [])]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', ['helper' => ['description' => 'Helps.', 'mode' => 'paying', 'max_steps' => 8, ...$named]]);
    foreach ([ModeRegistry::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    $test->paid = $test->requests = $test->sentTo = [];
    $test->ended = null;
    $test->calls = $who === 'a mode' ? [['pay', ['to' => 'ALICE']]] : [['helper', ['task' => 'Pay Alice.']], ['pay', ['to' => 'ALICE']]];
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid = [...$test->paid, $to];

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test) {
        $provider = str_contains($request->url(), 'openai') ? 'openai' : 'gemini';
        $test->sentTo = [...$test->sentTo, $provider];
        $test->requests = [...$test->requests, json_decode((string) $request->body(), true)];
        $calls = $test->calls;
        [$tool, $arguments] = array_shift($calls) ?? [null, []];
        $test->calls = $calls;
        $n = count($test->requests);
        if ($provider === 'gemini') {
            return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [$tool !== null ? ['functionCall' => ['name' => $tool, 'args' => $arguments]] : ['text' => 'done']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
        }

        return Http::response(['id' => "resp_{$n}", 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [$tool !== null
                ? ['id' => "fc_{$n}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$n}", 'name' => $tool, 'arguments' => json_encode($arguments)]
                : ['id' => "m{$n}", 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
}

/** A session as another request would have it. */
function elsewhereSessionIn(string $scope): Session
{
    foreach ([AgentRuntime::class, SubagentRunner::class, PrismHarness::class] as $class) {
        app()->forgetInstance($class);
    }

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session($scope);
}

it('takes the application\'s result for an approved call and does not run it when the turns go to another provider than the settings name', function (string $who, string $default, string $other, string $way): void {
    elsewhereSetUp($this, $who, $default, $other);
    $scope = $who === 'a mode' ? 'solo' : 'chat::sub::helper';
    if ($who === 'a mode') {
        elsewhereSessionIn($scope)->usingMode('paying');
    }
    elsewhereSessionIn($who === 'a mode' ? $scope : 'chat')->send('go');
    $step = elsewhereSessionIn($scope)->thread()->storedMessages()->where('type', 'assistant')->sole()->payload;
    $call = $step['tool_calls'][0];
    $approval = $step['tool_approval_requests'][0]['approval_id'];
    expect($this->sentTo)->toBe($who === 'a mode' ? [$other] : [$default, $other, $default]);

    // The yes is stored while another request holds the session.
    $release = elsewhereSessionIn($scope)->holdFencedLock(30, 0);
    try {
        expect(fn () => elsewhereSessionIn($scope)->decide([new ToolApprovalResponse($approval, true)]))->toThrow(SessionLocked::class);
    } finally {
        $release();
    }

    $result = new ToolResult($call['id'], 'pay', ['to' => 'ALICE'], 'FROM THE APP', $call['result_id'] ?? null);
    $thread = elsewhereSessionIn($scope)->thread();
    match ($way) {
        'record()' => $thread->record([new ToolResultMessage([$result])]),
        'record() with a run id' => $thread->record([new ToolResultMessage([$result])], 'a-run'),
        'record() beside the yes' => $thread->record([new ToolResultMessage([$result], [new ToolApprovalResponse($approval, true)])]),
        'recordForRun() from outside the run' => $thread->recordForRun([new ToolResultMessage([$result])], 'a-run'),
    };

    foreach (['next', 'again'] as $prompt) {
        elsewhereSessionIn($scope)->send($prompt);

        $stored = elsewhereSessionIn($scope)->thread()->storedMessages()->where('type', 'tool_result')->get()
            ->flatMap(static fn ($row): array => array_column($row->payload['tool_results'] ?? [], 'result'))->all();
        expect($stored)->toBe(['FROM THE APP'])
            ->and($this->sentTo[count($this->sentTo) - 1])->toBe($other);
        namedOutcome($this, [], [['ALICE', ['FROM THE APP']]]);
    }

    // The checks after each test read a thread by the settings' provider where
    // its mode names none: the one of the subagent's parent was sent to $default.
    config()->set('prism-harness.agent.provider', $who === 'a subagent' ? 'gemini' : $other);
})->with(['a mode', 'a subagent'])
    ->with(['settings openai, turns gemini' => ['openai', 'gemini'], 'settings gemini, turns openai' => ['gemini', 'openai']])
    ->with(['record()', 'record() with a run id', 'record() beside the yes', 'recordForRun() from outside the run']);
