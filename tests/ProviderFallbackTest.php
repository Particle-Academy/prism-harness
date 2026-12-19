<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\RunFallbackSkipped;
use Prism\Harness\Events\RunFellBack;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Fallback\AvailabilityFailure;
use Prism\Harness\Fallback\FallbackBinding;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Fallback\PortableHistory;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRefusalException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Tests\Fixtures\CostObserver;

require_once __DIR__.'/Support/FallbackFixtures.php';

// G-391.6 B: sequential provider fallback. Every row enters where a host
// enters (Session::send / sendStructured / stream) and is checked at the
// HTTP seam, where a provider would see it.

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app(LimitWindows::class)->flush();
});

function wire(): FallbackWire
{
    return app(FallbackWire::class);
}

it('falls back on a 529 to the listed secondary and settles both calls', function (): void {
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'from the secondary'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    $observer = new CostObserver;
    $base = fallbackContext(cap: 1.0);
    $run = new RunContext($base->ledger, $base->budget, pricing: $base->pricing, observer: $observer);
    Event::fake([RunFellBack::class]);

    $response = $session->send('go', context: $run);

    expect($response->response->text)->toBe('from the secondary')
        ->and(wire()->models())->toBe(['claude-a', 'gpt-a'])
        // Both calls reserved and settled on the one ledger: the failed one
        // at its reservation, the answering one at its reported usage.
        ->and($observer->reservations)->toHaveCount(2)
        ->and($observer->settlements)->toHaveCount(2)
        ->and($observer->settlements[0]->outcome)->toBe('failed')
        ->and($observer->settlements[1]->outcome)->toBe('completed')
        ->and($run->ledger->steps())->toBe(2)
        ->and($run->ledger->reservedCostUsd())->toBe(0.0);
    Event::assertDispatched(RunFellBack::class, fn (RunFellBack $event): bool => $event->reason === 'overloaded'
        && $event->from === ['provider' => 'anthropic', 'model' => 'claude-a', 'account' => null]
        && $event->to === ['provider' => 'openai', 'model' => 'gpt-a', 'account' => null]
        && $event->primaryMayStillBill === false && $event->cacheLost === true);
    // The thread records which binding answered the step.
    $assistant = Thread::query()->firstOrFail()->storedMessages()->where('type', 'assistant')->firstOrFail();
    expect($assistant->payload['additional_content'][PortableHistory::ANSWERED_BY] ?? null)
        ->toBe(['provider' => 'openai', 'model' => 'gpt-a', 'account' => null]);
});

