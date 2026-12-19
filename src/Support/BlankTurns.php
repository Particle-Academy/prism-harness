<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use InvalidArgumentException;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Throwable;
use WeakMap;

/**
 * A blank end_turn (G-391.3): a model step that ended cleanly with nothing in
 * it. No text a person can see, no tool call, no document. Before this, the
 * run completed as `stop` with an empty answer, recorded as success.
 *
 * One instance per run. It decides, after every model step, whether the step
 * was blank and whether the run may ask again; it keeps which messages it
 * authored or flagged, so the thread stores them as the harness's, never as
 * the person's words; and it reports how the run ended.
 *
 * THE COUNT IS BOUNDED, AND EVERY ATTEMPT IS A REAL STEP. A model (or a prompt
 * written to make it) that always answers blank must not spin: a continuation
 * is only taken while the run's own step budget has room, it goes through the
 * same gates as any step (cancel, time, cost), and the mode's limit is at most
 * {@see self::MAX}. A run that runs out ends EMPTY: visible, never success.
 *
 * THE CONTINUATION TEXT IS A CONSTANT FROM CONFIG. It is never built from model
 * output, tool output or the person's input, so it cannot carry an injection.
 */
final class BlankTurns
{
    /** Why a continuation was sent; stored on its row and on the event. */
    public const REASON = 'blank_end_turn';

    /** Anthropic's documented last-resort continuation. */
    public const DEFAULT_TEXT = 'Please continue.';

    public const DEFAULT_LIMIT = 1;

    /** The hard ceiling: no mode, and no run, may ask for more. */
    public const MAX = 3;

    /**
     * The codepoints that do not make text visible, and only these: ASCII
     * whitespace (U+0009..U+000D, U+0020), NO-BREAK SPACE, ZERO WIDTH SPACE,
     * ZERO WIDTH NON-JOINER, ZERO WIDTH JOINER, WORD JOINER and the BOM.
     *
     * Spelled out, and spelled identically in all three harnesses, never a
     * language's own trim() (the G-36 lesson): each trim() strips a different
     * set, so three ports would disagree on what "blank" is. Anything not
     * listed here, U+3000 or U+180E say, is content.
     *
     * @var list<int>
     */
    public const INVISIBLE = [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0x200B, 0x200C, 0x200D, 0x2060, 0xFEFF];

    /**
     * What a blank turn is SENT as (G-391.3 projection, measured 2026-12-16):
     * one assistant turn holding this text and nothing else. A constant; it
     * is never stored (the row keeps the turn as it was, flagged).
     *
     * Why: dropping the blank turn puts the continuation straight after the
     * tool results (the documented cause); keeping it empty is the same thing
     * on the wire, because an empty assistant turn is dropped there. A
     * placeholder was accepted on every cell measured, kept the cache, and
     * holds the continuation clear of the results on every provider.
     */
    public const PLACEHOLDER = '(no reply)';

    /** Row keys, beside (never inside) the message the mapper stores. */
    public const ROW_BLANK = 'harness_blank';

    public const ROW_ORIGIN = 'harness_origin';

    public const ROW_REASON = 'harness_reason';

    /** Continuations taken so far. */
    private int $used = 0;

    /** The last step was blank and the run took no continuation after it. */
    private bool $empty = false;

    /** @var list<array{AssistantMessage, UserMessage}> */
    private array $continued = [];

    /** @var WeakMap<Message, array<string, mixed>> what each flagged message's row carries */
    private WeakMap $rows;

    /** @var WeakMap<AssistantMessage, AssistantMessage> each placeholder sent, to the blank turn it stands for */
    private WeakMap $projected;

    /**
     * @param  int  $limit  continuations this run may take: 0..{@see self::MAX}
     * @param  string  $text  the continuation's text, from config only
     * @param  (Closure(int, int): void)|null  $onContinue  told (attempt, limit) before each continuation is sent
     */
    public function __construct(
        public readonly int $limit = self::DEFAULT_LIMIT,
        public readonly string $text = self::DEFAULT_TEXT,
        private readonly ?Closure $onContinue = null,
    ) {
        if ($limit < 0 || $limit > self::MAX) {
            throw new InvalidArgumentException(sprintf('blank_continuations must be a whole number from 0 to %d.', self::MAX));
        }
        if (self::visiblyEmpty($text)) {
            throw new InvalidArgumentException('continuation_text must hold visible text.');
        }
        $this->rows = new WeakMap;
        $this->projected = new WeakMap;
    }

