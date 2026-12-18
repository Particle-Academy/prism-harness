<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use RuntimeException;
use Throwable;

final class SessionLockLost extends RuntimeException
{
    private bool $writeRejected = false;

    public static function forKey(string $key, ?Throwable $previous = null): self
    {
        // No session key in the text (G-387 round 16): it can reach a model.
        return new self('session_lock_lost: the harness run no longer owns the session lock.', 0, $previous);
    }

    /**
     * @internal A rejected atomic write must not enter ordinary failure cleanup.
     *
     * @param  ?Throwable  $previous  the failure a run was ending with when its end was refused
     */
    public static function afterRejectedWrite(string $key, ?Throwable $previous = null): self
    {
        $failure = self::forKey($key, $previous);
        $failure->writeRejected = true;

        return $failure;
    }

    public function isWriteRejected(): bool
    {
        return $this->writeRejected;
    }
}
