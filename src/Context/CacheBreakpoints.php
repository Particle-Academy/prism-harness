<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use BackedEnum;
use Prism\Harness\Exceptions\CachePolicyWidened;
use Prism\Prism\Contracts\DeclaresCacheStability;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

/**
 * Where the harness may put its own cache breakpoints, given the host's
 * (G-391.2). Pure: the same marks in, the same decision out, in all three
 * languages.
 *
 * ANTHROPIC'S RULES, which a request that breaks gets a 400 for:
 *  - at most FOUR breakpoints, the top-level automatic one included;
 *  - a longer TTL never follows a shorter one (render order tools, system,
 *    messages);
 *  - an explicit mark on the LAST block whose TTL differs from the automatic
 *    one is refused.
 *
 * The harness's marks are B1 (system block #1, the policy's TTL) and B2 (the
 * top-level automatic mark, 5m, which moves to the newest message by itself).
 * The host's marks are counted FIRST: when they leave no room, the harness
 * drops its OWN marks, B2 before B1, and says so. It never sends a request it
 * knows would be refused, and never removes a host's mark.
 *
 * Marks are written for `anthropic` only. Every other provider gets none: for
 * OpenAI and Mistral caching is automatic, and a Gemini `cachedContents` per
 * step would bill storage per step.
 */
final class CacheBreakpoints
{
    public const LIMIT = 4;

    /** Providers this harness writes breakpoints for. Exact, lowercase. */
    public const MARK_PROVIDERS = ['anthropic'];

    /**
     * @param  list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>  $host  in render order
     * @return array{system: ?string, conversation: bool, dropped: list<array{mark: 'system'|'conversation', reason: string}>}
     */
    public static function plan(string $provider, CachePolicy $policy, array $host, bool $hasSystemBlock): array
    {
        $dropped = [];
        if (! in_array($provider, self::MARK_PROVIDERS, true)) {
            return ['system' => null, 'conversation' => false, 'dropped' => []];
        }
        $system = $policy->system !== 'off' && $hasSystemBlock ? $policy->system : null;
        $conversation = $policy->conversation === 'on';

        if ($conversation) {
            foreach ($host as $mark) {
                // The host already has the moving mark; a second is a 400.
                if ($mark['at'] === 'auto') {
                    $conversation = false;
                    $dropped[] = ['mark' => 'conversation', 'reason' => 'host_automatic'];
                    break;
                }
                // An explicit mark on the last block with another TTL is a 400.
                if ($mark['at'] === 'last' && $mark['ttl'] !== '5m') {
                    $conversation = false;
                    $dropped[] = ['mark' => 'conversation', 'reason' => 'ttl_order'];
                    break;
                }
            }
        }

        if ($system !== null) {
            foreach ($host as $mark) {
                // Tools render before system: their TTL may not be shorter.
                // Messages render after: theirs may not be longer.
                $before = $mark['at'] === 'tools';
                if (($before && self::rank($mark['ttl']) < self::rank($system))
                    || (! $before && self::rank($mark['ttl']) > self::rank($system))) {
                    $system = null;
                    $dropped[] = ['mark' => 'system', 'reason' => 'ttl_order'];
                    break;
                }
            }
        }

        $own = ($system !== null ? 1 : 0) + ($conversation ? 1 : 0);
        if (count($host) + $own > self::LIMIT && $conversation) {
            $conversation = false;
            $own--;
            $dropped[] = ['mark' => 'conversation', 'reason' => 'budget'];
        }
        if (count($host) + $own > self::LIMIT && $system !== null) {
            $system = null;
            $dropped[] = ['mark' => 'system', 'reason' => 'budget'];
        }

        return ['system' => $system, 'conversation' => $conversation, 'dropped' => $dropped];
    }

    /**
     * The marks a mode's provider options ask for, known before any request
     * exists: `tool_result_cache_type` and the top-level automatic mark.
     *
     * @param  array<string, mixed>  $options
     * @return list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>
     */
    public static function optionMarks(array $options): array
    {
        $marks = [];
        if (self::filled($options['tool_result_cache_type'] ?? null)) {
            $marks[] = ['at' => 'messages', 'ttl' => '5m'];
        }
        $automatic = $options['cache_control'] ?? null;
        if (is_array($automatic) && $automatic !== []) {
            $marks[] = ['at' => 'auto', 'ttl' => self::ttl($automatic['ttl'] ?? null)];
        }

        return $marks;
    }

