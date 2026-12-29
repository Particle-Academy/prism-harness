<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

/** A session of its own for every use, as another request would have. */
function paySession(): Session
{
    // The runtime keeps the settings it was built with: without a new one, a
    // provider the test sets later is not the one the request goes to.
    app()->forgetInstance(AgentRuntime::class);
    app()->forgetInstance(SubagentRunner::class);
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * A tool `pay` that needs approval, and a provider whose first reply calls it
 * once per name in `$test->names` and whose later replies are a text. The ids
 * of its calls count from `$test->from`; `$test->ownIds` gives the calls other
 * ids of their own, beside the same call ids. What was paid is in `$test->paid`,
 * the request bodies in `$test->requests`.
 * `$test->during` runs once, inside the first payment.
 */
function paySetUp(object $test): void
{
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $test->paid = [];
    $test->requests = [];
    $test->names = ['ALICE', 'BOB'];
    $test->from = 0;
    $test->ownIds = [];
    $test->during = null;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid[] = $to;
        [$during, $test->during] = [$test->during, null];
        if ($during !== null) {
            $during();
        }

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode((string) $request->body(), true);
        $items = [['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];
        if ($test->names !== []) {
            $items = [];
            foreach ($test->names as $i => $name) {
                $n = $test->from + $i + 1;
                $items[] = ['id' => $test->ownIds[$i] ?? 'fc_'.$n, 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_'.$n, 'name' => 'pay', 'arguments' => json_encode(['to' => $name])];
            }
            $test->names = [];
        }
        $reply = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($reply);
        }
        $events = [
            ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $items[0]],
            ['type' => 'response.completed', 'response' => $reply],
        ];

        return Http::response(implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
}

/** The first turn: the provider calls pay. @return list<string> the approval ids, in the order of the calls */
function payAsk(): array
{
    return array_map(static fn (object $request): string => $request->approvalId, paySession()->send('go')->pendingApprovals());
}

/** @param list<array{0: string, 1: bool}> $answers @return ?Throwable what the app is told, or null */
function payAnswer(string $way, array $answers): ?Throwable
{
    $decisions = array_map(static fn (array $answer): ToolApprovalResponse => new ToolApprovalResponse($answer[0], $answer[1]), $answers);
    try {
        $way === 'streamDecision()' ? iterator_to_array(paySession()->streamDecision($decisions), false) : paySession()->decide($decisions);
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

/** What `$do` returns while another request holds the session. */
function payWhileHeld(Closure $do): mixed
{
    $release = paySession()->holdFencedLock(30, 0);
    try {
        return $do();
    } finally {
        $release();
    }
}

/** Store a row as it lies in the table, past every check. */
function payStore(string $type, array $payload, ?string $run = null): void
{
    DB::table('harness_thread_messages')->insert(['thread_id' => paySession()->thread()->getKey(), 'position' => (int) DB::table('harness_thread_messages')->max('position') + 1,
        'type' => $type, 'run_id' => $run, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
}

/** @return list<array{0: mixed, 1: mixed}> every answer stored in a row without results, in order: approval id, value */
function payStored(): array
{
    $answers = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        $payload = json_decode((string) $payload, true);
        foreach (($payload['tool_results'] ?? []) === [] ? ($payload['tool_approval_responses'] ?? []) : [] as $answer) {
            $answers[] = [$answer['approval_id'], $answer['approved']];
        }
    }

    return $answers;
}

/** @return array<string, string> what the last request tells the model of each call, by call id */
function payTold(object $test): array
{
    return array_column(array_filter(end($test->requests)['input'], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output', 'call_id');
}
