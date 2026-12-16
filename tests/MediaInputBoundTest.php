<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\InputTokenCounter;
use Prism\Harness\Contracts\MediaInspector;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Subagents\CallBudgetDiagnostic;
use Prism\Harness\Subagents\MediaUnits;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\ProviderTool;
use Tests\Fixtures\CostObserver;

require_once __DIR__.'/Support/CallBudgetFixtures.php';
require_once __DIR__.'/Support/CallBudgetHttpFixtures.php';

/*
 * G-391.1: documents and audio under a cost cap. Every test enters where the
 * real caller enters (Session::send/sendStructured/stream or the capped call
 * loop) with the provider's HTTP intercepted, never at CallBudget alone.
 */

const MEDIA_PAGE = 4568;
const MEDIA_PAGES = 100;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'test-only');
});

/** @param array<string, mixed> $extra */
function mediaRun(array $extra = [], float $cap = 5.0, ?CostObserver $observer = null, string $root = 'media'): RunContext
{
    return RunContext::root($root, new RunBudget(10, $cap, maxOutputTokensPerCall: 100), [
        'anthropic' => ['budget-model' => [
            'inputPerMTok' => 3, 'outputPerMTok' => 15, 'toolOverheadTokens' => 286,
            'documentPageTokenBound' => MEDIA_PAGE, 'maxDocumentPagesPerRequest' => MEDIA_PAGES, ...$extra,
        ]],
    ], observer: $observer ?? new CostObserver);
}

/** An Anthropic reply whose usage says what the provider billed. */
function mediaReply(int $index, bool $final, int $inputTokens = 3): array
{
    $reply = budgetHttpReply($index, $final);
    $reply['usage'] = ['input_tokens' => $inputTokens, 'output_tokens' => 2];

    return $reply;
}

function mediaPdf(): string
{
    // Bytes only: the harness never parses them. 300 KB of base64.
    return base64_encode('%PDF-1.7 '.str_repeat("\x00\xff hidden object stream ", 9000));
}

dataset('pdf transports', [
    'base64' => [fn (): Document => Document::fromBase64(mediaPdf(), 'application/pdf', 'Report')],
    'file id' => [fn (): Document => Document::fromFileId('file_offline_report', 'Report')],
]);

it('admits a PDF by base64, file id and url at the provider page cap, under the cap and never below it', function (Closure $pdf, string $shape): void {
    Http::fakeSequence()->push($shape === 'stream' ? budgetSseReply(1, true) : mediaReply(1, true));
    $observer = new CostObserver;
    $run = mediaRun(['contextWindowTokens' => 1_000_000], observer: $observer);
    callBudgetRun($shape, callBudgetSession(), $run, [$pdf()]);

    Http::assertSentCount(1);
    $call = $observer->reservations[0];
    $floor = MEDIA_PAGES * MEDIA_PAGE;
    expect($call->media)->toHaveCount(1)
        ->and($call->media[0]->source)->toBe('provider_cap')
        ->and($call->media[0]->units)->toBe(MEDIA_PAGES)
        ->and($call->media[0]->tokens)->toBe($floor)
        ->and($call->inputTokenBound)->toBeGreaterThan($floor)
        // The 300 KB of base64 is charged by the page, not ALSO by the byte.
        ->and($call->inputTokenBound - $floor)->toBeLessThan(20_000)
        ->and($call->worstCaseUsd)->toBeGreaterThanOrEqual($floor * 3 / 1_000_000)
        ->and($call->worstCaseUsd)->toBeLessThanOrEqual(5.0);
})->with('pdf transports')->with(['send', 'structured', 'stream']);

it('admits a PDF by url at the page cap in the capped call loop, never fetching it', function (): void {
    // A turn refuses url attachments (attachment_by_reference); a replayed or
    // host-built request can still carry one, so the capped loop must bound it.
    Http::fakeSequence()->push(mediaReply(1, true));
    $observer = new CostObserver;
    $run = mediaRun(observer: $observer);
    $generation = Prism::text()->using('anthropic', 'budget-model')
        ->withPrompt('Read it', [Document::fromUrl('https://example.invalid/report.pdf', 'Report')]);
    (new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'budget-model', [])))
        ->text($generation, $run, static function (): void {}, static function (): void {});
    Http::assertSentCount(1);
    expect($observer->reservations[0]->media[0]->source)->toBe('provider_cap')
        ->and($observer->reservations[0]->media[0]->tokens)->toBe(MEDIA_PAGES * MEDIA_PAGE)
        ->and($observer->reservations[0]->worstCaseUsd)->toBeGreaterThanOrEqual(MEDIA_PAGES * MEDIA_PAGE * 3 / 1_000_000);
});