it('never falls back on a refusal or a 4xx', function (int $status, array $body): void {
    wire()->reply('claude-a', $status, $body)->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    Event::fake([RunFellBack::class]);

    expect(fn () => $session->send('go', context: fallbackContext()))->toThrow(PrismException::class);
    expect(wire()->models())->toBe(['claude-a']);
    Event::assertNotDispatched(RunFellBack::class);
})->with([
    'invalid request' => [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']]],
    'permission' => [403, ['type' => 'error', 'error' => ['type' => 'permission_error', 'message' => 'no']]],
]);

it('classifies only availability failures as fallback triggers', function (): void {
    expect(AvailabilityFailure::classify(PrismRateLimitedException::make()))->toBe('rate_limited')
        ->and(AvailabilityFailure::classify(PrismProviderOverloadedException::make('x')))->toBe('overloaded')
        ->and(AvailabilityFailure::classify(PrismException::providerResponseError('x', 503)))->toBe('server_error')
        ->and(AvailabilityFailure::classify(PrismException::providerResponseError('x', 400)))->toBeNull()
        ->and(AvailabilityFailure::classify(new PrismRefusalException('no')))->toBeNull()
        // A refusal wrapped around a 5xx is still a refusal.
        ->and(AvailabilityFailure::classify(new RuntimeException('w', 0, new PrismRefusalException('no'))))->toBeNull()
        ->and(AvailabilityFailure::classify(RunNotPermitted::cancelled()))->toBeNull()
        ->and(AvailabilityFailure::classify(RunNotPermitted::callBudget('budget_exceeded')))->toBeNull()
        ->and(AvailabilityFailure::classify(new RuntimeException('plain')))->toBeNull()
        ->and(AvailabilityFailure::classify(new ConnectionException('cURL error 7: Failed to connect')))->toBe('connection')
        // A deadline is never a trigger (G-430 composes): not a transport
        // timeout, not a wrapper carrying one. Core's stream deadline: below.
        ->and(AvailabilityFailure::classify(new ConnectionException('cURL error 28: Operation timed out')))->toBeNull()
        ->and(AvailabilityFailure::classify(new RuntimeException('step', 0, new ConnectionException('cURL error 28: Operation timed out'))))->toBeNull();
});

it('never treats core\'s stream deadline as a fallback trigger', function (): void {
    expect(AvailabilityFailure::classify(new PrismStreamDeadlineExceededException(30.0, 30.1)))->toBeNull()
        ->and(AvailabilityFailure::classify(new RuntimeException('step', 0, new PrismStreamDeadlineExceededException(30.0, 30.1))))->toBeNull();
})
    // As in StreamDeadlineTest: skipped only where the class is missing AND the
    // installed core is a numbered release before 0.156 (the prefer-lowest
    // legs). A dev or unknown core runs the test, so a missing class fails it.
    ->skip(fn (): bool => ! class_exists(PrismStreamDeadlineExceededException::class)
        && preg_match('/\A[0-9]+(\.[0-9]+)*\z/', (string) InstalledVersions::getVersion('particle-academy/prism')) === 1
        && version_compare((string) InstalledVersions::getVersion('particle-academy/prism'), '0.156.0.0', '<'),
        'Requires core 0.156, which adds the stream deadline.');

it('never calls a provider the host did not list (hostile run narrowing)', function (): void {
    wire()->reply('claude-a', 529, overloaded())->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    // The run names a binding the mode does not list, and leaves out the one it does.
    $context = fallbackContext()->withFallback([['provider' => 'openai', 'model' => 'gpt-c']]);

    expect(fn () => $session->send('go', context: $context))->toThrow(PrismProviderOverloadedException::class);
    expect(wire()->models())->toBe(['claude-a']);
});

it('refuses a near-miss binding name rather than normalising it', function (mixed $entry): void {
    expect(fn () => fallbackContext()->withFallback([$entry]))->toThrow(InvalidArgumentException::class);
})->with([
    'trailing space' => [['provider' => 'openai ', 'model' => 'gpt-a']],
    'zero-width' => [['provider' => "open\u{200B}ai", 'model' => 'gpt-a']],
    'extra key' => [['provider' => 'openai', 'model' => 'gpt-a', 'api_key' => 'x']],
    'not a map' => ['openai'],
]);

it('refuses a malformed mode fallback list at resolution', function (): void {
    config()->set('prism-harness.agent.modes.chat.fallback', [['provider' => 'openai']]);
    expect(fn () => app(ModeRegistry::class)->resolve('chat'))->toThrow(InvalidArgumentException::class);
});

it('ships with no fallback: the shipped chat mode lists none', function (): void {
    $shipped = require dirname(__DIR__).'/config/prism-harness.php';

    expect($shipped['agent']['modes']['chat']['fallback'])->toBe([])
        ->and($shipped['agent']['step_retries'])->toBe(2)
        ->and($shipped['agent']['fallback_backoff_ms'])->toBe(0);
});

it('refuses an unpriced binding at run start, before any call', function (bool $capped): void {
    wire()->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-unpriced']]);

    expect(fn () => $session->send('go', context: fallbackContext(cap: $capped ? 1.0 : null)))
        ->toThrow(RunNotPermitted::class, 'prices');
    expect(wire()->sent)->toBe([]);
})->with(['capped' => true, 'uncapped' => false]);

it('skips a binding that would need a provider file re-uploaded', function (): void {
    wire()->reply('claude-a', 529, overloaded())->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    Event::fake([RunFallbackSkipped::class, RunFellBack::class]);

    expect(fn () => $session->send('read it', additionalContent: [Document::fromFileId('file_anthropic_1')], context: fallbackContext()))
        ->toThrow(PrismProviderOverloadedException::class);
    expect(wire()->models())->toBe(['claude-a']);
    Event::assertDispatched(RunFallbackSkipped::class, fn (RunFallbackSkipped $event): bool => $event->reason === 'non_portable_content'
        && $event->binding['provider'] === 'openai');
    Event::assertNotDispatched(RunFellBack::class);
});

it('sends each binding only its own key (credential isolation at the seam)', function (): void {
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'ok'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $session->send('go', context: fallbackContext());

    [$primary, $secondary] = wire()->sent;
    $flat = fn (array $sent): string => json_encode($sent['headers']).$sent['body'];
    expect($primary['host'])->toBe('api.anthropic.com')
        ->and($flat($primary))->toContain('fake-anthropic-key-PRIMARY')
        ->and($flat($primary))->not->toContain('fake-openai-key-SECONDARY')
        ->and($secondary['host'])->toBe('api.openai.com')
        ->and($flat($secondary))->toContain('fake-openai-key-SECONDARY')
        ->and($flat($secondary))->not->toContain('fake-anthropic-key-PRIMARY');
});

it('passes over a binding whose tightest known window is empty, and treats an unread window as unknown', function (): void {
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'from b'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [
        ['provider' => 'openai', 'model' => 'gpt-a', 'account' => 'team-a'],
        ['provider' => 'openai', 'model' => 'gpt-b', 'account' => 'team-b'],
    ]);
    $windows = app(LimitWindows::class);
    $windows->useClock(fn (): int => 1_000_000);
    // team-a: one roomy window and one empty one; the tightest decides.
    $windows->observe(new FallbackBinding('openai', 'gpt-a', 'team-a'), [
        new ProviderRateLimit('requests', 100, 90, Carbon::createFromTimestamp(1_000_060)),
        new ProviderRateLimit('tokens', 1000, 0, Carbon::createFromTimestamp(1_000_060)),
    ]);
    Event::fake([RunFallbackSkipped::class]);

    expect($windows->state(new FallbackBinding('openai', 'gpt-b', 'team-b')))->toBe(LimitWindows::UNKNOWN)
        ->and($session->send('go', context: fallbackContext())->response->text)->toBe('from b')
        ->and(wire()->models())->toBe(['claude-a', 'gpt-b']);
    Event::assertDispatched(RunFallbackSkipped::class, fn (RunFallbackSkipped $event): bool => $event->reason === 'limit_exhausted'
        && $event->binding['account'] === 'team-a');
    // Once the window resets it is unknown again, never still full.
    $windows->useClock(fn (): int => 1_000_061);
    expect($windows->state(new FallbackBinding('openai', 'gpt-a', 'team-a')))->toBe(LimitWindows::UNKNOWN);
    $windows->useClock(null);
});

