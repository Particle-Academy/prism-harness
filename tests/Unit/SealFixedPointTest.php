<?php

declare(strict_types=1);

// Sealing a row's unusable arguments is a FIXED POINT: sealing a stored row
// again (its stored calls, read back, and its stored additional content)
// changes nothing. A second pass must never refuse a call the first pass let
// run, nor store anything the first pass did not.

use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\UnusableArguments;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * @param  list<ToolCall>  $calls
 * @param  array<array-key, mixed>  $content
 * @return array{0: mixed, 1: mixed} the first pass, then the second, as JSON reads them
 */
function sealTwice(array $calls, array $content): array
{
    [$stored, $sealed] = UnusableArguments::sealed($calls, $content);
    $first = json_decode((string) json_encode([$stored, $sealed]), true);
    $read = MessageMapper::fromArray(MessageMapper::TYPE_ASSISTANT, ['content' => '', 'tool_calls' => $first[0], 'additional_content' => []]);
    $again = UnusableArguments::sealed($read instanceof AssistantMessage ? array_values($read->toolCalls) : [], is_array($first[1]) ? $first[1] : []);

    return [$first, json_decode((string) json_encode($again), true)];
}

it('leaves a row it sealed unchanged when it seals it again: an item naming a usable call and a refused call', function (): void {
    [$first, $second] = sealTwice([
        new ToolCall('fc_v', 'echo', '{"text":"hi"}', 'call_v'),
        new ToolCall('fc_m', 'echo', 'RAW not json', 'call_m'),
    ], ['output_items' => [
        ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_v', 'name' => 'echo', 'arguments' => '{"text":"hi"}'],
        ['type' => 'function_call', 'id' => 'fc_x', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => 'RAW twin'],
    ]]);

    // The first item names v (call_id) and m (id): both are refused.
    expect($first[0][0]['arguments'])->toBe(']')
        ->and($first[0][0]['arguments_malformed'] ?? false)->toBeTrue()
        ->and($first[0][1]['arguments'])->toBe(']')
        ->and($first[0][1]['arguments_malformed'] ?? false)->toBeTrue()
        ->and($second)->toBe($first);
});

it('leaves every row it sealed unchanged when it seals it again', function (): void {
    $seed = (int) (getenv('PRISM_PROPERTY_SEED') ?: 20261217);
    mt_srand($seed);
    $pick = static fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];
    $ids = ['a', 'b', 'c'];
    $values = [['q' => 'v'], '{"q":"v"}', '{"q":"w"}', 'RAW not json', '', '0', 'null', ']', '[1]', '{}'];
    $types = ['function_call', 'tool_use', 'function', 'custom_tool_call', 'reasoning', 'message'];
    $fields = [['arguments'], ['input'], ['partial_json'], ['function', 'arguments']];
    for ($example = 0; $example < 400; $example++) {
        $calls = [];
        for ($i = 0, $n = mt_rand(1, 3); $i < $n; $i++) {
            $calls[] = new ToolCall($pick($ids), 'echo', $pick($values), $pick(['r'.$pick($ids), $pick($ids)]));
        }
        $content = [];
        foreach (['output_items', 'content_blocks', 'tool_calls'] as $list) {
            for ($i = 0, $n = mt_rand(0, 2); $i < $n; $i++) {
                $item = ['type' => $pick($types)];
                if (mt_rand(0, 1) === 1) {
                    $item['id'] = $pick([$pick($ids), 'r'.$pick($ids)]);
                }
                if (mt_rand(0, 1) === 1) {
                    $item['call_id'] = $pick([$pick($ids), 'r'.$pick($ids)]);
                }
                foreach ($fields as $path) {
                    if (mt_rand(0, 2) === 0) {
                        if (count($path) === 1) {
                            $item[$path[0]] = $pick($values);
                        } else {
                            $item[$path[0]][$path[1]] = $pick($values);
                        }
                    }
                }
                $content[$list][] = $item;
            }
        }
        [$first, $second] = sealTwice($calls, $content);
        if ($second !== $first) {
            throw new RuntimeException('Sealing is not a fixed point (replay: PRISM_PROPERTY_SEED='.$seed.', example '.$example.'): '
                .json_encode(['calls' => array_map(fn (ToolCall $c): array => $c->toArray(), $calls), 'content' => $content]));
        }
    }
    expect(true)->toBeTrue();
});
