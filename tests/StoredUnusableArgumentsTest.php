<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A stored call is run only with arguments that are usable: a JSON object, or
// "" (read as {}). A call stored as unusable (`arguments_malformed: true`),
// or stored with no arguments at all, never runs, whatever its `arguments`
// field holds. Output-only checks: whether the handler ran, the stored result
// rows, and the request bodies the provider received, entered through
// Session::approve() on a stored row.

beforeEach(function (): void {
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['transfer']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['transfer']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 4);

    $this->runs = 0;
    $runs = &$this->runs;
    app(ToolRegistry::class)->register(
        (new Tool)->as('transfer')->for('Transfer.')->withStringParameter('amount', 'Amount', false)
            ->using(function (mixed ...$arguments) use (&$runs): string {
                $runs++;

                return 'TRANSFER-SENT';
            })
    );

    $this->bodies = [];
    $bodies = &$this->bodies;
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = (string) $request->body();
        $n = count($bodies);

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'annotations' => [], 'text' => 'Done.']]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1,
                'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

function storedArgsSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * Stores a user row and an assistant row holding one call awaiting approval
 * `apr_1`, exactly as given.
 *
 * @param  array<string, mixed>  $call
 */
function storeAwaitingCall(array $call): void
{
    $thread = storedArgsSession()->thread();
    $rows = [
        ['user', ['content' => 'Send it.', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => '', 'tool_calls' => [$call], 'additional_content' => new stdClass,
            'tool_approval_requests' => [['approval_id' => 'apr_1', 'tool_call_id' => 'call_1']]]],
    ];
    foreach ($rows as $at => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $at + 1, 'type' => $type,
            'run_id' => null, 'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
    }
}

function approveStoredCall(): void
{
    try {
        storedArgsSession()->approve('apr_1');
    } catch (HasErrorCode) {
        // A refusal is an outcome; what ran and what was stored or sent is checked.
    }
}

/** Every stored tool result row, raw. @return list<string> */
function storedResultPayloads(): array
{
    return DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload')
        ->map(fn ($payload): string => (string) $payload)->values()->all();
}

const STORED_ARGS_ABSENT = '(absent)';

it('never runs a stored call marked unusable, whatever its arguments field holds', function (mixed $arguments): void {
    $call = ['id' => 'call_1', 'name' => 'transfer', 'result_id' => 'call_1', 'arguments_malformed' => true];
    if ($arguments !== STORED_ARGS_ABSENT) {
        $call['arguments'] = $arguments;
    }
    storeAwaitingCall($call);

    approveStoredCall();

    expect($this->runs)->toBe(0);
    foreach (storedResultPayloads() as $payload) {
        expect($payload)->not->toContain('TRANSFER-SENT');
    }
    foreach ($this->bodies as $body) {
        expect($body)->not->toContain('TRANSFER-SENT');
    }
})->with([
    'an object' => [new stdClass],
    'an object with a member' => [['amount' => '5']],
    'the empty string' => [''],
    'the text of an object' => ['{}'],
    'an empty list' => [[]],
    'the text of an empty list' => ['[]'],
    'null' => [null],
    'the text null' => ['null'],
    'no arguments field' => [STORED_ARGS_ABSENT],
]);

it('never runs a stored call that holds no arguments, or null in their place', function (mixed $arguments): void {
    $call = ['id' => 'call_1', 'name' => 'transfer', 'result_id' => 'call_1'];
    if ($arguments !== STORED_ARGS_ABSENT) {
        $call['arguments'] = $arguments;
    }
    storeAwaitingCall($call);

    approveStoredCall();

    expect($this->runs)->toBe(0);
    foreach (storedResultPayloads() as $payload) {
        expect($payload)->not->toContain('TRANSFER-SENT');
    }
    foreach ($this->bodies as $body) {
        expect($body)->not->toContain('TRANSFER-SENT');
    }
})->with([
    'null' => [null],
    'no arguments field' => [STORED_ARGS_ABSENT],
]);

it('still runs a stored call whose arguments are an object or the empty string', function (mixed $arguments): void {
    storeAwaitingCall(['id' => 'call_1', 'name' => 'transfer', 'result_id' => 'call_1', 'arguments' => $arguments]);

    approveStoredCall();

    expect($this->runs)->toBe(1)
        ->and(implode("\n", storedResultPayloads()))->toContain('TRANSFER-SENT');
})->with([
    'an object' => [['amount' => '5']],
    'the text of an object' => ['{"amount":"5"}'],
    'the empty string' => [''],
]);
