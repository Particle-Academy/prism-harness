<?php

declare(strict_types=1);

namespace Prism\Harness\Modes;

use Prism\Harness\Context\CachePolicy;
use Prism\Harness\Fallback\FallbackBinding;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Support\BlankTurns;

final readonly class AgentMode
{
    /**
     * Provider tools every run in this mode sends (Anthropic's `web_fetch`,
     * for one), as plain data copied once from the declaration. None unless
     * declared, and the only allow-list a run's narrowing is checked against.
     * See {@see ProviderTools}.
     *
     * @var list<array{type: string, name: ?string, options: array<string, mixed>}>
     */
    public array $providerTools;

    /**
     * @param  list<string>  $tools
     * @param  list<string>  $skills
     * @param  array<string, Subagent>  $subagents  nested agents this mode may call, by name
     * @param  list<string>  $requiresApproval  tools that must not run until a human says so
     * @param  array<string, mixed>  $providerOptions  passed to Prism's withProviderOptions() on every run in this mode
     * @param  ?string  $provider  the provider a run in this mode uses unless the session overrides it
     * @param  ?string  $model  the model, falling back on its own: a mode naming only a model keeps the agent's provider
     * @param  list<string>  $agents  named agents a subagent of this mode may run in; declared here, never inherited
     * @param  array<array-key, mixed>  $providerTools  provider tools every run in this mode sends; checked and copied to plain data here
     */
    public function __construct(
        public string $name,
        public string $systemPrompt,
        public array $tools,
        public array $skills,
        public int $maxSteps,
        public array $subagents = [],
        public array $requiresApproval = [],
        public array $providerOptions = [],
        public ?string $provider = null,
        public ?string $model = null,
        public array $agents = [],
        /** Whether runs in this mode may keep an agent plan (G-360). Off unless set. */
        public bool $plans = false,
        /**
         * The bindings a run in this mode may fall back to, in order, when
         * its provider is unavailable (G-391.6). Empty by default: nothing
         * falls back unless the host lists it here.
         *
         * @var list<FallbackBinding>
         */
        public array $fallback = [],
        /**
         * The longest one model step in this mode may take, in seconds (G-430);
         * null leaves it to the agent or app `step_deadline`. Never longer than
         * the run's remaining `max_seconds`.
         */
        public ?float $stepDeadline = null,
        /**
         * How many times a run in this mode asks again after a blank end_turn
         * (G-391.3): 0 (off) to BlankTurns::MAX. A run may lower it, never raise it.
         */
        public int $blankContinuations = BlankTurns::DEFAULT_LIMIT,
        /** The continuation's text: a constant from config, never built from a turn. */
        public string $continuationText = BlankTurns::DEFAULT_TEXT,
        /** What runs in this mode may cache at the provider (G-391.2). Null is the default policy. */
        public ?CachePolicy $cache = null,
        /** Where Volatile context goes: `conversation` (after the history) or `system_prompt` (the pre-0.27 position). */
        public string $contextPosition = 'conversation',
        /** A sensitive mode defaults conversation caching to off (G-391.2). */
        public bool $sensitive = false,
        /** Each a core `ProviderTool` or `['type' => ..., 'name' => ..., 'options' => [...]]`; copied here. */
        array $providerTools = [],
    ) {
        $this->providerTools = ProviderTools::normalise($name, $providerTools);
    }

    /** The mode's cache policy: as declared, or the default for its sensitivity. */
    public function cachePolicy(): CachePolicy
    {
        return $this->cache ?? CachePolicy::defaults($this->sensitive);
    }

    /**
     * Whether a named tool needs a human before it runs in this mode.
     *
     * Declared PER MODE rather than on the tool, because the same tool is not
     * equally consequential everywhere: `execute_op` against a scratch project
     * is routine and against production is not, and the tool cannot tell which
     * it is in. `'*'` gates every tool the mode offers.
     */
    public function needsApproval(string $tool): bool
    {
        return in_array('*', $this->requiresApproval, true)
            || in_array($tool, $this->requiresApproval, true);
    }
}
