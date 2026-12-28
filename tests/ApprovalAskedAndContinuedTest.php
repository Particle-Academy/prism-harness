<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// Every way a turn can ask a person, continued in every way a person can
// answer: the approved call runs once, and a later turn does not run it
// again. The same holds in a conversation that holds a step twice. The tool
// counts its own runs, and the rest is read from the stored rows and the
// requests.

function askedSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function askedTurn(string $form, string $prompt): void
{
    match ($form) {
        'send' => askedSession()->send($prompt),
        'stream' => iterator_to_array(askedSession()->stream($prompt), false),
        'streamSteps' => iterator_to_array(askedSession()->streamSteps($prompt), false),
    };
}

function askedAnswer(string $form, string $approvalId): void
{
    match ($form) {
        'decide' => askedSession()->decide([new ToolApprovalResponse($approvalId, true)]),
        'approve' => askedSession()->approve($approvalId),
        'streamDecision' => iterator_to_array(askedSession()->streamDecision([new ToolApprovalResponse($approvalId, true)]), false),
    };
}

/** @return list<string> the approval ids the stored steps asked for, in order */
function askedApprovalIds(): array
{
    return DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->pluck('payload')
        ->flatMap(fn (string $payload): array => array_column(json_decode($payload, true)['tool_approval_requests'] ?? [], 'approval_id'))->values()->all();
}

/** Stores the rows an earlier version wrote. */
function askedEarlier(string $fixture): void
{
    foreach (json_decode((string) file_get_contents(__DIR__.'/Fixtures/open-approvals/'.$fixture), true, flags: JSON_THROW_ON_ERROR) as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => askedSession()->thread()->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }
}

/** @return list<string> the outputs a request holds */
function askedOutputs(array $body): array
{
    return array_values(array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output'));
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->paid = 0;
    $test = $this;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid++;

        return 'PAID';
    }));
    $this->requests = [];
    // Whether the next reply calls pay.
    $this->calls = false;
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode($request->body(), true);
        [$call, $test->calls] = [$test->calls, false];
        $item = $call ? ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"ALICE"}']
            : ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]];
        $response = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]],
            ...($call ? [
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'output_index' => 0, 'delta' => $item['arguments']],
                ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_1', 'output_index' => 0, 'arguments' => $item['arguments']],
            ] : [['type' => 'response.output_text.delta', 'item_id' => 'm1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'done']]),
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $response]];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

it('runs an approved call once, whichever way it was asked for and answered', function (string $asks, string $answers): void {
    $this->calls = true;
    askedTurn($asks, 'go');
    $asked = askedApprovalIds();

    expect($asked)->toHaveCount(1)->and($this->paid)->toBe(0);

    askedAnswer($answers, $asked[0]);

    expect($this->paid)->toBe(1)
        ->and($this->requests)->toHaveCount(2)
        ->and(askedOutputs($this->requests[1]))->toBe(['PAID']);

    askedTurn('send', 'next');
    askedTurn($asks, 'last');

    expect($this->paid)->toBe(1)
        ->and(askedOutputs(end($this->requests)))->toBe(['PAID'])
        ->and(askedApprovalIds())->toBe($asked);
})->with(['send', 'stream', 'streamSteps'])->with(['decide', 'approve', 'streamDecision']);

it('leaves a host free to rewrite and to delete the rows of a step that asked and of its decision', function (): void {
    $this->calls = true;
    askedTurn('send', 'go');
    askedAnswer('decide', askedApprovalIds()[0]);
    $rows = ThreadMessage::query()->orderBy('position')->get();

    expect($rows->filter(fn (ThreadMessage $row): bool => ($row->payload['tool_approval_requests'] ?? []) !== [] || ($row->payload['tool_approval_responses'] ?? []) !== [])->count())->toBeGreaterThan(1);
    foreach ($rows as $row) {
        expect($row->forceFill(['payload' => [...$row->payload, 'note' => 'kept']])->save())->toBeTrue()
            ->and($row->fresh()->payload['note'])->toBe('kept')
            ->and($row->delete())->toBeTrue();
    }
    expect(DB::table('harness_thread_messages')->count())->toBe(0);
});