it('marks a 429 binding full until its retry-after, then unknown', function (): void {
    $windows = new LimitWindows(fn (): int => 500);
    $binding = new FallbackBinding('openai', 'gpt-a');
    $windows->observe($binding, [], limited: true, retryAfter: 30);
    expect($windows->state($binding))->toBe(LimitWindows::EXHAUSTED);
    $windows->useClock(fn (): int => 530);
    expect($windows->state($binding))->toBe(LimitWindows::UNKNOWN);
});

it('sends a fallback binding no other model\'s own content, and stores the original', function (): void {
    wire()->reply('gpt-a', 200, openaiTick('gpt-a'))
        ->reply('gpt-a', 500, ['error' => ['message' => 'boom', 'type' => 'server_error']])
        ->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'done'))->install();
    $session = fallbackSession('openai', 'gpt-a', [['provider' => 'openai', 'model' => 'gpt-b']]);

    $session->send('go', context: fallbackContext());

    $bodies = array_column(wire()->sent, 'body');
    expect(wire()->models())->toBe(['gpt-a', 'gpt-a', 'gpt-b'])
        ->and(wire()->ran)->toBe(1)
        // Positive control: the primary's own retry carried its reasoning item.
        ->and($bodies[1])->toContain('ENC-OWN-gpt-a')
        // The fallback binding never sees it, but keeps the call and its result.
        ->and($bodies[2])->not->toContain('ENC-OWN-gpt-a')
        ->and($bodies[2])->not->toContain('rs_OWN_gpt-a')
        ->and($bodies[2])->toContain('function_call_output')
        ->and($bodies[2])->toContain('ticked');
    // The hop keeps the pairing: the call and its output name one call_id.
    $hop = json_decode($bodies[2], true)['input'];
    $call = array_values(array_filter($hop, fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
    $output = array_values(array_filter($hop, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));
    expect($call)->toHaveCount(1)->and($output)->toHaveCount(1)
        ->and($call[0]['call_id'])->toBe('call_1')
        ->and($output[0]['call_id'])->toBe('call_1');
    // The stored step is the original, its own content intact.
    $stored = json_encode(Thread::query()->firstOrFail()->storedMessages()->where('type', 'assistant')->get()->pluck('payload'));
    expect($stored)->toContain('ENC-OWN-gpt-a');
});

