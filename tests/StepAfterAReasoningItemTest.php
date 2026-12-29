<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Tool;
use Tests\Support\G360;

// A reasoning model answers with a reasoning item and then its calls. A step
// whose calls all ran is followed by the next model step in the same turn.

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = [];
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use ($test): string {
            $test->ran = [...$test->ran, $city];

            return "Sunny in {$city}";
        }));
});

it('goes on in the same turn after the calls behind a reasoning item ran', function (string $kind, bool $capped, array $cities): void {
    if ($capped) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    }
    foreach ([AgentRuntime::class, SubagentRunner::class, PrismHarness::class] as $class) {
        app()->forgetInstance($class);
    }
    $output = [['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []]];
    foreach ($cities as $city) {
        $output[] = ['id' => 'fc_'.$city, 'type' => 'function_call', 'status' => 'completed', 'arguments' => json_encode(['city' => $city]), 'call_id' => 'call_'.$city, 'name' => 'weather'];
    }
    G360::raw($output);
    G360::text('{"ok":true}');

    $text = $kind === 'structured'
        ? G360::session('Ada')->sendStructured('Weather?', new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok']))->text()
        : G360::session('Ada')->send('Weather?')->text();

    expect($text)->toBe('{"ok":true}')
        ->and(Http::recorded())->toHaveCount(2)
        ->and($this->ran)->toBe($cities);
    $sent = array_values(array_filter(G360::lastRequest()['input'], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));
    expect(array_column($sent, 'output', 'call_id'))->toBe(array_combine(
        array_map(static fn (string $city): string => 'call_'.$city, $cities),
        array_map(static fn (string $city): string => "Sunny in {$city}", $cities),
    ));
})->with(['send' => 'text', 'a structured turn' => 'structured'])
    ->with(['without a cost limit' => false, 'with a cost limit' => true])
    ->with(['one call' => [['Paris']], 'two calls' => [['Paris', 'Rome']]]);
