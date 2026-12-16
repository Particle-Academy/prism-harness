<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use Prism\Harness\Exceptions\CachePolicyWidened;

/**
 * How one run's request is laid out for the provider's prompt cache (G-391.2).
 *
 *     [tools, in mode order]
 *     [system #1: mode prompt + skills + Stable context]    <- B1 (policy TTL)
 *     [history ...]
 *     [newest user message]
 *     [volatile context, as a system message]               <- after it
 *     (B2: Anthropic's automatic mark, on the newest block of every step)
 *
 * VOLATILE CONTEXT IS NEVER TRAILING USER TEXT. It is a system message after
 * the newest user message where the provider takes one there (`conversation`),
 * or a separate system block after B1 where it does not yet (`system_block`;
 * Anthropic until core accepts a SystemMessage in `messages`, G-441). After,
 * not before: Anthropic requires a mid-conversation system message to follow a
 * user message and to be last or followed by the assistant.
 *
 * `system_prompt` is the opt-back (mode `context_position`): everything in one
 * system block as before 0.27, and never marked, because it changes.
 *
 * This is the SHAPE all three harnesses produce from the same inputs, byte for
 * byte; {@see self::toArray()} is what the parity corpus compares.
 */
final readonly class PromptLayout
{
    /** Providers whose core maps a SystemMessage inside `messages` in place, in all three cores. */
    public const CONVERSATION_PROVIDERS = ['mistral', 'openai'];

    /** Providers that take a `prompt_cache_key`. */
    public const KEY_PROVIDERS = ['mistral', 'openai'];

    /**
     * @param  list<array{text: string, stable: bool, cacheTtl: ?string}>  $systemBlocks
     * @param  list<string>  $contextMessages
     * @param  list<array{mark: 'system'|'conversation', reason: string}>  $dropped
     */
    public function __construct(
        public CachePolicy $policy,
        public string $contextPosition,
        public array $systemBlocks,
        public array $contextMessages,
        public bool $conversationMark,
        public ?string $promptCacheKey,
        public string $prefixDigest,
        public array $dropped,
    ) {}

    /**
     * @param  list<array{text: string, stable: bool}>  $contexts  in registration order
     * @param  list<string>  $toolNames  in the order they are sent
     * @param  list<array{at: 'tools'|'messages'|'last'|'auto', ttl: '5m'|'1h'}>  $hostMarks
     * @param  'conversation'|'system_prompt'  $position  the mode's context_position
     * @param  bool  $newUserTurn  the request ends with this turn's new user message
     * @param  bool  $sensitive  the mode is sensitive: every context is Volatile whatever it
     *                           declared, and none may sit before a host's cache mark
     *
     * @throws CachePolicyWidened when a sensitive mode's context would sit before a host mark
     */
    public static function build(
        string $provider,
        string $model,
        string $base,
        array $contexts,
        CachePolicy $policy,
        array $toolNames,
        array $hostMarks,
        string $position,
        bool $newUserTurn,
        bool $sensitive = false,
    ): self {
        $provider = strtolower($provider);
        // A sensitive conversation is never cached, however the policy was
        // built (a mode constructed directly skips the declaration check).
        if ($sensitive && $policy->conversation !== 'off') {
            $policy = new CachePolicy($policy->system, 'off', $policy->key);
        }
        $stable = [];
        $volatile = [];
        $all = $base === '' ? [] : [$base];
        foreach ($contexts as $context) {
            if (trim($context['text']) === '') {
                continue;
            }
            $all[] = $context['text'];
            // Stable only by an explicit declaration, and never in a sensitive
            // mode: Stable text joins block #1, under the system mark.
            if ($context['stable'] === true && ! $sensitive) {
                $stable[] = $context['text'];
            } else {
                $volatile[] = $context['text'];
            }
        }
        // A sensitive mode's context and conversation never sit before a cache
        // mark. The harness places none after the mode prompt (its conversation
        // mark is off), so a host's mark after it would cache them: refused.
        if ($sensitive && in_array($provider, CacheBreakpoints::MARK_PROVIDERS, true)) {
            foreach ($hostMarks as $mark) {
                if ($mark['at'] !== 'tools') {
                    throw CachePolicyWidened::sensitiveContext();
                }
            }
        }

        if ($position === 'system_prompt') {
            $text = implode("\n\n", $all);
            $marked = $volatile === [];
            $plan = CacheBreakpoints::plan($provider, $policy, $hostMarks, $text !== '' && $marked);
            $blocks = $text === '' ? [] : [['text' => $text, 'stable' => $marked, 'cacheTtl' => $plan['system']]];

            return new self($policy, 'system_prompt', $blocks, [], $plan['conversation'],
                self::keyFor($provider, $model, $base, $toolNames, $policy), self::digest($provider, $model, $toolNames, $marked ? $text : ''), $plan['dropped']);
        }

        $first = implode("\n\n", [...($base === '' ? [] : [$base]), ...$stable]);
        $placement = in_array($provider, self::CONVERSATION_PROVIDERS, true) && $newUserTurn ? 'conversation' : 'system_block';
        $plan = CacheBreakpoints::plan($provider, $policy, $hostMarks, $first !== '');
        $blocks = $first === '' ? [] : [['text' => $first, 'stable' => true, 'cacheTtl' => $plan['system']]];
        $joined = implode("\n\n", $volatile);
        $messages = [];
        if ($joined !== '') {
            if ($placement === 'conversation') {
                $messages[] = $joined;
            } else {
                $blocks[] = ['text' => $joined, 'stable' => false, 'cacheTtl' => null];
            }
        }

        return new self($policy, $placement, $blocks, $messages, $plan['conversation'],
            self::keyFor($provider, $model, $base, $toolNames, $policy), self::digest($provider, $model, $toolNames, $first), $plan['dropped']);
    }

    /**
     * This layout without one of the harness's own marks, and why. Used when
     * the bytes that would be sent still hold more marks than the provider
     * takes; the host's marks are never the ones removed.
     *
     * @param  'system'|'conversation'  $mark
     */
    public function dropping(string $mark, string $reason): self
    {
        $blocks = $this->systemBlocks;
        if ($mark === 'system' && $blocks !== []) {
            $blocks[0]['cacheTtl'] = null;
        }

        return new self($this->policy, $this->contextPosition, $blocks, $this->contextMessages,
            $mark === 'conversation' ? false : $this->conversationMark, $this->promptCacheKey, $this->prefixDigest,
            [...$this->dropped, ['mark' => $mark, 'reason' => $reason]]);
    }

    public function systemMark(): ?string
    {
        return $this->systemBlocks[0]['cacheTtl'] ?? null;
    }

    /** The text a client that reads one system string sends: every block, joined. */
    public function systemPrompt(): string
    {
        return implode("\n\n", array_column($this->systemBlocks, 'text'));
    }

    /**
     * @return array{cache: array{system: string, conversation: string, key: string}, contextPosition: string, systemBlocks: list<array{text: string, stable: bool, cacheTtl: ?string}>, contextMessages: list<array{role: string, content: string}>, conversationMark: bool, promptCacheKey: ?string, prefixDigest: string, dropped: list<array{mark: string, reason: string}>}
     */
    public function toArray(): array
    {
        return [
            'cache' => $this->policy->toArray(),
            'contextPosition' => $this->contextPosition,
            'systemBlocks' => $this->systemBlocks,
            'contextMessages' => array_map(static fn (string $text): array => ['role' => 'system', 'content' => $text], $this->contextMessages),
            'conversationMark' => $this->conversationMark,
            'promptCacheKey' => $this->promptCacheKey,
            'prefixDigest' => $this->prefixDigest,
            'dropped' => $this->dropped,
        ];
    }

    /**
     * THE PROMPT-CACHE KEY, AND WHY IT IS BUILT FROM SO LITTLE.
     *
     * The key is SENT to the provider (`prompt_cache_key`), which routes and,
     * on OpenAI 5.6+, accounts by it. So it is built only from what every
     * participant of the mode shares: provider, model, the offered tool NAMES
     * in order, and the mode prompt with its skills. Never a session key,
     * participant, actor, agent namespace, thread, tenant or secret, and never
     * Stable context: a host may declare per-user text Stable, and a key over
     * it would be a stable per-user identifier sent with every request.
     *
     * Residuals, accepted: the provider already sees every input in the same
     * request, so the key tells it nothing new; two modes with identical
     * prompts and tools share a key, which is a cache-routing fact inside one
     * org, not an identity; a per-user tool set (an authoriser) partitions keys
     * by permission set, which the provider can already see from the tools.
     *
     * Length-prefixed fields, not JSON, so the three languages hash the same
     * bytes without agreeing on a JSON escaper.
     *
     * @param  list<string>  $toolNames
     */
    public static function keyFor(string $provider, string $model, string $base, array $toolNames, CachePolicy $policy): ?string
    {
        if ($policy->key !== 'auto' || ! in_array($provider, self::KEY_PROVIDERS, true)) {
            return null;
        }

        return 'phk1_'.substr(hash('sha256', self::fields(['prism-harness/prompt-cache-key/v1', $provider, $model, (string) count($toolNames), ...$toolNames, $base])), 0, 32);
    }

    /**
     * The digest of the cached prefix up to B1 (tools and system #1). Local
     * only: never sent, never text.
     *
     * @param  list<string>  $toolNames
     */
    public static function digest(string $provider, string $model, array $toolNames, string $first): string
    {
        return hash('sha256', self::fields(['prism-harness/prompt-prefix/v1', $provider, $model, (string) count($toolNames), ...$toolNames, $first]));
    }

    /** @param list<string> $fields */
    private static function fields(array $fields): string
    {
        $out = '';
        foreach ($fields as $field) {
            $out .= strlen($field).':'.$field;
        }

        return $out;
    }
}
