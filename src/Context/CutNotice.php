<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\Tools\ContextRecallTool;
use Prism\Prism\Tool;

/**
 * What the model is told when compaction cut its history.
 *
 * A strategy that evicts messages leaves nothing in view to say it did, so a
 * model asked about "the first message" quotes the oldest one it can see.
 * Whenever a compaction evicted anything, the harness adds this fixed text as
 * one more system prompt, after the run's own. It is decided by the outcome
 * (what was evicted), never by the strategy's class, so an application's
 * strategy, or one wrapping a built-in strategy, gets it too.
 *
 * WHY A SYSTEM PROMPT. It is never a message in the conversation: never
 * stored, never user-role, and it cannot come between a tool call and its
 * result. Providers put system prompts before the conversation, so the
 * notice sits directly before the first message kept, which is where the cut
 * is. It is appended AFTER the run's own system prompts, with fixed text, so
 * everything before it (the tools and the run's own system prompt, and any
 * cache mark on them) is sent byte for byte as without a cut.
 *
 * It names no counts and quotes nothing that was evicted.
 */
final class CutNotice
{
    public const WITH_RECALL = 'Earlier messages in this conversation are out of view. Use recall_context to look them up rather than relying on what remains in view.';

    public const WITHOUT_RECALL = 'Earlier messages in this conversation are out of view and are not available.';

    /** The name of the tool the notice points to, when it is offered. */
    public const RECALL_TOOL = 'recall_context';

    /**
     * The notice for a request offering these tools.
     *
     * The recall wording only when the `recall_context` offered IS the
     * harness's own recall tool (built by {@see ContextRecallTool} for the
     * bound {@see ContextRecall}, or a runtime wrapper around it): a host
     * tool that merely has the name, or shadows the harness's, is never
     * endorsed by harness-authored text.
     *
     * @param  array<array-key, Tool>  $tools
     */
    public static function for(array $tools): string
    {
        foreach ($tools as $tool) {
            if ($tool->name() === self::RECALL_TOOL && ContextRecallTool::isOwn($tool)) {
                return self::WITH_RECALL;
            }
        }

        return self::WITHOUT_RECALL;
    }

    /**
     * Whether the operator left the notice on (`prism-harness.context.cut_notice`,
     * on by default). Only a value that reads as false turns it off: an unset
     * key (a config published before it existed) leaves it on.
     */
    public static function enabled(): bool
    {
        return ! self::readsAsFalse(config('prism-harness.context.cut_notice'));
    }

    /**
     * The values PHP's boolean filter reads as false: `false`, zero, and the
     * strings "0", "false", "off", "no" and "" (trimmed, any case). Anything
     * else, including null, leaves the notice on.
     */
    private static function readsAsFalse(mixed $value): bool
    {
        if ($value === false) {
            return true;
        }

        if (is_int($value) || is_float($value)) {
            return $value == 0;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['0', 'false', 'off', 'no', ''], true);
        }

        return false;
    }
}
