<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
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

/**
 * An approval of the host's step, or a resume of it while a call is still
 * undecided: a host step has no offer the harness recorded, so it can only
 * be denied. Either is refused (offer_probe_required) with nothing written.
 */
function carryhostRefusedResume(Closure $resume): void
{
    expect($resume)->toThrow(RunNotPermitted::class, RunNotPermitted::OFFER_PROBE_REQUIRED);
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

it('never resumes a host step recorded without its tool offer, and a new message replaces it', function (string $provider, string $shape, string $resume): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');

    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    $hostApproval = carryhostOfferRecord($shape);
    if ($resume === 'approve' && $shape === 'a copy of the resolved step') {
        // Adapted: on the main a request whose approval id an EARLIER step
        // issued is not a request (round 15), so this decision is refused by
        // design. What is sent afterwards is still the property under test.
        expect(fn () => carryhostOfferSession()->approve($hostApproval))->toThrow(ApprovalNotPending::class);
    } elseif ($resume === 'deny' && $shape === 'a copy of the resolved step') {
        expect(fn () => carryhostOfferSession()->deny($hostApproval))->toThrow(ApprovalNotPending::class);
    } elseif ($resume === 'approve') {
        carryhostRefusedResume(fn () => carryhostOfferSession()->approve($hostApproval));
    } elseif ($resume === 'deny') {
        // A denial is accepted: it runs nothing, and the run moves on.
        carryhostOfferSession()->deny($hostApproval);
        expect(carryhostOfferSession()->thread()->pendingApprovalIds())->toBe([])
            ->and(count(carryhostStoredOutcomes()['h1'] ?? []))->toBe(1);
    } elseif ($shape === 'a copy of the resolved step') {
        // Its requests are an earlier step's: nothing of it is open.
        carryhostOfferSession()->send('');
    } else {
        carryhostRefusedResume(fn () => carryhostOfferSession()->send(''));
    }
    carryhostOfferSession()->send('Next question.');

    // Paris ran on its own approval. A host step has no offer the harness
    // recorded: it can only be denied, so the host's call never runs.
    $expected = ['Paris'];

    expect(carryhostOfferOrphans($this->requests))->toBe([])
        ->and($this->rejected)->toBe(0)
        ->and(SentRequests::since())->toBe([])
        ->and($this->ran)->toBe($expected);
})->with(['OpenAI' => 'openai', 'Anthropic' => 'anthropic'])
    ->with(['a new step with its own request', 'a copy of the resolved step', 'a step naming a tool not offered',
        'a step naming a listed tool that is not registered', 'a step requesting a tool that takes no approval'])
    ->with(['an empty resume' => 'empty', 'an approval' => 'approve', 'a denial' => 'deny']);

// G-472 (E2): a host request naming a tool the mode LISTS but no source
// registers is not offered: its call's one outcome is the stored "not
// offered" result, whatever is decided, and nothing can make it runnable.
it('never runs a host request naming a listed tool that is not registered (G-472, E2)', function (string $provider, string $resume): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');

    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    $hostApproval = carryhostOfferRecord('a step naming a listed tool that is not registered');
    if ($resume === 'approve') {
        carryhostRefusedResume(fn () => carryhostOfferSession()->approve($hostApproval));
    } else {
        carryhostRefusedResume(fn () => carryhostOfferSession()->send(''));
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
    // The refused resume wrote nothing; the next message replaces the call.
    expect($outcomes['h1'] ?? [])->toBe([Thread::SUPERSEDED_RESULT])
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

/** Park a host step asking about `phantom` (listed, unregistered), try to approve it with no resume (refused), then register `phantom`. */
function carryhostUnsuppliedPark(Closure $write, array &$ran): void
{
    $id = carryhostOfferSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    carryhostOfferSession()->approve($id);
    $write(new AssistantMessage('', [new ToolCall('h1', 'phantom', ['city' => 'Rome'], 'h1')], [], [new ToolApprovalRequest('apr_host', 'h1')]));
    $session = carryhostOfferSession();
    carryhostRefusedResume(fn () => (fn () => $this->recordDecisions([new ToolApprovalResponse('apr_host', true)]))->call($session));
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

it('never runs a call whose tool was not supplied when it parked, once the tool is registered before the resume (G-493, case B)', function (string $provider, string $then): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    carryhostUnsuppliedPark(fn (AssistantMessage $step) => carryhostOfferSession()->thread()->record([$step]), $this->ran);
    $sent = count($this->requests);
    if ($then === 'resume') {
        // Refused before it writes anything: the call stays open, and the
        // session is not blocked by it.
        carryhostRefusedResume(fn () => carryhostOfferSession()->send(''));
        expect(carryhostStoredOutcomes()['h1'] ?? [])->toBe([]);
    }
    carryhostOfferSession()->send('Something else.');

    $text = Thread::SUPERSEDED_RESULT;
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
    carryhostRefusedResume(fn () => carryhostOfferSession()->send(''));
    carryhostOfferSession()->send('Something else.');

    expect($this->ran)->toBe(['Paris'])
        ->and(carryhostStoredOutcomes()['h1'] ?? [])->toBe([Thread::SUPERSEDED_RESULT])
        ->and(SentRequests::since())->toBe([]);
})->with(['a claimed offer', 'a claimed flag', 'a thread reached without its session']);

it('never resumes a legacy host step stored without the flag, whether or not its tool is supplied at the resume (G-493, c)', function (bool $registered): void {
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
    carryhostRefusedResume(fn () => (fn () => $this->recordDecisions([new ToolApprovalResponse('apr_host', true)]))->call($session));
    if ($registered) {
        app(ToolRegistry::class)->register((new Tool)->as('phantom')->for('Phantom.')->withStringParameter('city', 'City')
            ->using(function (string $city): string {
                $this->ran[] = 'phantom:'.$city;

                return 'boo';
            }));
    }
    carryhostRefusedResume(fn () => carryhostOfferSession()->send(''));
    carryhostOfferSession()->deny('apr_host', 'No.');

    // Denied, it never runs: its one outcome is the denial where its tool is
    // offered at the resume, and "not offered" where it is not.
    expect($this->ran)->toBe(['Paris'])
        ->and(carryhostStoredOutcomes()['h1'] ?? [])->toBe([$registered ? 'No.' : Thread::NOT_OFFERED_RESULT])
        ->and(carryhostOfferOrphans($this->requests))->toBe([])
        ->and(SentRequests::since())->toBe([]);
})->with(['supplied at the resume' => true, 'not supplied at the resume' => false]);
