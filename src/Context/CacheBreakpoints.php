<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use BackedEnum;
use Prism\Harness\Exceptions\CachePolicyWidened;
use Prism\Prism\Contracts\DeclaresCacheStability;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\CacheHints;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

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
        // As core reads them: any value of the tool-result option, and any
        // value of the automatic mark that is not null, in whatever form.
        $marks = [];
        if (($options['tool_result_cache_type'] ?? null) !== null) {
            $marks[] = ['at' => 'messages', 'ttl' => '5m'];
        }
        $automatic = self::markControl($options['cache_control'] ?? null);
        if ($automatic !== null) {
            $marks[] = ['at' => 'auto', 'ttl' => self::ttl($automatic['ttl'] ?? null)];
        }

        return $marks;
    }

    /**
     * A sensitive mode's context and conversation never sit before a cache
     * mark. The harness places none after the mode prompt (its conversation
     * mark is off), so a host's mark after it would cache them: refused.
     *
     * Decided by the marks the request would carry, whatever the provider is
     * called: a provider registered under another name may send them as
     * Anthropic does, and refusing a mark a provider would ignore costs
     * nothing. `$provider` is kept for callers and does not decide.
     *
     * @param  list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>  $hostMarks
     *
     * @throws CachePolicyWidened
     */
    public static function refuseSensitive(string $provider, bool $sensitive, array $hostMarks): void
    {
        if (! $sensitive) {
            return;
        }
        foreach ($hostMarks as $mark) {
            if ($mark['at'] !== 'tools') {
                throw CachePolicyWidened::sensitiveContext();
            }
        }
    }

    /**
     * The cache marks core's Anthropic map (Prism core 0.157) puts in the body
     * it sends for this request, read from the request objects without
     * projecting it. Every source core maps, in render order:
     *
     *  - provider tools, whose options are spread onto `tools[i]`, then tools,
     *    by `cacheType`;
     *  - system prompts, by `cacheType`, and the breakpoint core derives from a
     *    system prompt's stability hint;
     *  - each message's own `cacheType`, on its final block that can carry one;
     *    never a mark already on a replayed block, which core removes before
     *    it maps the turn, and never a mark in tool output, which core removes
     *    from every `*_tool_result` block and tool result;
     *  - the breakpoint derived from the messages' stability hints, beside the
     *    caller's marks unless its own block is already marked;
     *  - `tool_result_cache_type` on the last tool result, replacing a derived
     *    mark on the same block;
     *  - the top-level automatic `cache_control`.
     *
     * Then core's breakpoint budget, applied the way core applies it: the
     * automatic mark gives way first, then derived marks, latest first. Marks
     * the caller set explicitly are never dropped, so a list longer than
     * {@see self::LIMIT} here is a request core would refuse.
     *
     * Only structural positions count, as in core: `tools[i]`, `system[i]`,
     * `messages[i].content[j]` and the top level. A `cache_control` inside
     * data (tool input, tool output) is not a mark.
     *
     * @return list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>
     */
    public static function hostMarks(TextRequest|StructuredRequest $request): array
    {
        $marks = [];
        $tool = 0;
        foreach ($request->providerTools() as $providerTool) {
            $control = self::markControl($providerTool->options['cache_control'] ?? null);
            if ($control !== null) {
                $marks[] = ['at' => 'tools', 'path' => 'tools.'.$tool, 'kind' => 'explicit', 'control' => $control];
            }
            $tool++;
        }
        foreach ($request->tools() as $each) {
            $control = self::ownControl($each->providerOptions('cacheType'), $each->providerOptions('cacheTtl'));
            if ($control !== null) {
                $marks[] = ['at' => 'tools', 'path' => 'tools.'.$tool, 'kind' => 'explicit', 'control' => $control];
            }
            $tool++;
        }
        array_push($marks, ...self::systemMarks($request->systemPrompts()));
        array_push($marks, ...self::messageMarks($request));
        $automatic = self::markControl($request->providerOptions('cache_control'));
        if ($automatic !== null) {
            $marks[] = ['at' => 'auto', 'path' => 'cache_control', 'kind' => 'automatic', 'control' => $automatic];
        }

        return array_map(static fn (array $mark): array => [
            'at' => $mark['at'],
            'ttl' => self::ttl($mark['control']['ttl'] ?? null),
        ], self::budgeted($marks, self::lastBlockPath($request)));
    }

    /**
     * @param  array<int, SystemMessage>  $prompts
     * @return list<array{at: 'messages', path: string, kind: string, control: array<mixed>}>
     */
    private static function systemMarks(array $prompts): array
    {
        $prompts = array_values($prompts);
        $marks = [];
        $breakpoint = null;
        foreach ($prompts as $index => $prompt) {
            $control = self::ownControl($prompt->providerOptions('cacheType'), $prompt->providerOptions('cacheTtl'));
            if ($control !== null) {
                $marks[$index] = ['at' => 'messages', 'path' => 'system.'.$index, 'kind' => 'explicit', 'control' => $control];
            }
        }
        foreach ($prompts as $index => $prompt) {
            if ($prompt->cacheStability() === CacheStability::Volatile) {
                break;
            }
            if ($prompt->cacheStability() === CacheStability::Stable) {
                $breakpoint = $index;
            }
        }
        if ($breakpoint !== null && ! isset($marks[$breakpoint])) {
            $marks[$breakpoint] = ['at' => 'messages', 'path' => 'system.'.$breakpoint, 'kind' => 'derived', 'control' => self::hintControl($prompts[$breakpoint]->cacheTtl())];
        }
        ksort($marks);

        return array_values($marks);
    }

    /**
     * Each message's blocks as core maps them, with the marks they carry.
     *
     * @return list<array{at: 'messages'|'last', path: string, kind: string, control: array<mixed>}>
     */
    private static function messageMarks(TextRequest|StructuredRequest $request): array
    {
        $messages = array_values($request->messages());
        // Per message: the block types core maps, and the mark on each block.
        $blocks = [];
        $controls = [];
        foreach ($messages as $index => $message) {
            [$blocks[$index], $controls[$index]] = self::mapped($message);
        }

        // The stability hint: the last Stable message before the first
        // Volatile one, never a conversation system message, never an empty
        // turn, and not when its own block already carries a mark.
        $breakpoint = null;
        foreach ($messages as $index => $message) {
            if (! $message instanceof DeclaresCacheStability) {
                continue;
            }
            if ($message->cacheStability() === CacheStability::Volatile) {
                break;
            }
            if ($message->cacheStability() === CacheStability::Stable && ! $message instanceof SystemMessage && $blocks[$index] !== []) {
                $breakpoint = $index;
            }
        }
        $derived = null;
        if ($breakpoint !== null && $controls[$breakpoint] === []) {
            $block = self::lastCacheable($blocks[$breakpoint]);
            if ($block !== null) {
                $hinted = $messages[$breakpoint];
                $controls[$breakpoint][$block] = $hinted instanceof DeclaresCacheStability ? self::hintControl($hinted->cacheTtl()) : ['type' => 'ephemeral'];
                $derived = [$breakpoint, $block];
            }
        }

        // An assistant turn with nothing to replay is left out.
        $kept = [];
        foreach ($messages as $index => $message) {
            if (! ($message instanceof AssistantMessage && $blocks[$index] === [])) {
                $kept[] = $index;
            }
        }

        $option = $request->providerOptions('tool_result_cache_type');
        if ($option !== null) {
            foreach (array_reverse($kept) as $index) {
                if ($messages[$index] instanceof ToolResultMessage && $blocks[$index] !== []) {
                    $block = count($blocks[$index]) - 1;
                    $controls[$index][$block] = ['type' => $option];
                    if ($derived === [$index, $block]) {
                        $derived = null;
                    }
                    break;
                }
            }
        }

        $marks = [];
        $lastKept = count($kept) - 1;
        foreach ($kept as $position => $index) {
            ksort($controls[$index]);
            foreach ($controls[$index] as $block => $control) {
                if (! is_array($control)) {
                    continue;
                }
                $marks[] = [
                    'at' => $position === $lastKept ? 'last' : 'messages',
                    'path' => 'messages.'.$position.'.content.'.$block,
                    'kind' => $derived === [$index, $block] ? 'derived' : 'explicit',
                    'control' => $control,
                ];
            }
        }

        return $marks;
    }

    /**
     * One message as core maps it: its block types, and the `cache_control`
     * (any non-null value) on each block that has one.
     *
     * @return array{0: list<mixed>, 1: array<int, mixed>}
     */
    private static function mapped(Message $message): array
    {
        if ($message instanceof UserMessage) {
            $types = ['text', ...array_fill(0, count($message->images()) + count($message->documents()), 'media')];

            return [$types, self::withOwn($types, [], $message)];
        }
        if ($message instanceof ToolResultMessage) {
            $types = array_fill(0, count($message->toolResults), 'tool_result');
            $controls = [];
            $own = self::ownControl($message->providerOptions('cacheType'), $message->providerOptions('cacheTtl'));
            if ($own !== null && $types !== []) {
                $controls[count($types) - 1] = $own;
            }

            return [$types, $controls];
        }
        if (! $message instanceof AssistantMessage) {
            // A conversation system message never carries a mark.
            return [['text'], []];
        }

        $extra = $message->additionalContent;
        if (is_array($extra['content_blocks'] ?? null)) {
            $replayed = ContentBlocks::forReplay($extra['content_blocks']);
        } else {
            $replayed = [];
            if (is_array($extra['thinking_blocks'] ?? null)) {
                $replayed = array_values($extra['thinking_blocks']);
            } elseif (isset($extra['thinking'], $extra['thinking_signature'])) {
                $replayed[] = ['type' => 'thinking'];
            }
            if (isset($extra['citations'])) {
                foreach ((array) $extra['citations'] as $_) {
                    $replayed[] = ['type' => 'text'];
                }
            } elseif ($message->content !== '') {
                $replayed[] = ['type' => 'text'];
            }
            foreach (is_array($extra['provider_tool_calls'] ?? null) ? $extra['provider_tool_calls'] : [] as $call) {
                $replayed[] = ['type' => is_array($call) ? ($call['type'] ?? 'server_tool_use') : 'server_tool_use'];
            }
            foreach (is_array($extra['provider_tool_results'] ?? null) ? $extra['provider_tool_results'] : [] as $result) {
                $replayed[] = ['type' => is_array($result) ? ($result['type'] ?? null) : null];
            }
            foreach ($message->toolCalls as $_) {
                $replayed[] = ['type' => 'tool_use'];
            }
        }

        // A replayed block never carries a mark of its own: core removes a
        // block-level mark from every replayed block, and every mark from a
        // `*_tool_result` block, before it maps the turn. Only the message's
        // own cacheType places one.
        $types = [];
        foreach (array_values($replayed) as $block) {
            $types[] = is_array($block) ? ($block['type'] ?? null) : null;
        }

        return [$types, self::withOwn($types, [], $message)];
    }

    /**
     * A message's own `cacheType`, on its final block that can carry one.
     *
     * @param  list<mixed>  $types
     * @param  array<int, mixed>  $controls
     * @return array<int, mixed>
     */
    private static function withOwn(array $types, array $controls, UserMessage|AssistantMessage $message): array
    {
        $own = self::ownControl($message->providerOptions('cacheType'), $message->providerOptions('cacheTtl'));
        $block = $own === null ? null : self::lastCacheable($types);
        if ($block !== null) {
            $controls[$block] = $own;
        }

        return $controls;
    }

    /** @param  list<mixed>  $types */
    private static function lastCacheable(array $types): ?int
    {
        for ($index = count($types) - 1; $index >= 0; $index--) {
            if (! in_array($types[$index], ContentBlocks::UNCACHEABLE_TYPES, true)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The block core's automatic mark would land on: the final message's last
     * block that can carry one. A structured request that core asks to answer
     * through a tool ends in a message core appends, which carries none.
     */
    private static function lastBlockPath(TextRequest|StructuredRequest $request): ?string
    {
        if ($request instanceof StructuredRequest && $request->providerOptions('use_tool_calling') && $request->providerOptions('thinking.enabled') !== false) {
            return 'appended';
        }
        $kept = [];
        foreach (array_values($request->messages()) as $message) {
            $types = self::mapped($message)[0];
            if (! ($message instanceof AssistantMessage && $types === [])) {
                $kept[] = $types;
            }
        }
        if ($kept === []) {
            return null;
        }
        $last = count($kept) - 1;
        $block = self::lastCacheable($kept[$last]);

        return $block === null ? null : 'messages.'.$last.'.content.'.$block;
    }

    /**
     * Core's breakpoint budget over the marks, in render order with the
     * automatic one last: what it would leave in the body.
     *
     * @template T of array{at: 'tools'|'messages'|'last'|'auto', path: string, kind: string, control: array<mixed>}
     *
     * @param  list<T>  $marks
     * @return list<T>
     */
    private static function budgeted(array $marks, ?string $lastBlock): array
    {
        while (true) {
            $victim = self::victim($marks, $lastBlock);
            if ($victim === null) {
                return $marks;
            }
            array_splice($marks, $victim, 1);
        }
    }

    /**
     * @param  list<array{at: 'tools'|'messages'|'last'|'auto', path: string, kind: string, control: array<mixed>}>  $marks
     */
    private static function victim(array $marks, ?string $lastBlock): ?int
    {
        $automatic = null;
        foreach ($marks as $index => $mark) {
            if ($mark['kind'] === 'automatic') {
                $automatic = $index;
            }
        }
        // 1. A mark on the last block whose TTL differs from the automatic one.
        if ($automatic !== null) {
            foreach ($marks as $mark) {
                if ($mark['path'] === $lastBlock && self::rawTtl($mark['control']) !== self::rawTtl($marks[$automatic]['control'])) {
                    return $automatic;
                }
            }
        }
        // 2. A longer TTL may not follow a shorter one.
        $count = count($marks);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (self::rankOf($marks[$i]['control']) !== 1 || self::rankOf($marks[$j]['control']) !== 2) {
                    continue;
                }
                if ($marks[$j]['kind'] !== 'explicit') {
                    return $j;
                }
                if ($marks[$i]['kind'] !== 'explicit') {
                    return $i;
                }

                // Both explicit: core refuses the request.
                return null;
            }
        }
        // 3. At most four.
        if ($count > self::LIMIT) {
            if ($automatic !== null) {
                return $automatic;
            }
            for ($index = $count - 1; $index >= 0; $index--) {
                if ($marks[$index]['kind'] === 'derived') {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * A `cacheType` as core normalises it: any truthy value, with its TTL
     * when one is given.
     *
     * @return array<string, mixed>|null
     */
    private static function ownControl(mixed $type, mixed $ttl): ?array
    {
        if (! $type) {
            return null;
        }
        $value = $type instanceof BackedEnum ? $type->value : $type;

        return $ttl ? ['type' => $value, 'ttl' => $ttl] : ['type' => $value];
    }

    /**
     * The mark core derives from a stability hint: the one-hour entry for a
     * TTL longer than five minutes, the default otherwise.
     *
     * @return array<string, mixed>
     */
    private static function hintControl(?string $ttl): array
    {
        return $ttl !== null && $ttl !== '' && CacheHints::ttlToSeconds($ttl, default: 0) > 300
            ? ['type' => 'ephemeral', 'ttl' => '1h'] : ['type' => 'ephemeral'];
    }

    /** @param  array<mixed>  $control */
    private static function rawTtl(array $control): ?string
    {
        $ttl = $control['ttl'] ?? '5m';

        return is_string($ttl) ? $ttl : null;
    }

    /** @param  array<mixed>  $control */
    private static function rankOf(array $control): ?int
    {
        return match (self::rawTtl($control)) {
            '5m' => 1,
            '1h' => 2,
            default => null,
        };
    }

    /** @return '5m'|'1h' */
    /**
     * A `cache_control` value as a mark's control, or null when there is none.
     * Core sends any value that is not null, so an object (a decoded JSON
     * config, say) is a mark as an array is, read for its TTL, and any other
     * value is a mark with the default TTL: counted, never skipped.
     *
     * @return array<mixed>|null
     */
    private static function markControl(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            $ttl = $value instanceof \stdClass ? ($value->ttl ?? null) : null;

            return $ttl === null ? [] : ['ttl' => $ttl];
        }

        return [];
    }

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
