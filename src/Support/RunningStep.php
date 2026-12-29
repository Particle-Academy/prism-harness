<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\StartedToolCalls;
use Prism\Harness\Subagents\ResolutionRecorder;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\ToolCallIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * What a run did since it last stored something. Core hands the results of a
 * turn over when it returns, so they are lost when the run ends with an
 * error; they are stored from here then.
 *
 * Core hands a step over with its calls and the request, before one of them
 * runs. The steps before it are in that request whole. The step itself may
 * not be, so it is kept with its calls and results, without its text and the
 * provider's own content.
 *
 * A call counts as started when its tool is entered, not when its start is
 * stored: the mode or a policy can still refuse it in between. A tool that
 * runs in another process is not seen here. Its call counts as started when
 * it is handed over, because nothing in this process can say whether it was.
 *
 * @internal
 */
final class RunningStep
{
    /** What a call reads that the run ended before. */
    public const NOT_STARTED = 'Not run: this run was stopped before this call was started. Call the tool again if it is still needed.';

    /** @var array<string, self> by run id */
    private static array $runs = [];

    /** @var list<Message> the steps before the one running, with their results */
    private array $before = [];

    /** @var list<AssistantMessage> steps the run stores itself, once its request ends */
    private array $own = [];

    /** How many messages of the request were already kept or stored. */
    private int $known = 0;

    /** The reply core handed over, until its calls may run. */
    private ?AssistantMessage $reply = null;

    private ?AssistantMessage $step = null;

    /** @var array<int, ToolResult> by the call's place in the step */
    private array $results = [];

    /** @var array<int, true> the calls whose tool was entered, by place */
    private array $entered = [];

    /** @var array<int, true> the calls that wait for a person, by place */
    private array $waiting = [];

    /** The approved call whose start was stored last, until its tool is entered. */
    private ?ToolCall $approved = null;

    /** Whether the run started any call. */
    private bool $ran = false;

    /** @var list<array{name: string, id: string|null}> every call the run started, in that order */
    private array $started = [];

    /** @var list<array{call: ToolCall, result: ToolResult|null}> the calls started outside any step core handed over, in that order */
    private array $alone = [];

    private function __construct(private ?UserMessage $prompt, private readonly ?RunContext $run) {}

    /** Follow the run `$runId`, whose prompt is not stored yet. */
    public static function follow(string $runId, ?UserMessage $prompt, ?RunContext $run): void
    {
        self::$runs[$runId] = new self($prompt, $run);
    }

    /**
     * Whether the run was cancelled or is out of time. A call can take long,
     * and so can a policy, so this is asked before each call. A run that is
     * not followed in this process has not stopped as far as is known here.
     */
    public static function stopped(string $runId): bool
    {
        $run = self::$runs[$runId]->run ?? null;

        return $run?->stopped() !== null;
    }

    public static function forget(string $runId): void
    {
        unset(self::$runs[$runId]);
    }

