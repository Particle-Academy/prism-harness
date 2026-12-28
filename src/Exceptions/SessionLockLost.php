<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use RuntimeException;
use Throwable;

final class SessionLockLost extends RuntimeException
{
    private bool $writeRejected = false;

    /** The text can reach a model, so the session's key is not in it. */
    public static function forKey(string $key): self
    {
        return new self('session_lock_lost: the harness run no longer owns the session lock.');
    }

    /** @internal A rejected atomic write must not enter ordinary failure cleanup. */
    public static function afterRejectedWrite(string $key): self
    {
        $failure = self::forKey($key);
        $failure->writeRejected = true;

        return $failure;
    }

    /** @internal The same error, with the one that had ended the run before it as its previous exception. */
    public function after(Throwable $own): self
    {
        $failure = new self($this->message, 0, $own);
        $failure->writeRejected = $this->writeRejected;

        return $failure;
    }

    public function isWriteRejected(): bool
    {
        return $this->writeRejected;
    }
}
