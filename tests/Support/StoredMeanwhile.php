<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * Do `$store` once, as another process would, right before the thread is
 * locked by the function of the harness named `$in`. The answer says whether
 * that moment came.
 *
 * @return Closure(): bool
 */
function storedMeanwhile(string $in, Closure $store): Closure
{
    $done = false;
    DB::connection()->beforeStartingTransaction(static function () use (&$done, $in, $store): void {
        if (! $done && in_array($in, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            $done = true;
            $store();
        }
    });

    return static function () use (&$done): bool {
        return $done;
    };
}