it('still refuses a PDF with no justified bound, whatever its transport', function (Closure $pdf): void {
    Http::fake();
    $run = RunContext::root('media', new RunBudget(10, 5.0, maxOutputTokensPerCall: 100), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 3, 'outputPerMTok' => 15, 'toolOverheadTokens' => 286]],
    ]);
    expect(fn () => callBudgetRun('send', callBudgetSession(), $run, [$pdf()]))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('budget_input_unbounded'));
    Http::assertNothingSent();
    expect($run->ledger->reservedCostUsd())->toBe(0.0);
})->with('pdf transports');

it('reserves exactly the context window for a 600-page claim on a 200k model', function (): void {
    Http::fakeSequence()->push(mediaReply(1, true));
    app()->instance(MediaInspector::class, new class implements MediaInspector
    {
        public function units(Media $part): ?MediaUnits
        {
            return new MediaUnits(pages: 600);
        }
    });
    $observer = new CostObserver;
    $run = mediaRun(['contextWindowTokens' => 200_000, 'maxDocumentPagesPerRequest' => 600], observer: $observer);
    callBudgetRun('send', callBudgetSession(), $run, [Document::fromFileId('file_600_pages')]);

    $call = $observer->reservations[0];
    expect($call->inputTokenBound)->toBe(200_000)
        ->and($call->diagnostics)->toContain(CallBudgetDiagnostic::InputWindowBound)
        ->and($call->worstCaseUsd)->toEqualWithDelta((200_000 * 3 + 100 * 15) / 1_000_000, 1e-12);
});

it('does not let a context window bound media when the request carries server tools', function (): void {
    Http::fake();
    $generation = Prism::text()->using('anthropic', 'budget-model')
        ->withPrompt('Read it', [Document::fromFileId('file_offline')])
        ->withProviderTools([new ProviderTool('web_search_20250305', 'web_search')]);
    $run = RunContext::root('media', new RunBudget(10, 5.0, maxOutputTokensPerCall: 100), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 3, 'outputPerMTok' => 15,
            'serverToolOverheadTokens' => ['web_search_20250305' => 1000], 'contextWindowTokens' => 200_000]],
    ]);
    $calls = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'budget-model', []));
    expect(fn () => $calls->text($generation, $run, static function (): void {}, static function (): void {}))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('budget_input_unbounded'));
    Http::assertNothingSent();
});

it('charges a lying inspector in full, reports budget_overrun, and refuses the next call', function (): void {
    // The inspector says one page; the provider bills three hundred.
    app()->instance(MediaInspector::class, new class implements MediaInspector
    {
        public function units(Media $part): ?MediaUnits
        {
            return new MediaUnits(pages: 1);
        }
    });
    Http::fakeSequence()->push(mediaReply(1, false, 300 * MEDIA_PAGE))->push(mediaReply(2, true));
    $observer = new CostObserver;
    $run = mediaRun(observer: $observer, cap: 50.0);
    expect(fn () => callBudgetRun('send', callBudgetSession(), $run, [Document::fromFileId('file_hostile')]))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('budget_overrun'));

    Http::assertSentCount(1);
    $actual = (300 * MEDIA_PAGE * 3 + 2 * 15) / 1_000_000;
    expect($observer->reservations)->toHaveCount(1)
        ->and($observer->reservations[0]->media[0]->source)->toBe('inspector')
        ->and($observer->settlements[0]->diagnostics)->toBe([CallBudgetDiagnostic::BudgetOverrun])
        ->and($observer->settlements[0]->chargedUsd)->toEqualWithDelta($actual, 1e-12)
        ->and($run->ledger->costUsd())->toEqualWithDelta($actual, 1e-12)
        ->and($run->ledger->reservedCostUsd())->toBe(0.0);
});

it('ignores an inspector that throws or reports zero, negative or absurd counts, and never under-counts', function (mixed $report): void {
    app()->instance(MediaInspector::class, new class($report) implements MediaInspector
    {
        public function __construct(private mixed $report) {}

        public function units(Media $part): ?MediaUnits
        {
            if ($this->report instanceof Throwable) {
                throw $this->report;
            }

            return new MediaUnits(pages: $this->report);
        }
    });
    Http::fakeSequence()->push(mediaReply(1, true));
    $observer = new CostObserver;
    callBudgetRun('send', callBudgetSession(), mediaRun(observer: $observer), [Document::fromFileId('file_offline')]);

    $call = $observer->reservations[0];
    expect($call->media[0]->source)->toBe('provider_cap')
        ->and($call->media[0]->tokens)->toBe(MEDIA_PAGES * MEDIA_PAGE);
    if ($report !== 1e300) {
        expect($call->diagnostics)->toContain(CallBudgetDiagnostic::MediaInspectorFailed);
    }
})->with([
    'throws' => [new RuntimeException('parser exploded')],
    'zero' => [0],
    'negative' => [-5],
    'NaN' => [NAN],
    'infinite' => [INF],
    'huge' => [1e300],
]);

