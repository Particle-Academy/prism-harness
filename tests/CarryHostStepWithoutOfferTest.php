<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;
use Tests\Support\RefusedCopy;
use Tests\Support\SentRequests;

// Carried from release/0.26.x (a136489) onto the 0.27 main.
// G-412: a host records an assistant step with an approval request through
// Thread::record() without its tool offer ($toolNames). The step is offered
// the tools its own approval requests name, so the next turn resolves it: an
// undecided call gets its denial, an approved one runs. A call naming a tool
// that is not offered gets exactly one outcome, its denial. Either way every
// sent request answers each tool call in the next message.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    // `clock` is offered and takes no approval; `phantom` is listed and never registered.
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock', 'phantom']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = 'clock:'.$city;

                return 'noon';
            })]);

    $this->requests = [];
    $this->rejected = 0;
    $requests = &$this->requests;
    $rejected = &$this->rejected;
    Http::fake(function (Request $request) use (&$requests, &$rejected) {
        $body = json_decode((string) $request->body(), true);
        $requests[] = $body;
        $n = count($requests);
        // Strict, as the providers are: a request with a tool call that is
        // not answered right after it is refused.
        if (carryhostOfferOrphans([$body]) !== []) {
            $rejected++;

            return Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'tool call without its result']], 400);
        }
        if (str_contains($request->url(), 'anthropic')) {
            $content = $n === 1
                ? [['type' => 'tool_use', 'id' => 'toolu_paris', 'name' => 'weather', 'input' => ['city' => 'Paris']]]
                : [['type' => 'text', 'text' => 'Done '.$n.'.']];

            return Http::response(['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                'stop_reason' => $n === 1 ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        $output = $n === 1
            ? [['id' => 'fc_paris', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_paris', 'name' => 'weather']]
            : [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]];

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

function carryhostOfferSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<string> sent tool calls with no answer right after them, on either provider */
function carryhostOfferOrphans(array $requests): array
{
    $orphans = [];
    foreach ($requests as $r => $body) {
        if (isset($body['input'])) {
            $items = array_values($body['input']);
            for ($i = 0, $n = count($items); $i < $n; $i++) {
                if (($items[$i]['type'] ?? null) !== 'function_call') {
                    continue;
                }
                $calls = [];
                for (; $i < $n && ($items[$i]['type'] ?? null) === 'function_call'; $i++) {
                    $calls[] = $items[$i]['call_id'] ?? null;
                }
                $outputs = [];
                for ($j = $i; $j < $n && ($items[$j]['type'] ?? null) === 'function_call_output'; $j++) {
                    $outputs[] = $items[$j]['call_id'] ?? null;
                }
                foreach ($calls as $call) {
                    if (! in_array($call, $outputs, true)) {
                        $orphans[] = "request {$r}: function_call ".json_encode($call);
                    }
                }
                $i--;
            }

            continue;
        }
        $messages = $body['messages'] ?? [];
        foreach ($messages as $i => $message) {
            $next = is_array($messages[$i + 1]['content'] ?? null) ? $messages[$i + 1]['content'] : [];
            $answered = array_column(array_filter($next, fn ($b): bool => ($b['type'] ?? null) === 'tool_result'), 'tool_use_id');
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use' && ! in_array($block['id'], $answered, true)) {
                    $orphans[] = "request {$r}: tool_use ".json_encode($block['id']);
                }
            }
        }
    }

    return $orphans;
}

/** The host's step, recorded with no tool offer. */
function carryhostOfferRecord(string $shape): string
{
    $thread = carryhostOfferSession()->thread();
    if ($shape === 'a copy of the resolved step') {
        $step = $thread->storedMessages()->where('type', 'assistant')->reorder('position')->get()
            ->first(fn ($row): bool => ! empty($row->payload['tool_calls']))->toPrismMessage();
        $thread->record([$step]);

        return $step->toolApprovalRequests[0]->approvalId;
    }
    $tool = match ($shape) {
        'a step naming a tool not offered' => 'ghost',
        'a step naming a listed tool that is not registered' => 'phantom',
        'a step requesting a tool that takes no approval' => 'clock',
        default => 'weather',
    };
    $thread->record([new AssistantMessage('', [new ToolCall('h1', $tool, ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_host', 'h1')])]);

    return 'apr_host';
}

it('answers every call of a host step recorded without its tool offer', function (string $provider, string $shape, string $resume): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');

    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    // No two steps sent share a call id: a copy of the resolved step is refused
    // when recorded, with nothing stored. Its own approval is then approved a
    // second time, which starts nothing.
    $hostApproval = $id;
    $refused = RefusedCopy::code(carryhostOfferSession()->thread(), function () use (&$hostApproval, $shape): void {
        $hostApproval = carryhostOfferRecord($shape);
    });
    expect($refused)->toBe($shape === 'a copy of the resolved step' ? 'duplicate_tool_call_id' : null);
    if ($resume === 'approve') {
        carryhostOfferSession()->approve($hostApproval);
    } else {
        carryhostOfferSession()->send('');
    }
    carryhostOfferSession()->send('Next question.');

    // Paris ran on its own approval. The host's call runs only when its own
    // request is approved and its tool is offered; a copy never runs again.
    // A call of a tool that takes no approval may have run where the step was
    // made, so a yes does not run it here.
    $expected = match (true) {
        $resume !== 'approve' => ['Paris'],
        $shape === 'a new step with its own request' => ['Paris', 'Rome'],
        default => ['Paris'],
    };

    expect(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([])
        ->and($this->ran)->toBe($expected);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic'])
    ->with(['a new step with its own request', 'a copy of the resolved step', 'a step naming a tool not offered',
        'a step naming a listed tool that is not registered', 'a step requesting a tool that takes no approval'])
    ->with(['an empty resume' => 'empty', 'an approval' => 'approve']);

// G-472 (E2): a host request naming a tool the mode LISTS but no source
// registers is not offered: its call's one outcome is the stored "not
// offered" result, whatever is decided, and nothing can make it runnable.
it('answers a host request naming a listed tool that is not registered as not offered, and never runs it (G-472, E2)', function (string $provider, string $resume): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');

    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    $hostApproval = carryhostOfferRecord('a step naming a listed tool that is not registered');
    if ($resume === 'approve') {
        carryhostOfferSession()->approve($hostApproval);
    } else {
        carryhostOfferSession()->send('');
    }
    // A tool registered under that name later still never runs this call.
    app(ToolRegistry::class)->register((new Tool)->as('phantom')->for('Phantom.')->withStringParameter('city', 'City')
        ->using(function (string $city): string {
            $this->ran[] = 'phantom:'.$city;

            return 'boo';
        }));
    carryhostOfferSession()->send('Next question.');

    $outcomes = [];
    foreach (carryhostOfferSession()->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            $outcomes[$result['tool_call_id']][] = $result['result'];
        }
    }
    expect($outcomes['h1'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(carryhostOfferSession()->thread()->pendingApprovalIds())->toBe([])
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([])
        ->and($this->ran)->toBe(['Paris']);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic'])
    ->with(['an empty resume' => 'empty', 'an approval' => 'approve']);

// G-493 (fail closed): a call whose tool NO source supplied when its step
// parked never runs, even once a person approved it and the tool is
// registered before the resume. Whether it was supplied is decided by the
// harness at the park write and stored on the step; nothing a host passes
// (an offer it claims, a thread it reached without a session) can make it
// runnable. A new message still supersedes the step as before.

/** Park a host step asking about `phantom` (listed, unregistered), approve it with no resume, then register `phantom`. */
function carryhostUnsuppliedPark(Closure $write, array &$ran): void
{
    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    $write(new AssistantMessage('', [new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_host', 'h1')]));
    $session = carryhostOfferSession();
    (fn () => $this->recordDecisions([new ToolApprovalResponse('apr_host', true)]))->call($session);
    app(ToolRegistry::class)->register((new Tool)->as('phantom')->for('Phantom.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = 'phantom:'.$city;

            return 'boo';
        }));
}

/** @return array<string, list<string>> every stored result text, by call id */
function carryhostStoredOutcomes(): array
{
    $outcomes = [];
    foreach (carryhostOfferSession()->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            $outcomes[$result['tool_call_id']][] = $result['result'];
        }
    }

    return $outcomes;
}

/** @return list<string> the outputs the model was sent for `$callId`, across every request */
function carryhostSentOutputs(array $requests, string $callId): array
{
    $sent = [];
    foreach ($requests as $body) {
        foreach ($body['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call_output' && ($item['call_id'] ?? null) === $callId) {
                $sent[] = $item['output'];
            }
        }
        foreach ($body['messages'] ?? [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result' && ($block['tool_use_id'] ?? null) === $callId) {
                    $sent[] = is_string($block['content']) ? $block['content'] : json_encode($block['content']);
                }
            }
        }
    }

    return array_values(array_unique($sent));
}

it('never runs an approved call whose tool was not supplied when it parked, once the tool is registered before the resume (G-493, case B)', function (string $provider, string $then): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    carryhostUnsuppliedPark(fn (AssistantMessage $step) => carryhostOfferSession()->thread()->record([$step]), $this->ran);
    $sent = count($this->requests);
    carryhostOfferSession()->send($then === 'resume' ? '' : 'Something else.');

    // The approved call is settled before the new message, for its own reason.
    $text = Thread::NOT_OFFERED_RESULT;
    expect($this->ran)->toBe(['Paris'])
        ->and(carryhostStoredOutcomes()['h1'] ?? [])->toBe([$text])
        ->and(carryhostSentOutputs(array_slice($this->requests, $sent), 'h1'))->toBe([$text])
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([]);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic'])
    ->with(['(i) a resume' => 'resume', '(ii) a new message' => 'new_message']);

it('never lets what a host passes make an unsupplied-at-park call runnable (G-493, a)', function (string $write): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    carryhostUnsuppliedPark(match ($write) {
        // The host claims an offer that names the tool.
        'a claimed offer' => fn (AssistantMessage $step) => carryhostOfferSession()->thread()->record([$step], toolNames: ['weather', 'clock', 'phantom']),
        // The host claims the call was supplied, in the message's own content.
        'a claimed flag' => fn (AssistantMessage $step) => carryhostOfferSession()->thread()->record([new AssistantMessage('', $step->toolCalls,
            ['harness_unsupplied' => [], 'harness_supplied' => [true]], $step->toolApprovalRequests)]),
        // The host reaches the thread without its session: nothing can tell it was supplied.
        'a thread reached without its session' => fn (AssistantMessage $step) => Thread::forParticipant(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat')->record([$step]),
    }, $this->ran);
    carryhostOfferSession()->send('');

    expect($this->ran)->toBe(['Paris'])
        ->and(carryhostStoredOutcomes()['h1'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(SentRequests::since())->toBe([]);
})->with(['a claimed offer', 'a claimed flag', 'a thread reached without its session']);

it('never runs a host call without a record of its tools, whether or not the tool is supplied at the resume', function (bool $registered): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    carryhostOfferSession()->thread()->record([new AssistantMessage('', [new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_host', 'h1')])]);
    // The row as an earlier build stored it: no flag.
    $row = carryhostOfferSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->first();
    $payload = $row->payload;
    unset($payload[Thread::UNSUPPLIED_AT_PARK]);
    $row->forceFill(['payload' => $payload])->save();
    $session = carryhostOfferSession();
    (fn () => $this->recordDecisions([new ToolApprovalResponse('apr_host', true)]))->call($session);
    if ($registered) {
        app(ToolRegistry::class)->register((new Tool)->as('phantom')->for('Phantom.')->withStringParameter('city', 'City')
            ->using(function (string $city): string {
                $this->ran[] = 'phantom:'.$city;

                return 'boo';
            }));
    }
    carryhostOfferSession()->send('');

    // The tool takes no approval, and nothing says whether it was offered: the
    // call may have run where the step was made.
    expect($this->ran)->toBe(['Paris'])
        ->and(carryhostStoredOutcomes()['h1'] ?? [])->toBe([$registered ? 'Tool call has no stored result, it may have run' : Thread::NOT_OFFERED_RESULT])
        ->and(SentRequests::since())->toBe([]);
})->with(['supplied at the resume' => true, 'not supplied at the resume' => false]);

// A host step that carries an exact copy of an earlier call beside a call of
// its own is refused whole. Recorded without the copy, the step keeps its own
// record of the tools that were not supplied: an earlier call whose tool was
// not supplied never makes this step's call fail closed, and a new call whose
// tool was not supplied is still never run.

/** Answer a host step asking about `phantom` (listed, unregistered), have a step with its exact copy beside `$call` refused, then park a step with `$call` alone. */
function carryhostCopyBesideNewCall(ToolCall $call): void
{
    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    carryhostOfferSession()->thread()->record([new AssistantMessage('', [new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_h1', 'h1')])]);
    carryhostOfferSession()->send('');
    $thread = carryhostOfferSession()->thread();
    $step = fn (ToolCall ...$calls): AssistantMessage => new AssistantMessage('', array_values($calls), [], [new ToolApprovalRequest('apr_new', $call->id)]);
    expect(RefusedCopy::code($thread, fn () => $thread->record([$step(new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1'), $call)])))->toBe('duplicate_tool_call_id')
        ->and(carryhostOfferSession()->thread()->pendingApprovalIds())->toBe([]);
    $thread->record([$step($call)]);
}

/** @return mixed the supplied-at-park record of the last stored step */
function carryhostLastStepRecord(): mixed
{
    $row = carryhostOfferSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')
        ->get()->first(fn ($row): bool => ! empty($row->payload['tool_calls']));

    return $row->payload[Thread::UNSUPPLIED_AT_PARK] ?? '<absent>';
}

it('runs the supplied call of a host step behind an earlier call whose tool was not supplied', function (string $provider): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    carryhostCopyBesideNewCall(new ToolCall('h2', 'weather', ['city' => 'Oslo'], 'h2'));
    $record = carryhostLastStepRecord();
    carryhostOfferSession()->approve('apr_new');

    $outcomes = carryhostStoredOutcomes();
    expect($this->ran)->toBe(['Paris', 'Oslo'])
        ->and($outcomes['h2'] ?? [])->toBe(['Sunny in Oslo'])
        ->and($outcomes['h1'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(carryhostSentOutputs($this->requests, 'h2'))->toBe(['Sunny in Oslo'])
        ->and(carryhostOfferSession()->thread()->pendingApprovalIds())->toBe([])
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([])
        ->and($record)->toBe([]);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic']);

it('never runs a new call whose tool was not supplied, behind an earlier one, once the tool is registered', function (string $provider): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    carryhostCopyBesideNewCall(new ToolCall('h3', 'phantom', ['city' => 'Milan'], 'h3'));
    $record = carryhostLastStepRecord();
    app(ToolRegistry::class)->register((new Tool)->as('phantom')->for('Phantom.')->withStringParameter('city', 'City')
        ->using(function (string $city): string {
            $this->ran[] = 'phantom:'.$city;

            return 'boo';
        }));
    carryhostOfferSession()->approve('apr_new');

    $outcomes = carryhostStoredOutcomes();
    expect($this->ran)->toBe(['Paris'])
        ->and($outcomes['h3'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and($outcomes['h1'] ?? [])->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(carryhostSentOutputs($this->requests, 'h3'))->toBe([Thread::NOT_OFFERED_RESULT])
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([])
        ->and($record)->toBe([['tool_call_id' => 'h3', 'approval_id' => 'apr_new']]);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic']);

// A gated call in a host step that no person was asked about is not run here.
// When the step is resolved it gets one answer, and it is never sent to the
// model unanswered.

it('answers an unasked gated call of a host step when its step is resolved', function (string $provider, string $then): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'clock']);
    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    carryhostOfferSession()->thread()->record([new AssistantMessage('', [
        new ToolCall('h1', 'weather', ['city' => 'Rome'], 'h1'),
        new ToolCall('h2', 'clock', ['city' => 'Milan'], 'h2'),
    ], [], [new ToolApprovalRequest('apr_h1', 'h1')])]);
    $sent = count($this->requests);
    if ($then === 'resume') {
        carryhostOfferSession()->approve('apr_h1');
    } else {
        carryhostOfferSession()->send('Something else.');
    }
    carryhostOfferSession()->send('Next question.');
    carryhostOfferSession()->send('Another question.');

    // The application stored this step and may have run its call itself, so
    // the model is told that, in every request alike. It is no outcome, and
    // none is stored: the application can still record the real one.
    $text = 'Tool call has no stored result, it may have run';
    $outcomes = carryhostStoredOutcomes();
    $all = array_merge(...array_values(carryhostStoredOutcomes()));
    expect($this->ran)->toBe($then === 'resume' ? ['Paris', 'Rome'] : ['Paris'])
        ->and(array_map(static fn (array $request): array => carryhostSentOutputs([$request], 'h2'), array_slice($this->requests, $sent)))->toBe([[$text], [$text], [$text]])
        ->and($outcomes['h2'] ?? [])->toBe([])
        ->and($all)->not->toContain('Tool call was interrupted, it may have run')
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([]);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic'])
    ->with(['a resume after its sibling is approved' => 'resume', 'a new message' => 'new_message']);