it('never runs a tool twice: a step whose tool ran is not asked again elsewhere', function (): void {
    // Step 1 runs tick on the primary; step 2 fails over; tick has run once
    // and its result reaches the fallback binding.
    wire()->reply('claude-a', 200, anthropicTick())->reply('claude-a', 529, overloaded())
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $session->send('go', context: fallbackContext());

    expect(wire()->ran)->toBe(1)
        ->and(wire()->models())->toBe(['claude-a', 'claude-a', 'gpt-a'])
        ->and(wire()->sent[2]['body'])->not->toContain('SIG-ANTHROPIC-OWN')
        ->and(wire()->sent[2]['body'])->toContain('ticked');
});

it('keeps a parked approval through a fallback', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['tick']);
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, openaiTick('gpt-a'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $response = $session->send('go', context: fallbackContext());

    expect($response->awaitingApproval())->toBeTrue()
        ->and($response->pendingApprovals())->toHaveCount(1)
        ->and(wire()->ran)->toBe(0);
});

it('counts every attempt against the step budget: a fallback never resets it', function (): void {
    wire()->reply('claude-a', 529, overloaded())->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    expect(fn () => $session->send('go', context: fallbackContext(steps: 1)))->toThrow(RunNotPermitted::class);
    expect(wire()->models())->toBe(['claude-a']);
});

it('caps a step at one call plus step_retries attempts', function (): void {
    config()->set('prism-harness.agent.step_retries', 1);
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 529, overloaded())->install();
    $session = fallbackSession('anthropic', 'claude-a', [
        ['provider' => 'openai', 'model' => 'gpt-a'], ['provider' => 'openai', 'model' => 'gpt-b'],
    ]);

    expect(fn () => $session->send('go', context: fallbackContext()))->toThrow(PrismException::class);
    expect(wire()->models())->toBe(['claude-a', 'gpt-a']);
});

it('waits through the injected timer between attempts', function (): void {
    config()->set('prism-harness.agent.fallback_backoff_ms', 250);
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'ok'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $session->send('go', context: fallbackContext());

    expect(app(FallbackTimer::class)->waits)->toBe([250]);
});

it('falls back in a stream when nothing reached the host yet', function (bool $capped): void {
    wire()->reply('claude-a', 529, overloaded())
        ->reply('gpt-a', 200, openaiStream('gpt-a', 'streamed'), ['Content-Type' => 'text/event-stream'])->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    Event::fake([RunFellBack::class]);

    $text = '';
    foreach ($session->stream('go', context: fallbackContext(cap: $capped ? 1.0 : null)) as $event) {
        if ($event instanceof TextDeltaEvent) {
            $text .= $event->delta;
        }
    }

    expect($text)->toBe('streamed')->and(wire()->models())->toBe(['claude-a', 'gpt-a']);
    Event::assertDispatched(RunFellBack::class, 1);
})->with(['uncapped' => false, 'capped' => true]);

