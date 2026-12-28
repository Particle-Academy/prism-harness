<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\ToolResultText;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The results of a resumed run's approved calls, as core resolves them inside
 * a plain send() or structured turn.
 *
 * Core runs those calls first in the generation and keeps their results to
 * itself until the generation returns. When it throws instead (a tool built
 * withoutErrorHandling(), a provider failure on a later step), the calls that
 * already ran had no result anywhere, and the next resume ran them again. The
 * recorder holds what each one returned, so the harness can record it before
 * the failure goes on.
 *
 * A call is matched in core's order: the approved calls of the last assistant
 * step that have no result yet and arguments a tool can be given (core gives
 * a tool no other call). Each return of a watched tool is matched to the next
 * of those calls with the same tool name and the same arguments, and the first
 * return that matches none ends the matching. A call core refused, or that
 * threw, has no return, and no result is recorded for it.
 *
 * @internal
 */
final class ResolutionRecorder
{
    private int $next = 0;

    private bool $open = true;

    /** @var list<ToolResult> */
    private array $results = [];

    /**
     * Asked right before a queued call runs.
     *
     * @var (\Closure(ToolCall, \Closure(): bool): ?string)|null
     */
    private ?\Closure $starter = null;

    /** @param non-empty-list<ToolCall> $queue */
    private function __construct(private readonly array $queue) {}

    /** @param (\Closure(ToolCall, \Closure(): bool): ?string)|null $starter */
    public function startWith(?\Closure $starter): void
    {
        $this->starter = $starter;
    }

    /**
     * Null when the watched tool's call with `$args` may run: it is no queued
     * call, or the starter recorded the queued call it is. Otherwise
     * what the call reads instead. Matched as completed() matches. `$admits`
     * is asked first, of a queued call only, and `$still` in the step that
     * stores the start.
     *
     * @param  array<int|string, mixed>  $args
     * @param  \Closure(): bool  $admits
     * @param  \Closure(): bool  $still
     */
    public function starting(string $name, array $args, \Closure $admits, \Closure $still): ?string
    {
        if (! $this->open || $this->starter === null) {
            return null;
        }
        for ($i = $this->next, $count = count($this->queue); $i < $count; $i++) {
            $call = $this->queue[$i];
            if ($call->name === $name && $call->arguments() === $args) {
                $admitted = $admits();

                return ($this->starter)($call, static fn (): bool => $admitted && $still());
            }
        }

        return null;
    }

    /**
     * A recorder for the calls core will resolve from $messages, or null when
     * there are none.
     *
     * @param  list<Message>  $messages
     */
    public static function for(array $messages): ?self
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $assistant = $messages[$i];
            if ($assistant instanceof AssistantMessage && $assistant->toolCalls !== []) {
                $done = [];
                $approved = [];
                foreach (array_slice($messages, $i + 1) as $message) {
                    if ($message instanceof ToolResultMessage) {
                        foreach ($message->toolResults as $result) {
                            $done[$result->toolCallId] = true;
                        }
                        foreach ($message->toolApprovalResponses as $response) {
                            $approved[$response->approvalId] ??= $response->approved;
                        }
                    }
                }
                $approvalOf = [];
                foreach ($assistant->toolApprovalRequests as $request) {
                    $approvalOf[$request->toolCallId] = $request->approvalId;
                }
                // Core never gives a tool a call with unusable arguments, so
                // such a call has no return to wait for.
                $queue = array_values(array_filter($assistant->toolCalls, fn (ToolCall $call): bool => ! isset($done[$call->id])
                    && isset($approvalOf[$call->id]) && ($approved[$approvalOf[$call->id]] ?? false) === true
                    && ! $call->hasMalformedArguments()));

                return $queue === [] ? null : new self($queue);
            }
        }

        return null;
    }

    /**
     * $tools, with each tool a queued call names watched; null when one of
     * them cannot be watched (see ObservedTool), and the caller must resolve
     * the approvals itself before the turn.
     *
     * @param  list<Tool>  $tools
     * @return list<Tool>|null
     */
    public function watch(array $tools): ?array
    {
        $names = array_map(fn (ToolCall $call): string => $call->name, $this->queue);
        $watched = [];
        foreach ($tools as $tool) {
            if (! in_array($tool->name(), $names, true)) {
                $watched[] = $tool;

                continue;
            }
            $observed = ObservedTool::of($tool, $this);
            if ($observed === null) {
                return null;
            }
            $watched[] = $observed;
        }

        return $watched;
    }

    /** @param array<int|string, mixed> $args */
    public function completed(string $name, array $args, string|ToolOutput|ToolError $output): void
    {
        if (! $this->open) {
            return;
        }
        $count = count($this->queue);
        for ($i = $this->next; $i < $count; $i++) {
            $call = $this->queue[$i];
            if ($call->name === $name && $call->arguments() === $args) {
                $this->next = $i + 1;
                $this->open = $this->next < $count;
                $this->results[] = self::result($call, $output);

                return;
            }
        }
        $this->open = false;
    }

    /** What a call returned, as its result. */
    public static function result(ToolCall $call, string|ToolOutput|ToolError $output): ToolResult
    {
        return new ToolResult(
            toolCallId: $call->id,
            toolName: $call->name,
            args: $call->arguments(),
            // As core gives it to the model: a text no request can carry could
            // not be stored either.
            result: ToolResultText::writable(match (true) {
                $output instanceof ToolError => $output->message,
                $output instanceof ToolOutput => $output->result,
                default => $output,
            }),
            toolCallResultId: $call->resultId,
            artifacts: $output instanceof ToolOutput ? $output->artifacts : [],
        );
    }

    /** @return list<ToolResult> */
    public function results(): array
    {
        return $this->results;
    }
}
