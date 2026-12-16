<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Closure;
use Prism\Harness\Exceptions\RunNotPermitted;
use Throwable;

/**
 * The media input cost bound (G-391.1), as a pure function.
 *
 * Every provider bills a document by the page and audio or video by the
 * second, never by the bytes it was sent as, so neither the 1-byte-1-token
 * rule nor a byte heuristic bounds them: base64 over-counts wildly, and a
 * file id or URL is a few local bytes the provider expands to a whole
 * document. Each part is reserved at the SMALLEST of the upper bounds the
 * harness can justify, and the call is then capped by the model's context
 * window, which every provider enforces by rejecting the request unbilled:
 *
 *     units(part)  = min(inspector units, ceil(bytes / minBytesPerSecond), provider cap)
 *     tokens(part) = units x perUnitTokens, else contextWindowTokens, else REFUSED
 *     input        = min(baseTokens + sum(tokens), contextWindowTokens)
 *
 * Every input to min() is itself an upper bound, never an estimate. A host
 * count (countPolicy 'provider') can only LOWER a part's already-safe bound.
 * A context window is not a bound when the request carries server tools: they
 * loop inside one request and can bill past it.
 *
 * The same function, with the same inputs, outputs and refusal codes, ships
 * in prism-harness-ts (`mediaInputBound`) and prism-harness-py
 * (`media_input_bound`); the `harness-media-bound` corpus pins all three.
 */
final class MediaInputBound
{
    /** 2^53 - 1: every product and sum saturates here, identically in all three languages. */
    public const MAX_TOKENS = 9007199254740991;

    /** The fail-closed answer to the design's open question 2 (10% or 25%). */
    public const DEFAULT_COUNT_MARGIN = 0.25;

    public const KINDS = ['document', 'audio', 'video'];

    public const TRANSPORTS = ['inline', 'file_id', 'url', 'text'];

    private const UNIT_TOKEN_KEYS = ['document' => 'documentPageTokenBound', 'audio' => 'audioSecondTokenBound', 'video' => 'videoSecondTokenBound'];

    private const CAP_KEYS = ['document' => 'maxDocumentPagesPerRequest', 'audio' => 'maxAudioSecondsPerRequest', 'video' => 'maxVideoSecondsPerRequest'];

    /** No default: a hostile audio file can sit below any byte rate, so the host opts in. */
    private const BYTE_KEYS = ['audio' => 'audioMinBytesPerSecond', 'video' => 'videoMinBytesPerSecond'];

    private const USD_KEYS = ['document' => 'documentPerPageUsd', 'audio' => 'audioInputPerMinuteUsd'];

    private const INT_KEYS = [
        'documentPageTokenBound', 'audioSecondTokenBound', 'videoSecondTokenBound',
        'maxDocumentPagesPerRequest', 'maxAudioSecondsPerRequest', 'maxVideoSecondsPerRequest',
        'audioMinBytesPerSecond', 'videoMinBytesPerSecond', 'contextWindowTokens',
    ];

    /** Media a provider does not accept at all: refused before any request, not reported as a budget problem. */
    private const UNSUPPORTED = ['anthropic' => ['audio', 'video']];

