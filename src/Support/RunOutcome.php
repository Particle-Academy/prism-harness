<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Enums\FinishReason;

/**
 * How a run ended, in the fields every harness reports the same way (G-391.3).
 *
 * `stopReason` is the normalised provider truth: `end_turn`, `max_tokens`,
 * `max_turn_requests` or `refusal`; a cancelled run never returns a response
 * (it raises), and a failed run carries none (null, with `isError` true), so
 * a turn that failed never reads `end_turn`.
 *
 * `outcome` says what the host must do with it: `completed`, `empty` (a blank
 * end_turn the bounded continuations did not recover; the person got nothing),
 * `awaiting_approval`, `max_steps`, `max_tokens`, `refusal` or `failed`.
 *
 * Pure: the three harnesses map the same inputs to the same strings.
 */
final class RunOutcome
{
    public const COMPLETED = 'completed';

    public const EMPTY = 'empty';

    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const MAX_STEPS = 'max_steps';

    public const MAX_TOKENS = 'max_tokens';

    public const REFUSAL = 'refusal';

    public const FAILED = 'failed';

    public static function isError(FinishReason $finish): bool
    {
        return in_array($finish, [FinishReason::Error, FinishReason::Unknown], true);
    }

    public static function stopReason(FinishReason $finish, bool $awaitingApproval, bool $empty): ?string
    {
        if ($empty) {
            return 'end_turn';
        }

        return match ($finish) {
            FinishReason::Stop => 'end_turn',
            FinishReason::Length => 'max_tokens',
            FinishReason::Refusal, FinishReason::ContentFilter => 'refusal',
            // Stopped with calls: for a person (the turn ended on them), or on
            // its step limit with work left.
            FinishReason::ToolCalls, FinishReason::Pause => $awaitingApproval ? 'end_turn' : 'max_turn_requests',
            FinishReason::Other, FinishReason::Error, FinishReason::Unknown => null,
        };
    }

    public static function outcome(FinishReason $finish, bool $awaitingApproval, bool $empty): string
    {
        if ($empty) {
            return self::EMPTY;
        }
        if ($awaitingApproval) {
            return self::AWAITING_APPROVAL;
        }

        return match ($finish) {
            FinishReason::Stop, FinishReason::Other => self::COMPLETED,
            FinishReason::Length => self::MAX_TOKENS,
            FinishReason::Refusal, FinishReason::ContentFilter => self::REFUSAL,
            FinishReason::ToolCalls, FinishReason::Pause => self::MAX_STEPS,
            FinishReason::Error, FinishReason::Unknown => self::FAILED,
        };
    }

    /**
     * The legacy finish string (RunFinished::$finishReason, the run row): an
     * empty run reads `empty`, NEVER `stop`, so a host that tests for `stop`
     * does not take a blank answer for success.
     */
    public static function legacyFinish(FinishReason $finish, bool $empty): string
    {
        return $empty ? self::EMPTY : $finish->value;
    }

    /**
     * The provider's own stop reason, read from its raw response, or null.
     * Only a short token is read (letters, digits, `_ . : -`, at most 64):
     * it reaches events and screens, so anything else a provider or a proxy
     * put there (prose, a URL) is not passed on.
     *
     * @param  array<array-key, mixed>|null  $raw
     */
    public static function providerStopReason(?array $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $candidates = [
            $raw['stop_reason'] ?? null,                                  // Anthropic
            $raw['choices'][0]['finish_reason'] ?? null,                  // OpenAI chat, Mistral, OpenRouter
            $raw['candidates'][0]['finishReason'] ?? null,                // Gemini
            $raw['incomplete_details']['reason'] ?? null,                 // OpenAI responses, incomplete
            $raw['status'] ?? null,                                       // OpenAI responses
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }
}
