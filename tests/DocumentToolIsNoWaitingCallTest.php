<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// With use_tool_calling, Anthropic hands the document over as a call of a tool
// of core's own, and nobody answers that call. It does not wait. A tool of the
// application waits for a person, also when it has the same name.

const DOCUMENT_TOOL = 'output_structured_data';

/**
 * One structured turn, whose reply calls these tools. `$own` are the tools of the application, and each needs an approval.
 *
 * @param  list<string>  $own
 * @param  list<string>  $calls
 * @return array<string, mixed>|Throwable the document, or what the turn threw
 */
function documentTurn(object $test, string $provider, bool $throughTool, array $own, array $calls): array|Throwable
{
    Http::preventStrayRequests();
    config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-sonnet-5-5' : 'some/model');
    config()->set('prism-harness.agent.modes.chat.tools', $own);
    config()->set('prism-harness.agent.modes.chat.requires_approval', $own);
    config()->set('prism-harness.agent.modes.chat.provider_options', $throughTool ? ['use_tool_calling' => true] : []);
    $test->ran = [];
    foreach ($own as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->withStringParameter('title', 'Title')->using(function (string $title) use ($test, $name): string {
            $test->ran[] = $name;

            return $title;
        }));
    }
    $text = '{"title":"T"}';
    Http::fake(['*' => Http::response($provider === 'anthropic'
        ? ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use', 'stop_sequence' => null,
            'content' => [['type' => 'text', 'text' => $text], ...array_map(static fn (string $name): array => ['type' => 'tool_use', 'id' => 'toolu_'.$name, 'name' => $name, 'input' => ['title' => 'T']], $calls)],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : ['id' => 'gen_1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'some/model',
            'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => $text,
                'tool_calls' => array_map(static fn (string $name): array => ['id' => 'call_'.$name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $text]], $calls)]]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]])]);
    try {
        return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')
            ->sendStructured('go', new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']))->structured();
    } catch (Throwable $told) {
        return $told;
    }
}

it('gives the document that came through the tool of core, also when the run has a tool of its own', function (array $own): void {
    expect(documentTurn($this, 'anthropic', true, $own, [DOCUMENT_TOOL]))->toBe(['title' => 'T'])
        ->and($this->ran)->toBe([]);
})->with(['no tool' => [[]], 'a tool with another name' => [['pay']]]);

it('tells of a tool of the application that waits for a person, whatever its name is', function (string $provider, bool $throughTool, array $own, array $calls): void {
    $told = documentTurn($this, $provider, $throughTool, $own, $calls);

    expect($told)->toBeInstanceOf(StructuredSchemaViolation::class)
        ->and($told->code())->toBe('structured_unreadable')
        ->and($told->getMessage())->toStartWith('A tool call of a structured turn waits for an approval')
        ->and($this->ran)->toBe([]);
})->with([
    'the same name, another provider' => ['openrouter', false, [DOCUMENT_TOOL], [DOCUMENT_TOOL]],
    'the same name, the document as text' => ['anthropic', false, [DOCUMENT_TOOL], [DOCUMENT_TOOL]],
    'the same name, the document through the tool' => ['anthropic', true, [DOCUMENT_TOOL], [DOCUMENT_TOOL]],
    'another name, beside the document' => ['anthropic', true, ['pay'], [DOCUMENT_TOOL, 'pay']],
]);

it('tells the model that the document was received when a tool ran beside it', function (?int $seconds): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.max_seconds', $seconds);
    config()->set('prism-harness.agent.modes.chat.tools', ['look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.agent.modes.chat.provider_options', ['use_tool_calling' => true]);
    $ran = [];
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->withStringParameter('at', 'At')->using(function (string $at) use (&$ran): string {
        $ran[] = $at;

        return 'SEEN '.$at;
    }));
    $requests = [];
    Http::fake(function ($request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        $first = count($requests) === 1;

        return Http::response(['id' => 'msg_'.count($requests), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => $first ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
            'content' => $first ? [
                ['type' => 'text', 'text' => '{"title":"in the text"}'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look', 'input' => ['at' => 'Paris']],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => DOCUMENT_TOOL, 'input' => ['title' => 'in the document']],
            ] : [['type' => 'text', 'text' => 'done']],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');

    expect($session->sendStructured('go', new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']))->structured())->toBe(['title' => 'in the document'])
        ->and($ran)->toBe(['Paris'])
        ->and($requests)->toHaveCount(1);

    $session->send('next');
    $told = array_merge(...array_map(static fn (array $message): array => is_array($message['content']) ? array_values(array_filter($message['content'], static fn (array $block): bool => $block['type'] === 'tool_result')) : [], $requests[1]['messages']));

    expect($ran)->toBe(['Paris'])
        ->and(array_column($told, 'tool_use_id'))->toBe(['toolu_1', 'toolu_2'])
        ->and(json_encode($told))->toContain('SEEN Paris')->toContain('The document was received.')
        ->and(json_encode($requests[1]))->not->toContain('Not run')
        ->and(DB::table('harness_thread_messages')->pluck('payload')->implode("\n"))->toContain('The document was received.')->not->toContain('Not run');
})->with(['one request' => [null], 'a run with a time limit' => [60]]);