it('bounds low-bitrate audio by its bytes only when the host sets a byte rate', function (): void {
    Http::fake();
    // 60 seconds at 4 kbps: 30,000 bytes. The bytes bound must be >= 60 s.
    $audio = Audio::fromBase64(base64_encode(str_repeat("\x01", 30_000)), 'audio/ogg');
    $request = Prism::text()->using('openai', 'gpt-test', ['api_key' => 'offline-only'])->withPrompt('Transcribe', [$audio]);
    $priced = fn (array $extra): CallBudget => CallBudget::forRun(RunContext::root('audio', new RunBudget(10, 5.0, maxOutputTokensPerCall: 100), [
        'openai' => ['gpt-test' => ['inputPerMTok' => 3, 'outputPerMTok' => 15, 'audioSecondTokenBound' => 10, ...$extra]],
    ]), 'openai', 'gpt-test', []);

    $estimate = $priced(['audioMinBytesPerSecond' => 500])->estimate($request->toRequest(), $request->provider());
    expect($estimate->media[0]->source)->toBe('bytes')
        ->and($estimate->media[0]->units)->toBeGreaterThanOrEqual(60);
    // No default byte rate: a hostile file can sit below any rate we would pick.
    expect(fn () => $priced([])->estimate($request->toRequest(), $request->provider()))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('budget_input_unbounded'));
    Http::assertNothingSent();
});

it('refuses Anthropic audio as media_unsupported before any request', function (string $shape): void {
    Http::fake();
    $run = mediaRun(['audioSecondTokenBound' => 32, 'maxAudioSecondsPerRequest' => 600, 'contextWindowTokens' => 200_000]);
    expect(fn () => callBudgetRun($shape, callBudgetSession(), $run, [Audio::fromBase64(base64_encode('OggS'), 'audio/ogg')]))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('media_unsupported'));
    Http::assertNothingSent();
})->with(['send', 'structured', 'stream']);

function mediaCounter(Closure $answer): object
{
    $counter = new class($answer) implements InputTokenCounter
    {
        public int $calls = 0;

        public function __construct(private Closure $answer) {}

        public function count(TextRequest|StructuredRequest $request): ?int
        {
            $this->calls++;

            return ($this->answer)($request);
        }
    };
    app()->instance(InputTokenCounter::class, $counter);

    return $counter;
}

it('lets a host count lower a safe bound but never raise it', function (int $count, string $source, int $tokens): void {
    mediaCounter(fn (): int => $count);
    Http::fakeSequence()->push(mediaReply(1, true));
    $observer = new CostObserver;
    callBudgetRun('send', callBudgetSession(), mediaRun(['countPolicy' => 'provider'], observer: $observer), [Document::fromFileId('file_offline')]);
    expect($observer->reservations[0]->media[0]->source)->toBe($source)
        ->and($observer->reservations[0]->media[0]->tokens)->toBe($tokens);
})->with([
    'lowers, with the 25% default margin' => [1000, 'counted', 1250],
    'never raises' => [10_000_000, 'provider_cap', MEDIA_PAGES * MEDIA_PAGE],
]);

it('falls back to the structural bound when the counter fails', function (Closure $answer): void {
    mediaCounter($answer);
    Http::fakeSequence()->push(mediaReply(1, true));
    $observer = new CostObserver;
    callBudgetRun('send', callBudgetSession(), mediaRun(['countPolicy' => 'provider'], observer: $observer), [Document::fromFileId('file_offline')]);
    expect($observer->reservations[0]->media[0]->source)->toBe('provider_cap')
        ->and($observer->reservations[0]->diagnostics)->toContain(CallBudgetDiagnostic::InputCounterFailed);
})->with([
    'throws' => [fn () => throw new RuntimeException('count endpoint down')],
    'null' => [fn (): ?int => null],
    'negative' => [fn (): int => -1],
]);

it('never asks the counter under the default structural policy', function (): void {
    $counter = mediaCounter(fn (): int => 1);
    Http::fakeSequence()->push(mediaReply(1, true));
    callBudgetRun('send', callBudgetSession(), mediaRun(), [Document::fromFileId('file_offline')]);
    expect($counter->calls)->toBe(0);
});

