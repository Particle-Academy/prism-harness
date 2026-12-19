<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Illuminate\Contracts\Support\Arrayable;
use Prism\Harness\Context\CacheBreakpoints;
use Prism\Harness\Contracts\InputTokenCounter;
use Prism\Harness\Contracts\MediaInspector;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Prism\Exceptions\PrismUnprojectableRequestException;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Media\Video;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

/** Trusted, caller-supplied prices. No remote discovery and no guessed model rates. */
final readonly class CallBudget
{
    public const MESSAGE_OVERHEAD = 64;

    /** @param array<string, mixed> $price */
    private function __construct(
        private array $price,
        public int $maxOutputTokens,
        public bool $requiresCompleteBilling,
        private string $provider = '',
        private string $model = '',
        private ?MediaInspector $inspector = null,
        private ?InputTokenCounter $counter = null,
        private InputTokenCounts $counts = new InputTokenCounts,
    ) {}

    /** @param array<string, mixed> $configured */
    public static function forRun(RunContext $run, string $provider, string $model, array $configured): self
    {
        [$price, $billing] = self::priced($run, $provider, $model, $configured);
        $maxOutput = $run->budget->maxOutputTokensPerCall;
        if ($maxOutput === null || $maxOutput < 1) {
            throw RunNotPermitted::callBudget('budget_unbounded_output');
        }

        $container = function_exists('app') ? app() : null;
        $inspector = $container !== null && $container->bound(MediaInspector::class) ? $container->make(MediaInspector::class) : null;
        $counter = $container !== null && $container->bound(InputTokenCounter::class) ? $container->make(InputTokenCounter::class) : null;

        return new self($price, $maxOutput, $billing === 'reported-complete', $provider, $model,
            $inspector instanceof MediaInspector ? $inspector : null, $counter instanceof InputTokenCounter ? $counter : null);
    }

    /**
     * Refuse a binding with no valid price (G-391.6): every binding a run
     * may fall back to is priced before the run's first call, capped or not,
     * so an unpriced one refuses the run at start, never at failover.
     *
     * @param  array<string, mixed>  $configured
     *
     * @throws RunNotPermitted budget_unpriced
     */
    public static function assertPriced(RunContext $run, string $provider, string $model, array $configured): void
    {
        self::priced($run, $provider, $model, $configured);
    }

    /**
     * @param  array<string, mixed>  $configured
     * @return array{array<string, mixed>, string}
     */
    private static function priced(RunContext $run, string $provider, string $model, array $configured): array
    {
        $price = $run->pricing[$provider][$model] ?? $configured[$provider][$model] ?? null;
        if (! is_array($price)) {
            throw RunNotPermitted::callBudget('budget_unpriced');
        }
        self::validateRates($price);
        $billing = $price['billing'] ?? (strtolower($provider) === 'openrouter' ? 'reported-complete' : 'reported-or-tokens');
        if (! in_array($billing, ['reported-complete', 'reported-or-tokens'], true)
            || (strtolower($provider) === 'openrouter' && $billing !== 'reported-complete')) {
            throw RunNotPermitted::callBudget('budget_unpriced');
        }
        $multiplier = $price['multiplier'] ?? 1;
        if ((! is_int($multiplier) && ! is_float($multiplier)) || ! is_finite((float) $multiplier) || $multiplier <= 0) {
            throw RunNotPermitted::callBudget('budget_unpriced');
        }
        $tiers = $price['tiers'] ?? [];
        if (! is_array($tiers) || ! array_is_list($tiers)) {
            throw RunNotPermitted::callBudget('budget_unpriced');
        }
        $previous = -1;
        foreach ($tiers as $tier) {
            if (! is_array($tier) || ! is_int($tier['aboveInputTokens'] ?? null) || $tier['aboveInputTokens'] <= $previous) {
                throw RunNotPermitted::callBudget('budget_unpriced');
            }
            self::validateRates($tier);
            $previous = $tier['aboveInputTokens'];
        }

        /** @var array<string, mixed> $price */
        return [$price, $billing];
    }

    /** The price multiplier, applied to unit-billed media USD as to token cost. */
    public function multiplier(): float
    {
        return (float) ($this->price['multiplier'] ?? 1);
    }

    /** @param 'text'|'structured'|'stream'|null $mode */
    public function worstCase(TextRequest|StructuredRequest $request, ?Provider $provider = null, ?string $mode = null): float
    {
        return $this->estimate($request, $provider, $mode)->worstCaseUsd;
    }

    /** @param 'text'|'structured'|'stream'|null $mode */
    public function estimate(TextRequest|StructuredRequest $request, ?Provider $provider = null, ?string $mode = null): CallBudgetEstimate
    {
        $estimate = $this->inputEstimate($request, $provider, $mode);
        $input = $estimate['tokens'];
        $rates = $this->ratesAt($input, conservative: true);
        $inputPrice = max($rates['inputPerMTok'], $rates['cacheWritePerMTok'] ?? 0, $rates['cacheReadPerMTok'] ?? 0);
        // A one-hour cache write costs about twice the input price (G-391.2).
        // A request that asks for one is priced at the one-hour write rate,
        // and refused when none is configured: the five-minute rate would
        // under-reserve it.
        if (self::writesOneHour($request)) {
            if (! $this->pricesOneHour()) {
                throw RunNotPermitted::callBudget('budget_unpriced');
            }
            $inputPrice = max($inputPrice, $rates['cacheWrite1hPerMTok']);
        }

        $mediaUsd = $estimate['media']->mediaUsd * $this->multiplier();
        $cost = ($input * $inputPrice + $this->maxOutputTokens * $rates['outputPerMTok'])
            * ($this->price['multiplier'] ?? 1) / 1_000_000 + $mediaUsd;

        return new CallBudgetEstimate($input, $cost, $estimate['diagnostics'], $estimate['media']->parts, $mediaUsd);
    }

    /**
     * A deliberately conservative UTF-8 BYTE bound, not a tokenizer estimate.
     * Use the configured provider's projected body when available. Storage-only
     * replay shadows and tool-result args are then absent. Keep the legacy
     * stored-byte calculation when projection is unavailable or unprojectable.
     * Matched inline image data is charged only through the explicit image
     * bound. URI prefixes, JSON framing and unmatched bytes stay counted.
     *
     * @param  'text'|'structured'|'stream'|null  $mode
     */
    public function inputTokenBound(TextRequest|StructuredRequest $request, ?Provider $provider = null, ?string $mode = null): int
    {
        return $this->inputEstimate($request, $provider, $mode)['tokens'];
    }

    /**
     * The byte bound over everything but media, then the media bound
     * (G-391.1) over the media parts, capped by the context window.
     *
     * @param  'text'|'structured'|'stream'|null  $mode
     * @return array{tokens: int, diagnostics: list<CallBudgetDiagnostic>, media: MediaBound}
     */
    private function inputEstimate(TextRequest|StructuredRequest $request, ?Provider $provider, ?string $mode): array
    {
        [$parts, $inline] = $this->mediaParts($request);
        // Before projection, so before any request: a provider mapper must not
        // be the one to report unsupported media as a budget problem.
        MediaInputBound::assertSupported($parts, $this->provider);
        $base = $this->baseEstimate($request, $provider, $mode, $inline);
        $serverTools = $request->providerTools() !== []
            || ($request->providerOptions('mcp_servers') !== null && $request->providerOptions('mcp_servers') !== []);
        $inspector = $this->inspector;
        $media = MediaInputBound::compute(
            $parts,
            $this->price,
            $this->provider,
            $base['tokens'],
            $serverTools,
            $inspector === null ? null : fn (MediaPart $part): ?MediaUnits => $part->media === null ? null : $inspector->units($part->media),
            $this->counter === null ? null : fn (MediaPart $part): mixed => $this->countPart($part),
        );

        return ['tokens' => $media->inputTokens, 'diagnostics' => [...$base['diagnostics'], ...$media->diagnostics], 'media' => $media];
    }

    /**
     * Ask the host counter for a request holding only this part. Cached for
     * this run by digest, never globally (G-391.1 threat model).
     */
    private function countPart(MediaPart $part): mixed
    {
        $counter = $this->counter;
        if ($counter === null || $part->media === null || $part->identity === null) {
            return null;
        }
        $key = hash('sha256', $this->provider."\0".$this->model."\0".$part->kind."\0".$part->identity);

        return $this->counts->remember($key, fn (): ?int => $counter->count(new TextRequest(
            model: $this->model, providerKey: $this->provider, messages: [new UserMessage('', [$part->media])],
        )));
    }

    /**
     * Every document, audio and video part in the request, in order, and the
     * base64 of the inline user parts whose bytes the media bound replaces.
     * Media of any other class, and a non-image tool artifact the bound has no
     * kind for, stays refused.
     *
     * @return array{list<MediaPart>, list<string>}
     */
    private function mediaParts(TextRequest|StructuredRequest $request): array
    {
        $parts = [];
        $inline = [];
        foreach ($request->messages() as $message) {
            if ($message instanceof UserMessage) {
                foreach ($message->additionalContent as $part) {
                    if ($part instanceof Image || $part instanceof Text) {
                        continue;
                    }
                    $described = $this->describe($part);
                    $parts[] = $described;
                    if ($described->transport === 'inline' && ($data = $part->base64()) !== null && $data !== '') {
                        $inline[] = $data;
                    }
                }
            }
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    foreach ($result->artifacts as $artifact) {
                        if (! str_starts_with($artifact->mimeType, 'image/')) {
                            $parts[] = $this->describeArtifact($artifact);
                        }
                    }
                }
            }
        }

        return [$parts, $inline];
    }

    private function describe(Media $part): MediaPart
    {
        $kind = match (true) {
            $part instanceof Document => 'document',
            $part instanceof Audio => 'audio',
            $part instanceof Video => 'video',
            default => throw RunNotPermitted::callBudget('budget_input_unbounded'),
        };
        if ($part instanceof Document && $part->isChunks()) {
            $chunks = $part->chunks() ?? [];
            $bytes = 0;
            foreach ($chunks as $chunk) {
                $bytes += strlen(is_string($chunk) ? $chunk : (string) json_encode($chunk));
            }

            return new MediaPart($kind, 'text', $bytes, $part, 'chunks:'.hash('sha256', (string) json_encode($chunks)));
        }
        if ($part->isFileId()) {
            return new MediaPart($kind, 'file_id', null, $part, 'file_id:'.hash('sha256', (string) $part->fileId()));
        }
        if ($part->isUrl()) {
            // Never fetched: a URL's local size is meaningless to its bill.
            return new MediaPart($kind, 'url', null, $part, 'url:'.hash('sha256', (string) $part->url()));
        }
        $raw = $part->rawContent();
        if ($raw === null) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        // Only a DECLARED plain-text document (Document::fromText), never a
        // sniffed one, and only where the projection is known to send it as a
        // text source (Anthropic). Elsewhere a caller-declared mime type is no
        // proof the provider will not read the bytes as pages.
        $transport = $part instanceof Document && $part->mimeType === 'text/plain'
            && strtolower($this->provider) === 'anthropic' ? 'text' : 'inline';

        return new MediaPart($kind, $transport, strlen($raw), $part, $transport.':'.hash('sha256', $raw));
    }

    private function describeArtifact(Artifact $artifact): MediaPart
    {
        $mime = strtolower($artifact->mimeType);
        [$kind, $media] = match (true) {
            $mime === 'application/pdf' => ['document', Document::fromBase64($artifact->data, $artifact->mimeType)],
            str_starts_with($mime, 'audio/') => ['audio', Audio::fromBase64($artifact->data, $artifact->mimeType)],
            str_starts_with($mime, 'video/') => ['video', Video::fromBase64($artifact->data, $artifact->mimeType)],
            default => throw RunNotPermitted::callBudget('budget_input_unbounded'),
        };
        $raw = base64_decode($artifact->data, true);
        if ($raw === false) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }

        return new MediaPart($kind, 'inline', strlen($raw), $media, 'inline:'.hash('sha256', $raw));
    }

    /**
     * @param  'text'|'structured'|'stream'|null  $mode
     * @param  list<string>  $inline
     * @return array{tokens: int, diagnostics: list<CallBudgetDiagnostic>}
     */
    private function baseEstimate(TextRequest|StructuredRequest $request, ?Provider $provider, ?string $mode, array $inline): array
    {
        if ($provider === null) {
            return ['tokens' => $this->storedInputTokenBound($request), 'diagnostics' => []];
        }
        try {
            $payload = $provider->projectPayload($request, $mode ?? ($request instanceof StructuredRequest ? 'structured' : 'text'));
        } catch (PrismUnprojectableRequestException) {
            return ['tokens' => $this->storedInputTokenBound($request), 'diagnostics' => []];
        } catch (Throwable) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        if ($payload === null) {
            return ['tokens' => $this->storedInputTokenBound($request), 'diagnostics' => []];
        }

        $storedMessages = count($request->systemPrompts()) + count($request->messages());
        $mappedMessages = 0;
        foreach (['system', 'messages', 'input'] as $field) {
            if (is_array($payload[$field] ?? null)) {
                $mappedMessages += count($payload[$field]);
            }
        }
        $mappedTools = is_array($payload['tools'] ?? null) ? count($payload['tools']) : 0;

        try {
            $images = ProjectedImageBytes::analyse($payload, $request, $provider);
            $bytes = $this->bytes($payload) - $images['excludedBytes'] - ProjectedMediaBytes::excluded($payload, $inline);
        } catch (Throwable) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        if ($bytes < 0) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }

        return [
            'tokens' => $bytes + self::MESSAGE_OVERHEAD * (1 + max($storedMessages, $mappedMessages)
                + max(count($request->tools()), $mappedTools)) + $this->projectionOverhead($request),
            'diagnostics' => $images['diagnostics'],
        ];
    }

    /** Keep the original calculation intact for unsupported/unprojectable requests. */
    private function storedInputTokenBound(TextRequest|StructuredRequest $request): int
    {
        $total = self::MESSAGE_OVERHEAD;
        foreach ([...$request->systemPrompts(), ...$request->messages()] as $message) {
            if (! $message instanceof Arrayable) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $data = $message->toArray();
            if ($message instanceof UserMessage) {
                $parts = [];
                foreach ($message->additionalContent as $part) {
                    if ($part instanceof Text) {
                        $parts[] = $part->toArray();
                    } elseif ($part instanceof Image) {
                        $total += $this->imageBound();
                    }
                    // Other media is charged by the media bound (G-391.1), not by its bytes.
                }
                $data['additional_content'] = $parts;
            }
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $index => $result) {
                    foreach ($result->artifacts as $artifact) {
                        if (str_starts_with($artifact->mimeType, 'image/')) {
                            $total += $this->imageBound();
                        }
                    }
                    $data['tool_results'][$index]['artifacts'] = array_map(fn ($artifact): array => [
                        'id' => $artifact->id, 'mime_type' => $artifact->mimeType, 'metadata' => $artifact->metadata,
                    ], $result->artifacts);
                }
            }
            $total += self::MESSAGE_OVERHEAD + $this->bytes($data);
        }
        foreach ($request->tools() as $tool) {
            $total += self::MESSAGE_OVERHEAD + $this->bytes([
                'name' => $tool->name(), 'description' => $tool->description(),
                'schema' => ['type' => 'object', 'properties' => $tool->parametersAsObject(), 'required' => $tool->requiredParameters()],
            ]);
        }
        if ($request->tools() !== []) {
            $overhead = $this->price['toolOverheadTokens'] ?? null;
            if (! is_int($overhead) || $overhead < 0) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $total += $overhead;
        }
        foreach ($request->providerTools() as $tool) {
            $overhead = $this->price['serverToolOverheadTokens'][$tool->type] ?? null;
            if (! is_int($overhead) || $overhead < 0) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $total += $overhead + $this->bytes([$tool->type, $tool->name, $tool->options]);
        }
        // Hosted MCP responses introduce input the caller cannot bound here.
        if ($request->providerOptions('mcp_servers') !== null && $request->providerOptions('mcp_servers') !== []) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        $total += $this->bytes($request->providerOptions());
        if ($request instanceof StructuredRequest) {
            $total += $this->bytes($request->schema()->toArray());
        }

        return $total;
    }

    /** Non-text and hidden provider costs are not bounded by JSON size alone. */
    private function projectionOverhead(TextRequest|StructuredRequest $request): int
    {
        $total = 0;
        foreach ([...$request->systemPrompts(), ...$request->messages()] as $message) {
            if (! $message instanceof Arrayable) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            if ($message instanceof UserMessage) {
                foreach ($message->additionalContent as $part) {
                    // Other media is charged by the media bound (G-391.1).
                    if ($part instanceof Image) {
                        $total += $this->imageBound();
                    }
                }
            }
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    foreach ($result->artifacts as $artifact) {
                        if (str_starts_with($artifact->mimeType, 'image/')) {
                            $total += $this->imageBound();
                        }
                    }
                }
            }
        }
        if ($request->tools() !== []) {
            $overhead = $this->price['toolOverheadTokens'] ?? null;
            if (! is_int($overhead) || $overhead < 0) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $total += $overhead;
        }
        foreach ($request->providerTools() as $tool) {
            $overhead = $this->price['serverToolOverheadTokens'][$tool->type] ?? null;
            if (! is_int($overhead) || $overhead < 0) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $total += $overhead;
        }
        if ($request->providerOptions('mcp_servers') !== null && $request->providerOptions('mcp_servers') !== []) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }

        return $total;
    }

    /** @param array<string, mixed> $additionalContent */
    public function costOf(?Usage $usage, array $additionalContent = []): ?float
    {
        if ($usage === null || ($this->requiresCompleteBilling
            && data_get($additionalContent, 'openrouter_billing.complete') !== true)) {
            return null;
        }
        if ($usage->cost !== null) {
            return is_finite($usage->cost) && $usage->cost >= 0 ? $usage->cost : null;
        }
        // Token prices cannot reconstruct separately billed router fees or
        // missing upstream estimates. Keep the full reservation instead.
        if ($this->requiresCompleteBilling) {
            return null;
        }
        if (min($usage->promptTokens, $usage->completionTokens, $usage->cacheReadInputTokens ?? 0, $usage->cacheWriteInputTokens ?? 0) < 0) {
            return null;
        }
        // A real call always reads input. No input tokens and no reported cost
        // is a placeholder (core's stream fallback is `new Usage(0, 0)`), not a
        // free call, so it is unknown and charged the reserved maximum.
        if ($usage->promptTokens + ($usage->cacheWriteInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0) < 1) {
            return null;
        }
        // Cache counters are separate from ordinary prompt tokens in Prism's
        // usage contract. Thinking is already part of completionTokens.
        $rates = $this->ratesAt($usage->promptTokens + ($usage->cacheWriteInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0));
        // The one-hour share of the writes, at its own rate (G-391.2); never
        // more than the writes reported.
        $writeOneHour = min(max(0, $usage->cacheWrite1hInputTokens ?? 0), max(0, $usage->cacheWriteInputTokens ?? 0));
        $cost = ($usage->promptTokens * $rates['inputPerMTok']
            + $usage->completionTokens * $rates['outputPerMTok']
            + $writeOneHour * $rates['cacheWrite1hPerMTok']
            + max(0, ($usage->cacheWriteInputTokens ?? 0) - $writeOneHour) * ($rates['cacheWritePerMTok'] ?? $rates['inputPerMTok'])
            + ($usage->cacheReadInputTokens ?? 0) * ($rates['cacheReadPerMTok'] ?? $rates['inputPerMTok']))
            * ($this->price['multiplier'] ?? 1) / 1_000_000;

        return is_finite($cost) ? $cost : null;
    }

    private function imageBound(): int
    {
        $bound = $this->price['imageTokenBound'] ?? null;
        if (! is_int($bound) || $bound < 1) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }

        return $bound;
    }

    /** @param array<string, mixed> $rates */
    private static function validateRates(array $rates): void
    {
        foreach (['inputPerMTok', 'outputPerMTok', 'cacheWritePerMTok', 'cacheReadPerMTok', 'cacheWrite1hPerMTok'] as $key) {
            $value = $rates[$key] ?? null;
            if ($value === null && in_array($key, ['cacheWritePerMTok', 'cacheReadPerMTok', 'cacheWrite1hPerMTok'], true)) {
                continue;
            }
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0) {
                throw RunNotPermitted::callBudget('budget_unpriced');
            }
        }
    }

    /** @return array<string, float> */
    private function ratesAt(int $input, bool $conservative = false): array
    {
        $rates = $this->rateValues($this->price);
        foreach ($this->price['tiers'] ?? [] as $tier) {
            if ($input <= $tier['aboveInputTokens']) {
                break;
            }
            $next = $this->rateValues($tier);
            // Even a misconfigured descending tier must not make an upper
            // bound cheaper than a shorter actual prompt could have been.
            foreach ($next as $key => $value) {
                $rates[$key] = $conservative ? max($rates[$key], $value) : $value;
            }
        }

        return $rates;
    }

    /** @param array<string, mixed> $rates
     * @return array<string, float>
     */
    private function rateValues(array $rates): array
    {
        return [
            'inputPerMTok' => (float) $rates['inputPerMTok'],
            'outputPerMTok' => (float) $rates['outputPerMTok'],
            'cacheWritePerMTok' => (float) ($rates['cacheWritePerMTok'] ?? $rates['inputPerMTok']),
            'cacheReadPerMTok' => (float) ($rates['cacheReadPerMTok'] ?? $rates['inputPerMTok']),
            'cacheWrite1hPerMTok' => (float) ($rates['cacheWrite1hPerMTok'] ?? $rates['cacheWritePerMTok'] ?? $rates['inputPerMTok']),
        ];
    }

    /** Whether the request carries a one-hour cache mark, from any source the Anthropic map reads. */
    private static function writesOneHour(TextRequest|StructuredRequest $request): bool
    {
        foreach (CacheBreakpoints::hostMarks($request) as $mark) {
            if ($mark['ttl'] === '1h') {
                return true;
            }
        }

        return false;
    }

    /** A one-hour write rate is configured at the base price and on every tier. */
    private function pricesOneHour(): bool
    {
        if (! isset($this->price['cacheWrite1hPerMTok'])) {
            return false;
        }
        foreach ($this->price['tiers'] ?? [] as $tier) {
            if (is_array($tier) && (isset($tier['cacheWritePerMTok']) || isset($tier['inputPerMTok'])) && ! isset($tier['cacheWrite1hPerMTok'])) {
                return false;
            }
        }

        return true;
    }

    private function bytes(mixed $value): int
    {
        try {
            return strlen(json_encode($value, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
    }
}
