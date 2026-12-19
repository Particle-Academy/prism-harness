<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use InvalidArgumentException;
use Prism\Harness\Exceptions\CachePolicyWidened;

/**
 * What a run may cache at the provider, as INTENT (G-391.2).
 *
 * The harness says what is stable and for how long; it never asks a host to
 * count Anthropic's four breakpoints or learn which provider takes a key.
 *
 *  - `system`: the stable prefix (tools, mode prompt, skills, Stable context),
 *    `off`, `5m` or `1h`. Marked as breakpoint B1 where the provider takes one.
 *  - `conversation`: `on` or `off`. A moving breakpoint (B2) on the newest
 *    message of every step.
 *  - `key`: `auto` or `off`. A `prompt_cache_key` derived from the stable
 *    prefix ONLY (never a session, user, participant or tenant id). See
 *    {@see PromptLayout::promptCacheKey()} for the threat model.
 *
 * Default `5m` / `on` / `auto`. A mode flagged `sensitive` defaults
 * `conversation` to `off` (the timing-oracle residual: a fast reply tells a
 * prober a conversation prefix was sent before).
 *
 * A run may NARROW the mode's policy and never widen it, the same rule as tools.
 */
final readonly class CachePolicy
{
    public const SYSTEM = ['off', '5m', '1h'];

    public const CONVERSATION = ['off', 'on'];

    public const KEY = ['off', 'auto'];

    public function __construct(
        public string $system = '5m',
        public string $conversation = 'on',
        public string $key = 'auto',
    ) {
        if (! in_array($system, self::SYSTEM, true)
            || ! in_array($conversation, self::CONVERSATION, true)
            || ! in_array($key, self::KEY, true)) {
            throw new InvalidArgumentException('A cache policy is system off|5m|1h, conversation off|on, key off|auto.');
        }
    }

    public static function defaults(bool $sensitive = false): self
    {
        return new self('5m', $sensitive ? 'off' : 'on', 'auto');
    }

    public static function off(): self
    {
        return new self('off', 'off', 'off');
    }

    /**
     * A mode's declared policy over its defaults. Unknown keys and values are
     * refused, never ignored: a typo must not leave caching on.
     *
     * @param  array<array-key, mixed>  $declared
     */
    public static function fromArray(array $declared, bool $sensitive = false): self
    {
        $defaults = self::defaults($sensitive);
        foreach (array_keys($declared) as $key) {
            if (! in_array($key, ['system', 'conversation', 'key'], true)) {
                throw new InvalidArgumentException('A cache policy is system off|5m|1h, conversation off|on, key off|auto.');
            }
        }
        $system = $declared['system'] ?? $defaults->system;
        $conversation = $declared['conversation'] ?? $defaults->conversation;
        $key = $declared['key'] ?? $defaults->key;
        if (! is_string($system) || ! is_string($conversation) || ! is_string($key)) {
            throw new InvalidArgumentException('A cache policy is system off|5m|1h, conversation off|on, key off|auto.');
        }
        // A sensitive conversation is never written to the provider's cache:
        // declaring it on is refused, not quietly honoured.
        if ($sensitive && $conversation !== 'off') {
            throw new InvalidArgumentException('A sensitive mode may not cache its conversation.');
        }

        return new self($system, $conversation, $key);
    }

    /**
     * This policy narrowed by a run's request. Refused when the request is
     * wider on any axis than this policy allows.
     *
     * @throws CachePolicyWidened
     */
    public function narrowedBy(?self $requested): self
    {
        if ($requested === null) {
            return $this;
        }
        if (array_search($requested->system, self::SYSTEM, true) > array_search($this->system, self::SYSTEM, true)
            || array_search($requested->conversation, self::CONVERSATION, true) > array_search($this->conversation, self::CONVERSATION, true)
            || array_search($requested->key, self::KEY, true) > array_search($this->key, self::KEY, true)) {
            throw new CachePolicyWidened;
        }

        return $requested;
    }

    /** @return array{system: string, conversation: string, key: string} */
    public function toArray(): array
    {
        return ['system' => $this->system, 'conversation' => $this->conversation, 'key' => $this->key];
    }
}
