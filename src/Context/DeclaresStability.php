<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use Prism\Prism\Enums\CacheStability;

/**
 * Implemented by a {@see ContextProvider} whose text is the same on every turn
 * AND for every participant of the mode (G-391.2).
 *
 * A Stable provider's text joins system block #1, the cached prefix. A provider
 * that does not implement this is Volatile: its text renders after the
 * conversation history, so a change in it never re-processes the conversation.
 *
 * DECLARE STABLE ONLY FOR SHARED CONTENT. Stable text is part of the prefix
 * every participant of the mode shares, so per-user text there makes the cached
 * prefix per-user. It is never part of the prompt-cache key either way.
 */
interface DeclaresStability
{
    public function stability(): CacheStability;
}
