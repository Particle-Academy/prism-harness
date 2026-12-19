<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use WeakMap;

/**
 * One cache-mark hook per provider request. A run's generation is sent once
 * per model step, and anything that keeps a request can reach its hook after
 * the request has settled. So each request gets a hook of its own, live only
 * while that request's call is open: an earlier request's hook, called later,
 * tells the host nothing, as in the ports.
 *
 * @internal
 */
final class ProviderDropHooks
{
    /** @var WeakMap<TextPending|StructuredPending, Closure(Closure(): bool): Closure>|null */
    private static ?WeakMap $factories = null;

    /**
     * The hooks for `$generation`'s requests: `$factory` builds one from a
     * test of whether its call is still open.
     *
     * @param  Closure(Closure(): bool): Closure  $factory
     */
    public static function register(TextPending|StructuredPending $generation, Closure $factory): void
    {
        self::$factories ??= new WeakMap;
        self::$factories[$generation] = $factory;
        // A request sent outside an opened call still reports, as before.
        $generation->onCacheMarksDropped($factory(static fn (): bool => true));
    }

    /**
     * Give the request about to be sent a hook of its own. Returns the call
     * that closes it once the request has settled; after that the hook does
     * nothing.
     */
    public static function open(TextPending|StructuredPending $generation): Closure
    {
        $factory = self::$factories[$generation] ?? null;
        if ($factory === null) {
            return static function (): void {};
        }
        $open = true;
        $generation->onCacheMarksDropped($factory(static function () use (&$open): bool {
            return $open;
        }));

        return static function () use (&$open): void {
            $open = false;
        };
    }
}