    /**
     * @param  list<MediaPart>  $parts
     * @param  array<string, mixed>  $price  one model's price-table entry (trusted caller config)
     * @param  (Closure(MediaPart): mixed)|null  $inspector  returns ?MediaUnits; anything else is ignored
     * @param  (Closure(MediaPart): mixed)|null  $counter  returns ?int; anything else is ignored
     *
     * @throws RunNotPermitted budget_input_unbounded | media_unsupported
     */
    public static function compute(
        array $parts,
        array $price,
        string $provider,
        int $baseTokens,
        bool $serverTools = false,
        ?Closure $inspector = null,
        ?Closure $counter = null,
    ): MediaBound {
        if ($baseTokens < 0) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        self::assertSupported($parts, $provider);
        $config = self::config($price);
        $window = $serverTools ? null : $config['contextWindowTokens'];
        $diagnostics = [];
        $bounds = [];
        $mediaTokens = 0;
        $mediaUsd = 0.0;

        foreach ($parts as $part) {
            $kind = $part->kind;
            $units = null;
            $tokens = null;
            $source = null;
            if ($part->transport === 'text') {
                if ($kind !== 'document' || ! is_int($part->bytes) || $part->bytes < 0) {
                    throw RunNotPermitted::callBudget('budget_input_unbounded');
                }
                // Text is text: the 1-byte-1-token rule bounds it, as everywhere else.
                $tokens = min($part->bytes, self::MAX_TOKENS);
                $source = 'bytes';
            } else {
                /** @var list<array{int, string}> $candidates */
                $candidates = [];
                if ($inspector !== null) {
                    try {
                        $reported = $inspector($part);
                    } catch (Throwable) {
                        $reported = false;
                    }
                    if ($reported instanceof MediaUnits) {
                        $value = $kind === 'document' ? $reported->pages : $reported->seconds;
                        if ($value !== null) {
                            $measured = self::positiveUnits($value);
                            if ($measured === null) {
                                $diagnostics[] = CallBudgetDiagnostic::MediaInspectorFailed;
                            } else {
                                $candidates[] = [$measured, 'inspector'];
                            }
                        }
                    } elseif ($reported !== null) {
                        $diagnostics[] = CallBudgetDiagnostic::MediaInspectorFailed;
                    }
                }
                $rate = isset(self::BYTE_KEYS[$kind]) ? $config[self::BYTE_KEYS[$kind]] : null;
                if ($rate !== null && $part->transport === 'inline' && is_int($part->bytes) && $part->bytes >= 0) {
                    // Never zero: a provider may still bill a part we measured as empty.
                    $candidates[] = [max(1, intdiv($part->bytes, $rate) + ($part->bytes % $rate > 0 ? 1 : 0)), 'bytes'];
                }
                $cap = $config[self::CAP_KEYS[$kind]];
                if ($cap !== null) {
                    $candidates[] = [$cap, 'provider_cap'];
                }
                foreach ($candidates as [$candidateUnits, $candidateSource]) {
                    if ($units === null || $candidateUnits < $units) {
                        $units = $candidateUnits;
                        $source = $candidateSource;
                    }
                }
                $perUnit = $config[self::UNIT_TOKEN_KEYS[$kind]];
                if ($units !== null && $perUnit !== null) {
                    $tokens = self::multiply($units, $perUnit);
                } else {
                    $source = null;
                }
            }
            if ($tokens === null) {
                if ($window === null) {
                    throw RunNotPermitted::callBudget('budget_input_unbounded');
                }
                $tokens = $window;
                $source = 'context_window';
            }

            $usd = 0.0;
            $usdRate = isset(self::USD_KEYS[$kind]) ? $config[self::USD_KEYS[$kind]] : null;
            if ($usdRate !== null) {
                // Billed per unit: a window or a count bounds tokens, never pages or minutes.
                if ($units === null || $part->transport === 'text') {
                    throw RunNotPermitted::callBudget('budget_input_unbounded');
                }
                $billed = $kind === 'audio' ? intdiv($units, 60) + ($units % 60 > 0 ? 1 : 0) : $units;
                $usd = $billed * $usdRate;
            }

            if ($config['countPolicy'] === 'provider' && $counter !== null && ! $serverTools) {
                try {
                    $count = self::count($counter($part));
                } catch (Throwable) {
                    $count = null;
                }
                if ($count === null) {
                    $diagnostics[] = CallBudgetDiagnostic::InputCounterFailed;
                } else {
                    $margined = ceil($count * (1 + $config['countMargin']));
                    $margined = $margined >= self::MAX_TOKENS ? self::MAX_TOKENS : (int) $margined;
                    if ($margined < $tokens) {
                        $tokens = $margined;
                        $source = 'counted';
                    }
                }
            }

            $bounds[] = new MediaPartBound($kind, (string) $source, $units, $tokens, $usd);
            $mediaTokens = self::add($mediaTokens, $tokens);
            $mediaUsd += $usd;
        }

        $input = self::add($baseTokens, $mediaTokens);
        if ($window !== null && $input > $window) {
            $input = $window;
            $diagnostics[] = CallBudgetDiagnostic::InputWindowBound;
        }

        return new MediaBound($input, $mediaTokens, $mediaUsd, $bounds, array_values(array_unique($diagnostics, SORT_REGULAR)));
    }

