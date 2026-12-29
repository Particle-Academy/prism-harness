<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use PHPUnit\Framework\Assert;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;

/** What a write of the application came to when it repeats a call id the thread already holds. */
final class RefusedCopy
{
    /** The code the write was refused with, or null when it was stored. A refused write stores nothing. */
    public static function code(Thread $thread, Closure $write): ?string
    {
        $before = $thread->storedMessages()->count();
        try {
            $write();
        } catch (HasErrorCode $refused) {
            Assert::assertSame($before, $thread->storedMessages()->count(), 'A refused write stored a row.');

            return $refused->code();
        }

        return null;
    }
}
