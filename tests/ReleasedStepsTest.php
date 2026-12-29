<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// Tests that need a stored step whose calls repeat an id seed it through
// ReleasedSteps. Its rows must be the bytes the released 0.26.11 stored for
// the same provider reply (Fixtures/repeated-id-steps). Left aside are the
// approval ids, the keys this version writes beside the old ones, and whether
// the arguments of a call are stored as text or as an object.
it('stores, through ReleasedSteps, the rows the released harness stored for a step whose calls repeat an id', function (string $name, bool $gated, string $provider): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', $gated ? ['weather'] : []);
    app(ToolRegistry::class)->registerMany([(new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')->using(fn (string $city): string => "Sunny in {$city}")]);
    if ($provider === 'openai') {
        $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
        $call = fn (string $item, string $cid, string $city): array => ['id' => $item, 'type' => 'function_call', 'status' => 'completed', 'arguments' => json_encode(['city' => $city]), 'call_id' => $cid, 'name' => 'weather'];
        Http::fakeSequence()->push(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$call('fc_1', 'cA', 'Paris'), $call('fc_2', 'cB', 'Rome')], 'usage' => $usage])
            ->whenEmpty(Http::response(['id' => 'resp_2', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [['id' => 'msg_2', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
        $map = ['cA' => 'call_1', 'cB' => 'call_1'];
    } else {
        $use = fn (string $id, string $city): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'weather', 'input' => ['city' => $city]];
        Http::fakeSequence()->push(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [$use('tA', 'Paris'), $use('tB', 'Rome')], 'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])
            ->whenEmpty(Http::response(['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
        $map = ['tA' => 'toolu_1', 'tB' => 'toolu_1'];
    }
    app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->send('Weather in Paris and Rome?');
    ReleasedSteps::rename($map);
    $rows = DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => ['type' => $row->type, 'payload' => json_decode((string) $row->payload, true)])->all();
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/repeated-id-steps/'.$name.'.json'), true);
    $strip = function (array $rows): array {
        foreach ($rows as &$r) {
            unset($r['payload']['harness_records_starts'], $r['payload']['harness_unsupplied'], $r['payload']['harness_steps_used'], $r['payload']['harness_steps_left'], $r['payload']['harness_asked_subagents']);
            // Every step is the last one of its request now, and core gives
            // that one an empty list when the model gave no summary.
            if (($r['payload']['additional_content']['reasoningSummaries'] ?? null) === []) {
                unset($r['payload']['additional_content']['reasoningSummaries']);
            }
            foreach ($r['payload']['tool_approval_requests'] ?? [] as $i => $q) {
                $r['payload']['tool_approval_requests'][$i]['approval_id'] = 'X';
                unset($r['payload']['tool_approval_requests'][$i]['harness_call']);
            }
            foreach ($r['payload']['tool_calls'] ?? [] as $i => $call) {
                if (is_string($call['arguments'])) {
                    $r['payload']['tool_calls'][$i]['arguments'] = json_decode($call['arguments'], true, flags: JSON_THROW_ON_ERROR);
                }
            }
        }

        return $rows;
    };
    expect($strip($rows))->toBe($strip($fixture['rows']));
})->with([['v0.26.11-openai-gated-parked', true, 'openai'], ['v0.26.11-openai-ungated-finished', false, 'openai'], ['v0.26.11-anthropic-gated-parked', true, 'anthropic']]);