    /**
     * Core hands over a step: none of its calls has run, and it can still be
     * refused. The steps before it are whole.
     *
     * @param  list<ToolCall>  $calls
     * @param  array<int, Message>  $messages  the request the step answers
     * @param  int  $index  the step's index within that request
     */
    public static function reached(string $runId, array $calls, array $messages, int $index): void
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null) {
            return;
        }
        // Some handlers put the reply into the request first.
        $last = $messages === [] ? null : $messages[array_key_last($messages)];
        $held = $last instanceof AssistantMessage && $last->toolCalls == $calls ? array_pop($messages) : null;
        if ($index === 0) {
            // The first step of a new request: the run stores the ones before it.
            $run->own = $run->step === null ? $run->own : [...$run->own, $run->step];
            $run->before = [];
        } else {
            $run->before = [...$run->before, ...array_slice($messages, $run->known)];
        }
        $run->known = count($messages);
        $run->reply = $held instanceof AssistantMessage ? $held : new AssistantMessage('', $calls);
        $run->step = null;
    }

    /** The step core handed over is not refused: its calls may run. */
    public static function admitted(string $runId): void
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null) {
            return;
        }
        $run->step = $run->reply;
        $run->results = $run->entered = $run->waiting = [];
    }

    /** The start of an approved call is stored; its tool is entered next, unless the mode refuses it. */
    public static function starting(string $runId, ToolCall $call): void
    {
        if (isset(self::$runs[$runId])) {
            self::$runs[$runId]->approved = $call;
        }
    }

    /**
     * The arguments of a call under the names of the tool's parameters, as
     * the step stores them: a provider class of the application can pass
     * them by position.
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  list<string>  $parameters  the names of the tool's parameters
     * @return array<int|string, mixed>
     */
    public static function named(array $arguments, array $parameters): array
    {
        return $arguments !== [] && array_is_list($arguments) && count($arguments) <= count($parameters)
            ? array_combine(array_slice($parameters, 0, count($arguments)), $arguments)
            : $arguments;
    }

    /**
     * The tool of a call is entered now.
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  list<string>  $parameters  the names of the tool's parameters
     * @return int|null the call's place among those started outside any step core handed over, for completed()
     */
    public static function entered(string $runId, string $tool, array $arguments, array $parameters = []): ?int
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null) {
            return null;
        }
        $run->ran = true;
        [$approved, $run->approved] = [$run->approved, null];
        $place = $approved === null ? $run->place($tool, $arguments) : null;
        // A call that was to be handed over and is run here after all is named already.
        if ($approved !== null || $place !== null || $run->place($tool, $arguments, entered: true) === null) {
            $run->started[] = ['name' => $tool, 'id' => $approved->id ?? ($place === null ? null : $run->step?->toolCalls[$place]->id)];
        }
        if ($place !== null) {
            $run->entered[$place] = true;
        }
        if ($approved === null && $run->step === null) {
            // A provider class of the application runs its calls itself. The
            // call is kept as the tool got it, and stored under an id of its own.
            $run->alone[] = ['call' => new ToolCall('', $tool, self::named($arguments, $parameters)), 'result' => null];

            return array_key_last($run->alone);
        }

        return null;
    }

    /**
     * Core is about to hand the next call of this tool to another process.
     *
     * Core says so only by asking the tool, so this is counted here although
     * the tool may never be entered there: a call left out would read "not
     * run" although it may have.
     */
    public static function handedOver(string $runId, string $tool): void
    {
        $run = self::$runs[$runId] ?? null;
        foreach ($run->step->toolCalls ?? [] as $place => $call) {
            if ($call->name === $tool && ! isset($run->entered[$place]) && ! isset($run->waiting[$place]) && ! isset($run->results[$place])) {
                $run->ran = $run->entered[$place] = true;
                $run->started[] = ['name' => $tool, 'id' => $call->id];

                return;
            }
        }
    }

    /**
     * A call of this tool with these arguments waits for a person.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    public static function waits(string $runId, string $tool, array $arguments): void
    {
        $run = self::$runs[$runId] ?? null;
        foreach ($run->step->toolCalls ?? [] as $place => $call) {
            if ($call->name === $tool && ! $call->hasMalformedArguments() && $call->arguments() === $arguments) {
                $run->waiting[$place] = true;
            }
        }
    }

    /**
     * A call of the step returned, or was refused.
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  int|null  $alone  what entered() returned for it
     */
    public static function completed(string $runId, string $tool, array $arguments, string|ToolOutput|ToolError $output, ?int $alone = null): void
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null) {
            return;
        }
        $run->approved = null;
        $place = $run->place($tool, $arguments, entered: true) ?? $run->place($tool, $arguments);
        if ($place !== null) {
            $run->results[$place] = ResolutionRecorder::result($run->step->toolCalls[$place], $output);
        }
        if ($alone !== null && isset($run->alone[$alone])) {
            $run->alone[$alone]['result'] = ResolutionRecorder::result(new ToolCall('', $tool, []), $output);
        }
    }

    /**
     * What a run stores that ends with an error, when a provider class of the
     * application ran its calls itself and nothing of them is stored yet. The
     * calls are stored as one step, each under an id of its own and with what
     * its tool returned. One whose tool did not return is left without a
     * result: it may have run. The ids of the reply are not used: such a class
     * may run calls whose ids do not say which result is whose. The new ones
     * have the only form every format takes, and are none the conversation
     * holds. Nothing when core ran the calls.
     *
     * @param  list<string>  $held  every call id the conversation holds
     * @param  list<Message>|null  $turn  the refused turn, whose messages before its first reply are kept; null for the prompt alone
     * @return list<Message>
     */
    public static function alone(string $runId, array $held, ?array $turn = null): array
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null || $run->alone === []) {
            return [];
        }
        $rows = [];
        foreach ($turn ?? [$run->prompt] as $message) {
            if ($message instanceof AssistantMessage) {
                break;
            }
            if ($message !== null) {
                $rows[] = $message;
            }
        }
        $calls = $results = [];
        foreach ($run->alone as ['call' => $call, 'result' => $result]) {
            do {
                $id = ToolCallIds::mistralId();
            } while (in_array($id, $held, true));
            $held[] = $id;
            $calls[] = new ToolCall($id, $call->name, $call->arguments, $id);
            if ($result !== null) {
                $results[] = new ToolResult($id, $call->name, $call->argumentsForResult(), $result->result, $id, $result->artifacts);
            }
        }

        return [...$rows, new AssistantMessage('', $calls), ...($results === [] ? [] : [new ToolResultMessage($results)])];
    }

    /**
     * The place of the first call without a result this can be, among the
     * entered ones or the others.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    private function place(string $tool, array $arguments, bool $entered = false): ?int
    {
        foreach ($this->step->toolCalls ?? [] as $place => $call) {
            if (isset($this->entered[$place]) === $entered && ! isset($this->results[$place])
                && $call->name === $tool && ! $call->hasMalformedArguments() && $call->arguments() === $arguments) {
                return $place;
            }
        }

        return null;
    }

    /** Whether the run started any call, stored or not. */
    public static function ran(string $runId): bool
    {
        return self::$runs[$runId]->ran ?? false;
    }

    /** Whether the run started the call with this id itself. */
    public static function startedCall(string $runId, string $id): bool
    {
        return in_array($id, array_column(self::$runs[$runId]->started ?? [], 'id'), true);
    }

    /** The sentence that names the calls the run started, stored or not. */
    public static function startedCalls(string $runId): ?string
    {
        return StartedToolCalls::line(self::$runs[$runId]->started ?? []);
    }

    /**
     * The run stored these messages itself, or could store none of them. What
     * is stored of a step is not kept for a second time.
     *
     * @param  list<Message>  $messages
     */
    public static function stored(string $runId, array $messages): void
    {
        $run = self::$runs[$runId] ?? null;
        foreach ($run === null ? [] : $messages as $message) {
            if ($message instanceof UserMessage) {
                $run->prompt = null;
            }
            if (! $message instanceof AssistantMessage || $message->toolCalls === []) {
                continue;
            }
            $run->alone = [];
            if ($run->own !== [] && self::same($message, $run->own[0])) {
                array_shift($run->own);
            } elseif (array_filter($run->before, static fn (Message $before): bool => $before instanceof AssistantMessage && self::same($message, $before)) !== []) {
                // A turn is stored whole, from its first step on.
                $run->before = [];
            } elseif ($run->step !== null && self::same($message, $run->step)) {
                $run->step = null;
            }
        }
    }

    /** Whether the stored step is this one: core can take calls of a model out that the provider fell back from. */
    private static function same(AssistantMessage $stored, AssistantMessage $step): bool
    {
        $names = static fn (AssistantMessage $of): array => array_map(static fn (ToolCall $call): string => strlen($call->id).':'.$call->id.$call->name, $of->toolCalls);

        return $step->toolCalls !== [] && array_diff($names($stored), $names($step)) === [];
    }

    /**
     * The rows to store when the run ends with an error: none when it started
     * no call. A call that was not started reads that it did not run. One that
     * was started and has no result here is left without one: it may have run.
     *
     * @return list<Message>
     */
    public static function rows(string $runId): array
    {
        $run = self::$runs[$runId] ?? null;
        if ($run === null || ! $run->ran) {
            return [];
        }
        $rows = $run->before;
        if ($run->step !== null) {
            $results = [];
            foreach ($run->step->toolCalls as $place => $call) {
                if (isset($run->results[$place]) || ! isset($run->entered[$place])) {
                    $results[] = $run->results[$place] ?? new ToolResult($call->id, $call->name, $call->argumentsForResult(), self::NOT_STARTED, $call->resultId);
                }
            }
            $rows = [...$rows, $run->step, ...($results === [] ? [] : [new ToolResultMessage($results)])];
        }

        return $rows === [] || $run->prompt === null ? $rows : [$run->prompt, ...$rows];
    }
}