    /** No continuation, nothing flagged: a caller that did not opt in. */
    public static function off(): self
    {
        return new self(0);
    }

    /**
     * The last assistant message of `$messages`, or null.
     *
     * @param  iterable<Message>  $messages
     */
    public static function lastAssistant(iterable $messages): ?AssistantMessage
    {
        $last = null;
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                $last = $message;
            }
        }

        return $last;
    }

    /**
     * The messages the next request carries: the conversation so far with the
     * blank turn SENT as {@see self::PLACEHOLDER}, then the continuation. THE
     * PROJECTION POINT for a live run; {@see self::placeholderPayload()} is
     * the same projection for a replay, so both send the same bytes.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     *
     * @throws \LogicException when the request would still carry harness text after tool results
     */
    public function continueWith(array $messages, UserMessage $continuation): array
    {
        $blank = null;
        foreach ($this->continued as [$assistant, $next]) {
            if ($next === $continuation) {
                $blank = $assistant;
            }
        }
        $placeholder = self::placeholder();
        $out = [];
        $placed = false;
        foreach ($messages as $message) {
            if ($blank !== null && $message === $blank) {
                $out[] = $placeholder;
                $placed = true;

                continue;
            }
            $out[] = $message;
        }
        if (! $placed) {
            // The step left no assistant message in the list: the placeholder
            // still stands between whatever came before and the continuation.
            $out[] = $placeholder;
        }
        if ($blank !== null) {
            $this->projected[$placeholder] = $blank;
        }
        $out[] = $continuation;
        $this->assertNoTextAfterToolResults($out);

        return $out;
    }

    /**
     * The messages as they are STORED: each placeholder this run sent is the
     * blank turn it stood for, so the thread keeps what the model returned.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public function stored(array $messages): array
    {
        return array_map(fn (Message $message): Message => $message instanceof AssistantMessage
            ? ($this->projected[$message] ?? $message) : $message, $messages);
    }

    /** A fresh placeholder turn: the projection of one blank turn. */
    public static function placeholder(): AssistantMessage
    {
        return new AssistantMessage(self::PLACEHOLDER);
    }

    /**
     * Whether a stored row is a blank turn the runtime flagged: only a row
     * the runtime wrote is read (a host row's marks are read as absent
     * before this is asked).
     *
     * @param  array<array-key, mixed>  $payload  an honoured payload
     */
    public static function isFlaggedBlank(string $type, array $payload): bool
    {
        return $type === MessageMapper::TYPE_ASSISTANT && ($payload[self::ROW_BLANK] ?? null) === true;
    }

    /**
     * The (blank assistant, continuation) pairs this run sent, in order: what
     * a structured turn's transcript puts between its steps.
     *
     * @return list<array{AssistantMessage, UserMessage}>
     */
    public function continued(): array
    {
        return $this->continued;
    }

    /**
     * The mode's limit, lowered (never raised) by what the run asked for.
     *
     * @throws InvalidArgumentException when the run asks for more than the mode allows
     */
    public static function limitFor(int $mode, ?int $requested): int
    {
        if ($requested === null) {
            return $mode;
        }
        if ($requested > $mode) {
            throw new InvalidArgumentException(sprintf(
                'A run may lower blank_continuations, never raise it: it asked for %d and its mode allows %d.', $requested, $mode));
        }

        return $requested;
    }

    /** Whether `$text` holds nothing but codepoints of {@see self::INVISIBLE}. Text that is not UTF-8 is not empty. */
    public static function visiblyEmpty(string $text): bool
    {
        if ($text === '') {
            return true;
        }
        // Built from INVISIBLE, so the set is spelled once. With /u, text
        // that is not UTF-8 fails to match (false), so it is read as content.
        static $pattern = null;
        $pattern ??= '/\A['.implode('', array_map(static fn (int $codepoint): string => sprintf('\x{%04X}', $codepoint), self::INVISIBLE)).']*\z/u';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * Whether a step was blank: it ended cleanly (core's Stop, which is
     * Anthropic's `end_turn`), with no client or server tool call, no
     * visible text and, when a document was asked for, no document. A step
     * holding only thinking is blank. A length stop, a refusal and a pause
     * never are: each is reported as what it is.
     *
     * @param  array<array-key, mixed>  $toolCalls
     * @param  array<string, mixed>  $additionalContent
     * @param  array<array-key, mixed>|null  $structured  null: no document was asked for
     */
    public static function isBlank(FinishReason $finish, string $text, array $toolCalls, array $additionalContent = [], ?array $structured = null): bool
    {
        if ($finish !== FinishReason::Stop || $toolCalls !== []) {
            return false;
        }
        if (($additionalContent['provider_tool_calls'] ?? []) !== [] || ($additionalContent['provider_tool_results'] ?? []) !== []) {
            return false;
        }
        if ($structured !== null && $structured !== []) {
            return false;
        }

        return self::visiblyEmpty($text);
    }

    /**
     * After a model step: the continuation to send next, or null.
     *
     * A blank step's assistant message is flagged (it is KEPT, for audit).
     * Then the run continues only while it has a continuation left, a step
     * left in its budget, and no cancel waiting (G-285: a cancel wins, and
     * the run's end reads it). Otherwise the run ends empty.
     */
    public function after(bool $blank, ?AssistantMessage $assistant, RunContext $run): ?UserMessage
    {
        $this->empty = false;
        if (! $blank) {
            return null;
        }
        if ($assistant !== null) {
            $this->rows[$assistant] = [self::ROW_BLANK => true];
        }
        if ($run->ledger->cancelRequested()
            || $this->used >= $this->limit
            || $run->ledger->steps() >= $run->budget->maxSteps) {
            $this->empty = true;

            return null;
        }
        $this->used++;
        if ($this->onContinue !== null) {
            // Observation only: a listener that throws cannot stop the run.
            try {
                ($this->onContinue)($this->used, $this->limit);
            } catch (Throwable $failure) {
                report($failure);
            }
        }
        $continuation = new UserMessage($this->text);
        $this->rows[$continuation] = [self::ROW_ORIGIN => 'harness', self::ROW_REASON => self::REASON];
        if ($assistant !== null) {
            $this->continued[] = [$assistant, $continuation];
        }

        return $continuation;
    }

    /**
     * Flag the final assistant message of a run that ended empty (the
     * response rebuilds it).
     *
     * @param  iterable<Message>  $messages
     */
    public function flagFinal(iterable $messages): void
    {
        if (! $this->empty) {
            return;
        }
        $last = self::lastAssistant($messages);
        if ($last !== null) {
            $this->rows[$last] = [self::ROW_BLANK => true];
        }
    }

    /**
     * What `$message`'s row carries beside the message, or null.
     *
     * @return array<string, mixed>|null
     */
    public function rowFor(Message $message): ?array
    {
        return $this->rows[$message] ?? null;
    }

    /** Whether the harness authored `$message` (a continuation). */
    public function authored(Message $message): bool
    {
        return ($this->rows[$message][self::ROW_ORIGIN] ?? null) === 'harness';
    }

    public function used(): int
    {
        return $this->used;
    }

    public function empty(): bool
    {
        return $this->empty;
    }

    /**
     * THE PREVENTION GUARD: no harness-authored text after tool results.
     *
     * Anthropic documents text placed right after `tool_result` blocks as the
     * first cause of a blank end_turn, and a provider merges consecutive user
     * turns into one, so a harness user message that follows a tool result,
     * with nothing in between that reaches the wire, IS that shape. An
     * assistant message with nothing to replay is dropped on the wire
     * ({@see self::emptyOnWire()}), so it is skipped here.
     *
     * A person's own message after tool results is real user content (G-391.4)
     * and is the one exception: only messages this run authored are checked.
     *
     * @param  list<Message>  $messages  what the request will carry, in order
     *
     * @throws \LogicException naming the position, when the harness would send that shape
     */
    public function assertNoTextAfterToolResults(array $messages): void
    {
        $previous = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && self::emptyOnWire($message)) {
                continue;
            }
            if ($previous instanceof ToolResultMessage && $message instanceof UserMessage && $this->authored($message)) {
                throw new \LogicException(sprintf(
                    'The harness would send its own text after tool results (message %d): the documented cause of a blank end_turn.', $index));
            }
            $previous = $message;
        }
    }

    /**
     * Whether an assistant message carries nothing a provider replays, so its
     * map drops it: no text, no tool call, and no thinking or other content
     * block. Core's Anthropic map drops exactly these.
     */
    public static function emptyOnWire(AssistantMessage $message): bool
    {
        if ($message->content !== '' || $message->toolCalls !== []) {
            return false;
        }
        $extra = $message->additionalContent;
        foreach (['content_blocks', 'thinking_blocks', 'citations', 'provider_tool_calls', 'provider_tool_results'] as $key) {
            if (is_array($extra[$key] ?? null) && $extra[$key] !== []) {
                return false;
            }
        }

        return ! (isset($extra['thinking'], $extra['thinking_signature']));
    }
}
