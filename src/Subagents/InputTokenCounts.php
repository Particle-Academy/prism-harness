<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Closure;

/**
 * @internal Per-run cache of host token counts (G-391.1).
 *
 * Scoped to one capped run's price, never global: a count cache keyed by
 * content digest would otherwise tell one tenant whether another had sent
 * identical content. The key holds digests, never content. Only usable
 * counts are kept; a failure is asked again next time.
 */
final class InputTokenCounts
{
    /** @var array<string, mixed> */
    private array $counts = [];

    /** @param Closure(): mixed $count */
    public function remember(string $key, Closure $count): mixed
    {
        if (array_key_exists($key, $this->counts)) {
            return $this->counts[$key];
        }
        $value = $count();
        if (is_int($value) && $value >= 0) {
            $this->counts[$key] = $value;
        }

        return $value;
    }
}