    /**
     * Unknown kinds are unbounded; known media a provider cannot take at all
     * is `media_unsupported`. Checked before projection, so before any HTTP.
     *
     * @param  list<MediaPart>  $parts
     */
    public static function assertSupported(array $parts, string $provider): void
    {
        $unsupported = self::UNSUPPORTED[strtolower($provider)] ?? [];
        foreach ($parts as $part) {
            if (! in_array($part->kind, self::KINDS, true) || ! in_array($part->transport, self::TRANSPORTS, true)) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            if (in_array($part->kind, $unsupported, true)) {
                throw RunNotPermitted::callBudget('media_unsupported');
            }
        }
    }

    /**
     * Present-but-invalid keys refuse rather than being ignored: a typo in a
     * bound is reported on the first call, never silently read as "unset".
     *
     * @param  array<string, mixed>  $price
     * @return array<string, mixed>
     */
    private static function config(array $price): array
    {
        $config = [];
        foreach (self::INT_KEYS as $key) {
            $config[$key] = array_key_exists($key, $price) ? self::configInt($price[$key]) : null;
        }
        foreach (self::USD_KEYS as $key) {
            $value = $price[$key] ?? null;
            if (array_key_exists($key, $price) && ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0)) {
                throw RunNotPermitted::callBudget('budget_input_unbounded');
            }
            $config[$key] = array_key_exists($key, $price) ? (float) $value : null;
        }
        $policy = $price['countPolicy'] ?? 'structural';
        if (! in_array($policy, ['structural', 'provider'], true)) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        $config['countPolicy'] = $policy;
        $margin = $price['countMargin'] ?? self::DEFAULT_COUNT_MARGIN;
        if ((! is_int($margin) && ! is_float($margin)) || ! is_finite((float) $margin) || $margin < 0) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }
        $config['countMargin'] = (float) $margin;

        return $config;
    }

    private static function configInt(mixed $value): int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 1 && $value <= self::MAX_TOKENS) {
            return (int) $value;
        }
        if (! is_int($value) || $value < 1 || $value > self::MAX_TOKENS) {
            throw RunNotPermitted::callBudget('budget_input_unbounded');
        }

        return $value;
    }

    /** A reported page or second count: finite and positive, rounded UP, saturated. */
    private static function positiveUnits(int|float $value): ?int
    {
        if (! is_finite((float) $value) || $value <= 0) {
            return null;
        }
        $units = ceil((float) $value);

        return $units >= self::MAX_TOKENS ? self::MAX_TOKENS : (int) $units;
    }

    /** A count for a request holding a part is never zero: zero is a broken counter, not a free part. */
    private static function count(mixed $value): ?int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 1 && $value <= self::MAX_TOKENS) {
            return (int) $value;
        }

        return is_int($value) && $value >= 1 && $value <= self::MAX_TOKENS ? $value : null;
    }

    private static function multiply(int $units, int $perUnit): int
    {
        if ($units === 0 || $perUnit === 0) {
            return 0;
        }

        return $units > intdiv(self::MAX_TOKENS, $perUnit) ? self::MAX_TOKENS : $units * $perUnit;
    }

    private static function add(int $left, int $right): int
    {
        return $left + $right > self::MAX_TOKENS ? self::MAX_TOKENS : $left + $right;
    }
}