it('caches a count within a run and asks again in a different run', function (): void {
    $counter = mediaCounter(fn (): int => 1000);
    $session = callBudgetSession();
    // Two model steps replay the same PDF: one count for this run.
    Http::fakeSequence()->push(mediaReply(1, false))->push(mediaReply(2, true))->push(mediaReply(3, true));
    callBudgetRun('send', $session, mediaRun(['countPolicy' => 'provider']), [Document::fromFileId('file_offline')]);
    expect($counter->calls)->toBe(1);
    // A different run is a different scope: never a shared, global cache.
    callBudgetRun('send', $session, mediaRun(['countPolicy' => 'provider'], root: 'media-2'));
    expect($counter->calls)->toBe(2);
});

it('lets a replayed thread holding an old PDF take its next turn', function (): void {
    Http::fakeSequence()->push(mediaReply(1, true))->push(mediaReply(2, true));
    $session = callBudgetSession();
    $observer = new CostObserver;
    callBudgetRun('send', $session, mediaRun(observer: $observer), [Document::fromFileId('file_offline')]);
    callBudgetRun('send', $session, mediaRun(observer: $observer, root: 'media-2'), [], 'and now?');
    Http::assertSentCount(2);
    expect($observer->reservations)->toHaveCount(2)
        ->and($observer->reservations[1]->media)->toHaveCount(1)
        ->and($observer->reservations[1]->media[0]->source)->toBe('provider_cap');
});

it('charges unit-billed document USD per page at settlement', function (): void {
    Http::fakeSequence()->push(mediaReply(1, true, 10));
    $observer = new CostObserver;
    callBudgetRun('send', callBudgetSession(), mediaRun(['documentPerPageUsd' => 0.001], observer: $observer), [Document::fromFileId('file_offline')]);
    expect($observer->reservations[0]->mediaUsd)->toEqualWithDelta(MEDIA_PAGES * 0.001, 1e-12)
        ->and($observer->settlements[0]->chargedUsd)->toEqualWithDelta((10 * 3 + 2 * 15) / 1_000_000 + MEDIA_PAGES * 0.001, 1e-12)
        ->and($observer->settlements[0]->diagnostics)->toBe([]);
});

it('refuses a present but invalid media key rather than reading it as unset', function (mixed $value): void {
    Http::fake();
    expect(fn () => callBudgetRun('send', callBudgetSession(), mediaRun(['contextWindowTokens' => $value]), [Document::fromFileId('file_offline')]))
        ->toThrow(fn (RunNotPermitted $failure) => expect($failure->code())->toBe('budget_input_unbounded'));
    Http::assertNothingSent();
})->with(['zero' => [0], 'negative' => [-1], 'fraction' => [1.5], 'string' => ['200000'], 'bool' => [true]]);

it('keeps a pasted text copy of an inline PDF charged by the byte', function (): void {
    Http::fakeSequence()->push(mediaReply(1, true));
    $observer = new CostObserver;
    $pdf = mediaPdf();
    callBudgetRun('send', callBudgetSession(), mediaRun(observer: $observer), [Document::fromBase64($pdf, 'application/pdf')], $pdf);
    // Only the document block's copy is discounted; the prompt's copy is text.
    expect($observer->reservations[0]->inputTokenBound)->toBeGreaterThan(MEDIA_PAGES * MEDIA_PAGE + strlen($pdf));
});

it('bounds a declared text document by its bytes on Anthropic and by pages elsewhere', function (): void {
    $text = Document::fromBase64(base64_encode('%PDF-1.7 claimed to be text'), 'text/plain');
    $priced = fn (string $provider): CallBudget => CallBudget::forRun(RunContext::root('text-doc', new RunBudget(10, 5.0, maxOutputTokensPerCall: 100), [
        $provider => ['m' => ['inputPerMTok' => 3, 'outputPerMTok' => 15, 'documentPageTokenBound' => MEDIA_PAGE, 'maxDocumentPagesPerRequest' => MEDIA_PAGES]],
    ]), $provider, 'm', []);
    $anthropic = Prism::text()->using('anthropic', 'm')->withPrompt('Read', [$text]);
    $openai = Prism::text()->using('openai', 'm', ['api_key' => 'offline-only'])->withPrompt('Read', [$text]);
    expect($priced('anthropic')->estimate($anthropic->toRequest(), $anthropic->provider())->media[0]->source)->toBe('bytes')
        ->and($priced('openai')->estimate($openai->toRequest())->media[0]->source)->toBe('provider_cap');
});