it('settles the answering fallback attempt at its own binding\'s rates, not the primary\'s', function (string $path): void {
    $body = $path === 'stream' ? openaiStream('gpt-a', 'ok') : fakeOpenaiText('gpt-a', $path === 'structured' ? '{"ok":true}' : 'ok');
    wire()->reply('claude-a', 529, overloaded())
        ->reply('gpt-a', 200, $body, $path === 'stream' ? ['Content-Type' => 'text/event-stream'] : [])->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    $pricing = fallbackPricing();
    // The fallback is pricier than the primary on both input and output.
    $pricing['openai']['gpt-a'] = ['inputPerMTok' => 1000, 'outputPerMTok' => 20000, 'toolOverheadTokens' => 286];
    $observer = new CostObserver;
    $run = RunContext::root('fallback-price', new RunBudget(10, 10.0, maxOutputTokensPerCall: 10), $pricing, observer: $observer);

    match ($path) {
        'text' => $session->send('go', context: $run),
        'structured' => $session->sendStructured('go', new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok']), context: $run),
        'stream' => iterator_to_array($session->stream('go', context: $run), false),
    };

    // openaiUsage(): one input token and one output token, complete and trusted.
    $fallbackRate = (1 * 1000 + 1 * 20000) / 1_000_000;
    $primaryRate = (1 * 0 + 1 * 10000) / 1_000_000;
    expect(wire()->models())->toBe(['claude-a', 'gpt-a'])
        ->and($observer->settlements)->toHaveCount(2)
        ->and($observer->settlements[1]->outcome)->toBe('completed')
        ->and($observer->settlements[1]->usageKnown)->toBeTrue()
        ->and($observer->settlements[1]->chargedUsd)->toEqualWithDelta($fallbackRate, 1e-12)
        ->and($observer->settlements[1]->chargedUsd)->not->toEqualWithDelta($primaryRate, 1e-9)
        ->and($run->ledger->reservedCostUsd())->toBe(0.0);
})->with(['text', 'structured', 'stream']);

it('falls back in a structured turn', function (): void {
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', '{"ok":true}'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    $schema = new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok']);

    $response = $session->sendStructured('go', $schema, context: fallbackContext());

    expect($response->structured())->toBe(['ok' => true])->and(wire()->models())->toBe(['claude-a', 'gpt-a']);
});

it('changes nothing for a mode with no fallback list', function (): void {
    wire()->reply('claude-a', 529, overloaded())->install();
    $session = fallbackSession('anthropic', 'claude-a', []);
    Event::fake([RunFellBack::class]);

    expect(fn () => $session->send('go'))->toThrow(PrismProviderOverloadedException::class);
    expect(wire()->models())->toBe(['claude-a']);
    $assistant = Thread::query()->first()?->storedMessages()->where('type', 'assistant')->first();
    expect($assistant)->toBeNull();
    Event::assertNotDispatched(RunFellBack::class);
});

it('bounds a fallback binding\'s media at its own price, and refuses one with no media bound before calling it', function (bool $bounded): void {
    wire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'read it'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);
    $observer = new CostObserver;
    $pricing = fallbackPricing();
    $pricing['anthropic']['claude-a'] += ['documentPageTokenBound' => 1000, 'maxDocumentPagesPerRequest' => 10];
    if ($bounded) {
        $pricing['openai']['gpt-a'] += ['documentPageTokenBound' => 3000, 'maxDocumentPagesPerRequest' => 20];
    }
    $run = RunContext::root('fallback-media', new RunBudget(10, 1.0, maxOutputTokensPerCall: 10), $pricing, observer: $observer);
    $pdf = Document::fromBase64(base64_encode('%PDF-1.7 '.str_repeat('x', 2000)), 'application/pdf', 'Report');

    if (! $bounded) {
        // The fallback's own price has no document bound: its attempt is
        // refused before any request reaches it, never sent unbounded.
        expect(fn () => $session->send('read it', additionalContent: [$pdf], context: $run))
            ->toThrow(RunNotPermitted::class);
        expect(wire()->models())->toBe(['claude-a'])
            ->and($observer->reservations)->toHaveCount(1)
            ->and($run->ledger->reservedCostUsd())->toBe(0.0);

        return;
    }

    expect($session->send('read it', additionalContent: [$pdf], context: $run)->text())->toBe('read it')
        ->and(wire()->models())->toBe(['claude-a', 'gpt-a'])
        ->and($observer->reservations)->toHaveCount(2)
        // Each attempt is bounded by ITS binding's media rates.
        ->and($observer->reservations[0]->provider)->toBe('anthropic')
        ->and($observer->reservations[0]->media)->not->toBe([])
        ->and($observer->reservations[0]->inputTokenBound)->toBeGreaterThanOrEqual(10 * 1000)
        ->and($observer->reservations[1]->provider)->toBe('openai')
        ->and($observer->reservations[1]->media)->not->toBe([])
        ->and($observer->reservations[1]->inputTokenBound)->toBeGreaterThanOrEqual(20 * 3000)
        ->and($run->ledger->reservedCostUsd())->toBe(0.0);
})->with(['bounded' => [true], 'unbounded' => [false]]);
