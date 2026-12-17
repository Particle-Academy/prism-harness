<?php

declare(strict_types=1);

// When a provider item's identifiers name both a usable and a refused call,
// both calls are refused (fail closed). Which calls are refused is a closure:
// it starts from the calls refused on their own and grows, over every item of
// any type, until it is stable. An item names a call when its `id` or
// `call_id` is the call's id or result id.

use Prism\Harness\Support\UnusableArguments;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * @param  list<ToolCall>  $calls
 * @param  array<array-key, mixed>  $content
 * @return array<string, bool> each call id: whether it is stored refused
 */
function crossedRefused(array $calls, array $content): array
{
    [$stored] = UnusableArguments::sealed($calls, $content);
    $out = [];
    foreach ($stored as $row) {
        $out[$row['id']] = ($row['arguments_malformed'] ?? false) === true;
    }

    return $out;
}

function crossedV(): ToolCall
{
    return new ToolCall('fc_v', 'echo', '{"x":"hi"}', 'call_v');
}

function crossedM(): ToolCall
{
    return new ToolCall('fc_m', 'echo', 'RAW not json', 'call_m');
}

it('refuses both calls an item names, the usable one included', function (array $item): void {
    expect(crossedRefused([crossedV(), crossedM()], ['output_items' => [$item]]))->toBe(['fc_v' => true, 'fc_m' => true]);
})->with([
    'crossed: its id is the refused call, its call_id the usable one' => [['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_v', 'name' => 'echo', 'arguments' => '{"x":"hi"}']],
    'mirror: its id is the usable call, its call_id the refused one' => [['type' => 'function_call', 'id' => 'fc_v', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => '{"x":"hi"}']],
    'another item type naming both' => [['type' => 'tool_use', 'id' => 'fc_m', 'call_id' => 'call_v', 'name' => 'echo', 'input' => ['x' => 'hi']]],
    'an item with no argument fields naming both' => [['type' => 'reasoning', 'id' => 'fc_m', 'call_id' => 'call_v']],
    'crossed through result ids' => [['type' => 'function_call', 'id' => 'call_m', 'call_id' => 'call_v', 'name' => 'echo', 'arguments' => '{"x":"hi"}']],
]);

it('grows the refused calls over more than one pass: a chain of items', function (): void {
    $w = new ToolCall('fc_w', 'echo', '{"x":"w"}', 'call_w');
    // In list order, the first item names only usable calls until the second
    // has refused w: v is refused on the second pass.
    $content = ['output_items' => [
        ['type' => 'reasoning', 'id' => 'fc_v', 'call_id' => 'call_w'],
        ['type' => 'reasoning', 'id' => 'fc_m', 'call_id' => 'call_w'],
    ]];

    expect(crossedRefused([crossedV(), crossedM(), $w], $content))->toBe(['fc_v' => true, 'fc_m' => true, 'fc_w' => true]);
});

it('keeps a usable call usable when no item names it beside a refused call', function (): void {
    $content = ['output_items' => [
        ['type' => 'function_call', 'id' => 'fc_v', 'call_id' => 'call_v', 'name' => 'echo', 'arguments' => '{"x":"hi"}'],
        ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => 'RAW not json'],
        ['type' => 'reasoning', 'id' => 'rs_1'],
    ]];
    [$stored, $sealed] = json_decode((string) json_encode(UnusableArguments::sealed([crossedV(), crossedM()], $content)), true);

    expect($stored[0]['arguments'])->toBe(['x' => 'hi'])
        ->and($stored[0])->not->toHaveKey('arguments_malformed')
        ->and($stored[1]['arguments'])->toBe(']')
        ->and($sealed['output_items'][0]['arguments'])->toBe('{"x":"hi"}')
        ->and($sealed['output_items'][1]['arguments'])->toBe(']')
        ->and($sealed['output_items'][2])->toBe(['type' => 'reasoning', 'id' => 'rs_1']);
});

it('refuses the same calls whatever order the calls and items come in', function (): void {
    $seed = (int) (getenv('PRISM_PROPERTY_SEED') ?: 20261217);
    mt_srand($seed);
    $pick = static fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];
    $ids = ['a', 'b', 'c', 'd'];
    $values = ['{"q":"v"}', 'RAW not json', ']', '{}', ['q' => 'v']];
    $types = ['function_call', 'tool_use', 'function', 'reasoning', 'message'];
    for ($example = 0; $example < 300; $example++) {
        $calls = [];
        foreach (array_slice($ids, 0, mt_rand(1, 4)) as $id) {
            $calls[] = new ToolCall('fc_'.$id, 'echo', $pick($values), 'call_'.$id);
        }
        $items = [];
        for ($i = 0, $n = mt_rand(0, 4); $i < $n; $i++) {
            $item = ['type' => $pick($types), 'id' => $pick(['fc_', 'call_']).$pick($ids), 'call_id' => $pick(['fc_', 'call_']).$pick($ids)];
            if (mt_rand(0, 1) === 1) {
                $item[$item['type'] === 'tool_use' ? 'input' : 'arguments'] = $pick($values);
            }
            $items[] = $item;
        }
        $refused = crossedRefused($calls, ['output_items' => $items]);
        ksort($refused);
        $shuffledCalls = $calls;
        $shuffledItems = $items;
        shuffle($shuffledCalls);
        shuffle($shuffledItems);
        $again = crossedRefused($shuffledCalls, ['output_items' => $shuffledItems]);
        ksort($again);
        if ($again !== $refused) {
            throw new RuntimeException('Refused calls depend on order (replay: PRISM_PROPERTY_SEED='.$seed.', example '.$example.')');
        }
    }
    expect(true)->toBeTrue();
});
