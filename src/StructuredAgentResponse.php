<?php

declare(strict_types=1);

namespace Prism\Harness;

use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\RunOutcome;
use Prism\Prism\Structured\Response;

/**
 * One structured run's result: the document, and the text it was read from.
 *
 * BOTH, not one. `structured()` is the object the caller asked for, and
 * `text()` is what the model actually sent — which is also exactly what the
 * thread stored, so a transcript and a parse can be compared rather than
 * trusted. When a later turn reads the conversation back, it reads the text.
 *
 * Separate from {@see AgentResponse} because the runs differ in what they can
 * end as. A structured run returns a checked document or raises: it cannot
 * wait for an approval, so there is no method offering one.
 */
final readonly class StructuredAgentResponse
{
    public function __construct(
        public string $runId,
        public Response $response,
        /** Null for a root run — this run was not called by another. */
        public ?string $parentRunId = null,
        /** The run at the top of the tree. Equals `$runId` for a root. */
        public ?string $rootRunId = null,
        /**
         * The calls this turn waits on, each a tool that outlasts the turn
         * (G-391.6 A). Never a hash or a capability.
         *
         * @var list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
         */
        public array $awaitingTool = [],
        /** Blank end_turn continuations the run took (G-391.3). */
        public int $blankContinuations = 0,
        /**
         * The run ended EMPTY (G-391.3): its last step was a blank end_turn
         * and the bounded continuations did not recover it. Not an error, and
         * never a clean finish: read {@see self::isEmpty()} or
         * {@see self::outcome()}.
         */
        public bool $empty = false,
    ) {}

    /**
     * The calls this turn waits on (G-391.6 A): empty unless the run ended
     * `awaiting_tool`. Each completes through {@see Session::completeTool()}.
     *
     * @return list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
     */
    public function awaitingTool(): array
    {
        return $this->awaitingTool;
    }

    /**
     * Whether the run ended with nothing for the person (G-391.3): a blank
     * end_turn its continuations did not recover. A host MUST check this (or
     * {@see self::outcome()}); the text is empty and it is not success.
     */
    public function isEmpty(): bool
    {
        return $this->empty;
    }

    /**
     * What the host must do with the run: `completed`, `empty`,
     * `awaiting_tool`, `max_steps`, `max_tokens`,
     * `refusal` or `failed`. A run holding a call that outlasts the turn
     * (G-391.6 A) reads `awaiting_tool`, never `completed` or `max_steps`.
     */
    public function outcome(): string
    {
        return RunOutcome::outcome($this->response->finishReason, false, $this->empty, $this->awaitingTool !== []);
    }

    /** Normalised provider truth: `end_turn`, `max_tokens`, `max_turn_requests`, `refusal`; null on a failure. */
    public function stopReason(): ?string
    {
        return RunOutcome::stopReason($this->response->finishReason, false, $this->empty, $this->awaitingTool !== []);
    }

    /** The provider's own stop reason, raw, or null when it gave none. */
    public function providerStopReason(): ?string
    {
        return RunOutcome::providerStopReason($this->response->raw);
    }

    /** True only for a run that failed; an empty run is not an error. */
    public function isError(): bool
    {
        return RunOutcome::isError($this->response->finishReason);
    }

    /**
     * The parsed document, checked against the schema before it got here.
     *
     * Never null: a run that could not produce one raised
     * {@see StructuredSchemaViolation} instead of returning this object.
     *
     * @return array<mixed>
     */
    public function structured(): array
    {
        return $this->response->structured ?? [];
    }

    /** The document as the model wrote it, which is what the thread holds. */
    public function text(): string
    {
        return $this->response->text;
    }

    /**
     * The identifiers a consuming app joins its stream on.
     *
     * @return array{run_id: string, parent_run_id: string|null, root_run_id: string}
     */
    public function correlation(): array
    {
        return [
            'run_id' => $this->runId,
            'parent_run_id' => $this->parentRunId,
            'root_run_id' => $this->rootRunId ?? $this->runId,
        ];
    }

    public function isChildRun(): bool
    {
        return $this->parentRunId !== null;
    }
}
