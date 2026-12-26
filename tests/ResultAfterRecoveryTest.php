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
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// Recovery leaves out a stored step whose calls share an id, and ends the
// step before it. A call of that earlier step that may have run says so, and
// takes the application's real result once, when the application records it.
// A second result, a person's no and a call that was not run stay as they
// are. No call runs. The rows are read by requests and by the database.

const AFTER_UNCERTAIN = 'Tool call has no stored result, it may have run';
const AFTER_REPLACED = 'Tool call was not run because a later step replaced it';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $this->ran = 0;
    $this->requests = [];
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use ($test): string {
            $test->ran++;

            return "Sunny in {$city}";
        }));
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = json_decode((string) $request->body(), true);
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_n', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]);
    });
});

/** The conversation as another worker reads it. */
function afterSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * A question, a step with one call that asked for approval, what was stored
 * about it, and behind it the step whose calls share an id, as 0.26.11 wrote it.
 */
function afterStored(string $provider, string $known): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-test' : 'gpt-4o');
    $rows = json_decode((string) file_get_contents(__DIR__."/Fixtures/repeated-id-steps/v0.26.11-{$provider}-gated-parked.json"), true, flags: JSON_THROW_ON_ERROR)['rows'];
    $step = $rows[1]['payload'];
    if ($provider === 'openai') {
        $step['tool_calls'] = [['id' => 'fc_0', 'name' => 'weather', 'arguments' => '{"city":"Oslo"}', 'result_id' => 'call_0', 'reasoning_id' => null, 'reasoning_summary' => null]];
        $step['additional_content']['output_items'] = [['id' => 'fc_0', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Oslo"}', 'call_id' => 'call_0', 'name' => 'weather']];
    } else {
        $step['tool_calls'] = [['id' => 'toolu_0', 'name' => 'weather', 'arguments' => ['city' => 'Oslo'], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null]];
        $step['additional_content']['content_blocks'] = [['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'weather', 'input' => ['city' => 'Oslo']]];
    }
    $id = $step['tool_calls'][0]['id'];
    $step['tool_approval_requests'] = [['approval_id' => 'apr_earlier', 'tool_call_id' => $id, 'arguments_format' => 1]];
    $between = match ($known) {
        'started' => [['tool_result', ['tool_results' => [], 'tool_approval_responses' => [],
            'harness_started' => ['tool_call_id' => $id, 'tool_name' => 'weather', 'approval_id' => 'apr_earlier'], 'harness_answers_step' => ['position' => 2]]]],
        // Stored by a version that kept no record of a call's start.
        'an older yes' => [['tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_earlier', 'approved' => true, 'reason' => null]]]]],
        'a no' => [['tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_earlier', 'approved' => false, 'reason' => 'not today']]]]],
        default => [],
    };
    $thread = afterSession()->thread()->getKey();
    foreach ([['user', $rows[0]['payload']], ['assistant', $step], ...$between, ['assistant', $rows[1]['payload']]] as $index => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'position' => $index + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** What went wrong, by its code; null when nothing did. */
function afterError(Closure $act): ?string
{
    try {
        $act();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** The application records its result for the earlier step's call. */
function afterRecord(string $result): ?string
{
    [$id, $key] = config('prism-harness.agent.provider') === 'openai' ? ['fc_0', 'call_0'] : ['toolu_0', null];

    return afterError(fn () => afterSession()->thread()->record([new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Oslo'], $result, $key)])]));
}

/** What recovery wrote about the call of the earlier step. @return list<string> */
function afterTold(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => json_decode((string) $row->payload, true))
        ->filter(fn (array $payload): bool => isset($payload['harness_replaced']))->flatMap(fn (array $payload): array => array_column($payload['tool_results'], 'result'))->values()->all();
}

/** The calls and results of the last request, in order. @return list<array{string, string}> */
function afterWire(): array
{
    $wire = [];
    $text = fn (mixed $content): string => is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
    $body = test()->requests === [] ? [] : test()->requests[count(test()->requests) - 1];
    foreach ($body['input'] ?? $body['messages'] ?? [] as $item) {
        foreach (isset($item['type']) ? [$item] : (is_array($item['content'] ?? null) ? $item['content'] : []) as $part) {
            match ($part['type'] ?? null) {
                'function_call' => $wire[] = ['call', $part['call_id']],
                'tool_use' => $wire[] = ['call', $part['id']],
                'function_call_output' => $wire[] = ['result', $text($part['output'])],
                'tool_result' => $wire[] = ['result', $text($part['content'])],
                default => null,
            };
        }
    }

    return $wire;
}

/** The earlier step's call with its one result, and nothing of the step left out. @return list<array{string, string}> */
function afterAnswered(string $provider, string $result): array
{
    return [['call', $provider === 'openai' ? 'call_0' : 'toolu_0'], ['result', $result]];
}

function afterRecover(): ?string
{
    return afterError(fn () => app(PrismHarness::class)->recoverRepeatedIdSteps(afterSession()->thread()));
}

dataset('recovered conversations', ['openai', 'anthropic']);

it('takes the application\'s result for a call that may have run, and sends it with its step', function (string $provider, string $known): void {
    afterStored($provider, $known);

    expect(afterRecover())->toBeNull()->and(afterTold())->toBe([AFTER_UNCERTAIN])
        ->and(afterRecord('REAL'))->toBeNull();
    afterSession()->send('Again?');

    expect(afterWire())->toBe(afterAnswered($provider, 'REAL'))->and($this->ran)->toBe(0);
})->with([
    'openai, a run started it' => ['openai', 'started'],
    'openai, approved in an older version' => ['openai', 'an older yes'],
    'anthropic, a run started it' => ['anthropic', 'started'],
    'anthropic, approved in an older version' => ['anthropic', 'an older yes'],
]);

it('takes no second result for that call', function (string $provider): void {
    afterStored($provider, 'started');

    expect(afterRecover())->toBeNull()->and(afterRecord('REAL'))->toBeNull()
        ->and(afterRecord('SECOND'))->toBe('duplicate_tool_call_id');
    afterSession()->send('Again?');

    expect(afterWire())->toBe(afterAnswered($provider, 'REAL'))->and($this->ran)->toBe(0);
})->with('recovered conversations');

it('takes the result too when a turn left the step out', function (string $provider): void {
    afterStored($provider, 'started');

    expect(afterError(fn () => afterSession()->send('Again?')))->toBeNull()->and(afterTold())->toBe([AFTER_UNCERTAIN])
        ->and(afterWire())->toBe(afterAnswered($provider, AFTER_UNCERTAIN))
        ->and(afterRecord('REAL'))->toBeNull();
    afterSession()->send('And now?');

    expect(afterWire())->toBe(afterAnswered($provider, 'REAL'))->and($this->ran)->toBe(0);
})->with('recovered conversations');

it('takes no result for a call that was not run', function (string $provider, string $known, string $sent): void {
    afterStored($provider, $known);

    expect(afterRecover())->toBeNull()->and(afterTold())->toBe([AFTER_REPLACED])
        ->and(afterRecord('REAL'))->toBe('duplicate_tool_call_id');
    afterSession()->send('Again?');

    expect(afterWire())->toBe(afterAnswered($provider, $sent))->and($this->ran)->toBe(0);
})->with([
    'openai, a person said no' => ['openai', 'a no', 'not today'],
    'openai, nobody answered' => ['openai', 'nothing', AFTER_REPLACED],
    'anthropic, a person said no' => ['anthropic', 'a no', 'not today'],
    'anthropic, nobody answered' => ['anthropic', 'nothing', AFTER_REPLACED],
]);
