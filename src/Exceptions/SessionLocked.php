<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;
use RuntimeException;

/**
 * Thrown when another worker holds the session and did not release it in time.
 *
 * Deliberately not a silent pass-through. The lock exists so that two requests
 * resolving the same session cannot both advance a run; running the callback
 * anyway on timeout would defeat the only thing it is for.
 *
 * A tool can meet a held session too. The model then reads this text.
 */
final class SessionLocked extends RuntimeException implements HasMessageForModel
{
    /** @var list<string> the approval ids whose denials were recorded before this was thrown (see Session::streamDecision()) */
    public array $denied = [];

    /** The text can reach a model, so the session's key is not in it. */
    public static function forKey(string $key, int $waitSeconds): self
    {
        return new self(
            "Timed out after {$waitSeconds}s waiting for the harness session lock. "
            .'Another worker is holding it, so nothing was done under the lock.'
        );
    }

    /** @param list<string> $denied */
    public function withDenied(array $denied): self
    {
        if ($denied !== []) {
            $this->denied = $denied;
            $this->message .= ' The denials given were recorded.';
        }

        return $this;
    }
}
