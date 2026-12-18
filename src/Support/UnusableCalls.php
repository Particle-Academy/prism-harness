<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Support\ReplayableMessages;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use WeakMap;

/**
 * Which calls of a run are the model's calls with arguments core refused,
 * after core has sent them back without them.
 *
 * Once a result answers such a call, core replaces it with a copy holding no
 * arguments ({@see ReplayableMessages}), and the copy carries nothing that
 * says what it replaced: it reads exactly like a call made with none. The
 * harness reads both lists where core hands it both (the request's own
 * messages beside the ones it sends, a step's calls beside its messages) and
 * keeps each such copy here, so every later reader can tell the call is the
 * unusable one: its provider item is paired with it, and it is stored as
 * core stores a malformed call. A call made with no arguments is never in
 * here, so an unusable item is never paired with it.
 *
 * @internal
 */
final class UnusableCalls
{
    /** @var WeakMap<ToolCall, true>|null */
    private static ?WeakMap $copies = null;

    /** Whether core refuses `$call`'s arguments, or `$call` is core's copy of such a call. */
    public static function unusable(ToolCall $call): bool
    {
        return $call->hasMalformedArguments()
            || ($call->toArray()['arguments_malformed'] ?? null) === true
            || self::$copies?->offsetExists($call) === true;
    }

    /**
     * The messages `$request` sends, as core replays them, each call core
     * stripped of its unusable arguments kept as such.
     *
     * @return Message[]
     */
    public static function messages(TextRequest|StructuredRequest $request): array
    {
        $class = $request::class;
        /** @var array<int, Message> $own */
        $own = Closure::bind(static fn (TextRequest|StructuredRequest $request): array => $request->messages, null, $class)($request);
        $sent = $request->messages();
        foreach ($sent as $at => $message) {
            $before = $own[$at] ?? null;
            if ($message instanceof AssistantMessage && $before instanceof AssistantMessage && $before !== $message) {
                self::keep(array_values($before->toolCalls), $message);
            }
        }

        return $sent;
    }

    /**
     * Keeps each call of `$message` that is core's copy of the call at its
     * place in `$calls`, the same list as the model made it.
     *
     * @param  list<ToolCall>  $calls
     */
    public static function keep(array $calls, AssistantMessage $message): void
    {
        $copies = array_values($message->toolCalls);
        if (count($copies) !== count($calls)) {
            return;
        }
        foreach ($calls as $k => $call) {
            $copy = $copies[$k];
            if ($copy !== $call && $call->hasMalformedArguments() && ! $copy->hasMalformedArguments()
                && $copy->id === $call->id && $copy->name === $call->name && $copy->resultId === $call->resultId
                && $copy->arguments === []) {
                /** @var WeakMap<ToolCall, true> $map */
                $map = self::$copies ?? new WeakMap;
                $map[$copy] = true;
                self::$copies = $map;
            }
        }
    }

    /**
     * Keeps core's copies in a step's messages: the last assistant message
     * with calls is the step's own, its calls the step's calls.
     *
     * @param  list<ToolCall>  $calls  the step's calls as the model made them
     * @param  array<array-key, Message>  $messages
     */
    public static function keepStep(array $calls, array $messages): void
    {
        if ($calls === []) {
            return;
        }
        foreach (array_reverse($messages) as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                self::keep($calls, $message);

                return;
            }
        }
    }
}