it('does not run a call an earlier version may have run when a later run stores its step again', function (): void {
    askedEarlier('0.26.9.json');
    $session = askedSession();
    $step = iterator_to_array($session->thread()->messages(), false)[1];
    $session->fencedLock(fn () => $session->thread()->recordForRun([$step], 'run_again', ['pay']));

    expect(askedApprovalIds())->toHaveCount(2)->and(array_unique(askedApprovalIds()))->toHaveCount(1);

    askedTurn('send', '');
    askedTurn('send', 'next');

    expect($this->paid)->toBe(0)
        ->and(array_values(array_unique(askedOutputs(end($this->requests)))))->toBe(['Tool call has no stored result, it may have run']);
});

it('does not run such a call when a later run stores its step again for a provider that pairs results by tool name', function (): void {
    askedEarlier('0.26.9.json');
    config()->set('prism.providers.gemini.api_key', 'k');
    askedSession()->usingProvider('gemini')->usingModel('gemini-2.5-flash');
    // A step with no provider content of its own, as Gemini's steps are stored.
    $row = DB::table('harness_thread_messages')->where('position', 2);
    $row->update(['payload' => json_encode([...json_decode($row->value('payload'), true), 'additional_content' => []])]);
    $bodies = [];
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();
        expect($request->url())->toContain('generativelanguage.googleapis.com');

        return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
    $session = askedSession();
    $step = iterator_to_array($session->thread()->messages(), false)[1];
    $session->fencedLock(fn () => $session->thread()->recordForRun([$step], 'run_again', ['pay']));

    expect(askedApprovalIds())->toHaveCount(2);

    askedTurn('send', '');
    askedTurn('send', 'next');

    expect($this->paid)->toBe(0)
        ->and($bodies)->toHaveCount(2)
        ->and($bodies[1])->toContain('Tool call has no stored result, it may have run')->not->toContain('was not run');
});

it('does not run an answered call again when its approval is repeated on a copy of its step', function (string $answers): void {
    askedEarlier('0.26.11-copied-step.json');
    $asked = askedApprovalIds();

    expect(count($asked))->toBeGreaterThan(1)->and(array_unique($asked))->toHaveCount(1);

    try {
        askedAnswer($answers, $asked[0]);
    } catch (Throwable) {
        // Nothing may be left to decide.
    }
    askedTurn('send', 'next');

    expect($this->paid)->toBe(0)
        ->and(count($this->requests))->toBeGreaterThan(0)
        ->and(json_encode([$this->requests, DB::table('harness_thread_messages')->pluck('payload')]))->toContain('PAID')->not->toContain('a later step replaced it');
})->with(['decide', 'approve', 'streamDecision']);

it('runs nothing for an approval given again on a copy of its step, and never says a later step replaced it', function (string $answers): void {
    askedEarlier('0.26.9.json');
    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    DB::table('harness_thread_messages')->insert(['thread_id' => $rows[1]->thread_id, 'position' => 4, 'type' => 'assistant', 'run_id' => $rows[1]->run_id, 'payload' => $rows[1]->payload, 'created_at' => now(), 'updated_at' => now()]);

    $stored = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all();

    expect(fn () => askedAnswer($answers, askedApprovalIds()[0]))->toThrow(ApprovalNotPending::class)
        ->and($this->paid)->toBe(0)
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->take(4)->all())->toBe($stored);

    askedTurn('send', 'next');

    expect($this->paid)->toBe(0)
        ->and(array_values(array_unique(askedOutputs(end($this->requests)))))->toBe(['Tool call has no stored result, it may have run'])
        ->and(json_encode([$this->requests, DB::table('harness_thread_messages')->pluck('payload')]))->not->toContain('a later step replaced it');
})->with(['decide', 'approve', 'streamDecision']);
