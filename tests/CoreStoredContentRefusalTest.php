<?php

declare(strict_types=1);

use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\StoredStepCheck;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;

// Whether a stored step's content matches its calls is asked of core's own
// request maps, and a recovery row for such a step stands only while core
// still refuses it. These are the shapes the harness relies on core to
// refuse, and the matching ones it relies on core to send, on the core it
// requires.

/** The assistant step 0.26.4 stored for an unparsed call. */
function coreRefusalFixtureStep(): AssistantMessage
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/legacy-approvals/v0.26.4-streamed-truncated-input.json'), true, flags: JSON_THROW_ON_ERROR);
    $row = array_values(array_filter($fixture['rows'], fn (array $row): bool => $row['type'] === 'assistant'))[0];
    $step = MessageMapper::fromArray('assistant', $row['payload']);
    assert($step instanceof AssistantMessage);

    return $step;
}

dataset('steps core refuses', [
    'the step 0.26.4 stored for an unparsed call' => ['anthropic', fn (): AssistantMessage => coreRefusalFixtureStep()],
    'an Anthropic step whose content holds another call\'s result' => ['anthropic', fn (): AssistantMessage => new AssistantMessage('', [new ToolCall('toolu_1', 'translate', ['text' => 'Hello'])],
        ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'translate', 'input' => ['text' => 'Hello']], ['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'Bonjour']]])],
    'an Anthropic step whose content holds a call it does not' => ['anthropic', fn (): AssistantMessage => new AssistantMessage('{"title": "T"}', [],
        ['content_blocks' => [['type' => 'text', 'text' => '{"title": "T"}'], ['type' => 'tool_use', 'id' => 'call_1', 'name' => 'weather', 'input' => ['city' => 'Paris']]]])],
    'an OpenAI step whose items name a call it does not' => ['openai', fn (): AssistantMessage => new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')],
        ['output_items' => [['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_1', 'name' => 'weather'],
            ['id' => 'fc_2', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Rome"}', 'call_id' => 'call_2', 'name' => 'weather']]])],
]);

it('is refused by core', function (string $provider, Closure $step): void {
    expect(StoredStepCheck::refused($step(), $provider))->toBeTrue();
})->with('steps core refuses');

dataset('steps core sends', [
    'an Anthropic step whose content is its own' => ['anthropic', fn (): AssistantMessage => new AssistantMessage('', [new ToolCall('toolu_1', 'translate', ['text' => 'Hello'])],
        ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'translate', 'input' => ['text' => 'Hello']]]])],
    'an OpenAI step whose items are its own' => ['openai', fn (): AssistantMessage => new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], 'call_1')],
        ['output_items' => [['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_1', 'name' => 'weather']]])],
]);

it('is sent by core', function (string $provider, Closure $step): void {
    expect(StoredStepCheck::refused($step(), $provider))->toBeFalse();
})->with('steps core sends');