    /**
     * A sensitive mode's context and conversation never sit before a cache
     * mark. The harness places none after the mode prompt (its conversation
     * mark is off), so a host's mark after it would cache them: refused.
     * Only providers the harness marks.
     *
     * @param  list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>  $hostMarks
     *
     * @throws CachePolicyWidened
     */
    public static function refuseSensitive(string $provider, bool $sensitive, array $hostMarks): void
    {
        if (! $sensitive || ! in_array(strtolower($provider), self::MARK_PROVIDERS, true)) {
            return;
        }
        foreach ($hostMarks as $mark) {
            if ($mark['at'] !== 'tools') {
                throw CachePolicyWidened::sensitiveContext();
            }
        }
    }

    /**
     * The marks a request already carries before the harness adds its own,
     * read from the request objects the way core's Anthropic map reads them:
     * a tool's or message's `cacheType`, the `tool_result_cache_type` and
     * top-level `cache_control` request options, and the one breakpoint core
     * derives from `withCacheHint` when no message carries an explicit mark.
     *
     * @return list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>
     */
    public static function hostMarks(TextRequest|StructuredRequest $request): array
    {
        $marks = [];
        foreach ($request->tools() as $tool) {
            if (self::filled($tool->providerOptions('cacheType'))) {
                $marks[] = ['at' => 'tools', 'ttl' => self::ttl($tool->providerOptions('cacheTtl'))];
            }
        }
        foreach ($request->systemPrompts() as $system) {
            if (self::filled($system->providerOptions('cacheType'))) {
                $marks[] = ['at' => 'messages', 'ttl' => self::ttl($system->providerOptions('cacheTtl'))];
            }
        }
        $messages = array_values($request->messages());
        $explicit = false;
        $last = count($messages) - 1;
        foreach ($messages as $index => $message) {
            if (method_exists($message, 'providerOptions') && self::filled($message->providerOptions('cacheType'))) {
                $explicit = true;
                $marks[] = ['at' => $index === $last ? 'last' : 'messages', 'ttl' => self::ttl($message->providerOptions('cacheTtl'))];
            }
        }
        if (self::filled($request->providerOptions('tool_result_cache_type'))) {
            $explicit = true;
            $marks[] = ['at' => 'messages', 'ttl' => '5m'];
        }
        if (! $explicit) {
            $ttl = null;
            foreach ($messages as $message) {
                if (! $message instanceof DeclaresCacheStability) {
                    continue;
                }
                if ($message->cacheStability() === CacheStability::Volatile) {
                    break;
                }
                if ($message->cacheStability() === CacheStability::Stable) {
                    $ttl = self::ttl($message->cacheTtl());
                }
            }
            if ($ttl !== null) {
                $marks[] = ['at' => 'messages', 'ttl' => $ttl];
            }
        }
        $automatic = $request->providerOptions('cache_control');
        if (is_array($automatic) && $automatic !== []) {
            $marks[] = ['at' => 'auto', 'ttl' => self::ttl($automatic['ttl'] ?? null)];
        }

        return $marks;
    }

    /**
     * The `cache_control` marks in a projected Anthropic body: the check made
     * against the bytes that will actually be sent, so a mark from a source
     * {@see self::hostMarks()} does not know of still counts.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function countIn(array $payload): int
    {
        $count = is_array($payload['cache_control'] ?? null) ? 1 : 0;
        foreach (['tools', 'system'] as $level) {
            foreach (is_array($payload[$level] ?? null) ? $payload[$level] : [] as $block) {
                $count += is_array($block) && isset($block['cache_control']) ? 1 : 0;
            }
        }
        foreach (is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                $count += is_array($block) && isset($block['cache_control']) ? 1 : 0;
            }
        }

        return $count;
    }

    private static function filled(mixed $value): bool
    {
        return $value instanceof BackedEnum || (is_string($value) && $value !== '');
    }

    /** @return '5m'|'1h' */
    private static function ttl(mixed $ttl): string
    {
        // Anything but an explicit 1h is Anthropic's default, 5 minutes.
        return $ttl === '1h' ? '1h' : '5m';
    }

    private static function rank(string $ttl): int
    {
        return $ttl === '1h' ? 2 : 1;
    }
}
