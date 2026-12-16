<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Illuminate\Contracts\Support\Arrayable;
use Prism\Harness\Context\CacheBreakpoints;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Prism\Exceptions\PrismUnprojectableRequestException;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

/** Trusted, caller-supplied prices. No remote discovery and no guessed model rates. */
final readonly class CallBudget
{
    public const MESSAGE_OVERHEAD = 64;

    /** @param array<string, mixed> $price */
    private function __construct(private array $price, public int $maxOutputTokens, public bool $requiresCompleteBilling) {}

    /** @param array<string, mixed> $configured */
    public static function forRun(RunContext $run, string $provider, string $model, array $configured): self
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
        $maxOutput = $run->budget->maxOutputTokensPerCall;
        if ($maxOutput === null || $maxOutput < 1) {
            throw RunNotPermitted::callBudget('budget_unbounded_output');
        }

        return new self($price, $maxOutput, $billing === 'reported-complete');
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

        $cost = ($input * $inputPrice + $this->maxOutputTokens * $rates['outputPerMTok'])
            * ($this->price['multiplier'] ?? 1) / 1_000_000;

        return new CallBudgetEstimate($input, $cost, $estimate['diagnostics']);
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
     * @param  'text'|'structured'|'stream'|null  $mode
     * @return array{tokens: int, diagnostics: list<CallBudgetDiagnostic>}
     */
    private function inputEstimate(TextRequest|StructuredRequest $request, ?Provider $provider, ?string $mode): array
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
            $bytes = $this->bytes($payload) - $images['excludedBytes'];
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
                    } else {
                        throw RunNotPermitted::callBudget('budget_input_unbounded');
                    }
                }
                $data['additional_content'] = $parts;
            }
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $index => $result) {
                    foreach ($result->artifacts as $artifact) {
                        if (! str_starts_with($artifact->mimeType, 'image/')) {
                            throw RunNotPermitted::callBudget('budget_input_unbounded');
                        }
                        $total += $this->imageBound();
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
                    if ($part instanceof Image) {
                        $total += $this->imageBound();
                    } elseif (! $part instanceof Text) {
                        throw RunNotPermitted::callBudget('budget_input_unbounded');
                    }
                }
            }
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    foreach ($result->artifacts as $artifact) {
                        if (! str_starts_with($artifact->mimeType, 'image/')) {
                            throw RunNotPermitted::callBudget('budget_input_unbounded');
                        }
                        $total += $this->imageBound();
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
