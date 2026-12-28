<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\AgentMode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Support\RunningStep;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Throwable;

/**
 * A tool of a run that asks, right before each of its calls, which mode the
 * session has NOW. Another request, or an earlier call of the same step, can
 * have switched it since the run began. A call of a tool the current mode
 * does not offer does not run, and one the current mode asks approval for
 * waits for a person. A switch adds no tool to a run and takes no approval
 * away: the run's own offer and its own rules still hold.
 *
 * It stands in for the tool (see DelegatingTool), also for one canWrap()
 * leaves alone: such a tool would keep the mode the run began in. Whoever
 * reads the tools from the request itself sees this class then, and the
 * tool's own public methods answer through it. Policies are asked with the
 * tool's own class. It holds names and no session, so a tool that runs
 * concurrently can still be handed to another process.
 *
 * @internal
 */
final class CurrentModeTool extends DelegatingTool
{
    /** What a call reads whose tool began to need approval right before it ran. */
    public const ASKS_NOW = "Not run: %s now needs a person's approval. Call the tool again if it is still needed, and the person will be asked.";

    private string $sessionKey;

    private ?string $agent = null;

    private string $mode;

    private string $runId;

    /** Whether this is a subagent: it asks on its own whether the run may go on. */
    private bool $delegates;

    /** @var array{0: array<int|string, mixed>, 1: string|null}|null the call admitsCall() was asked about, and what it reads instead of running */
    private ?array $asked = null;

    /**
     * The tools, each asking for the current mode. Only a Laravel MCP tool
     * that is not eligible is left as it is: core does not offer it.
     *
     * @param  list<Tool>  $tools
     * @param  string  $mode  the mode the run began in
     * @param  list<string>  $subagents  the names of the tools that are subagents
     * @return list<Tool>
     */
    public static function all(array $tools, string $sessionKey, ?string $agent, string $mode, string $runId, array $subagents): array
    {
        return array_map(static function (Tool $tool) use ($sessionKey, $agent, $mode, $runId, $subagents): Tool {
            if ($tool instanceof LaravelMcpTool && ! $tool->eligibleForRegistration()) {
                return $tool;
            }
            $asking = new self;
            $asking->adopt($tool);
            $asking->sessionKey = $sessionKey;
            $asking->agent = $agent;
            $asking->mode = $mode;
            $asking->runId = $runId;
            $asking->delegates = in_array($tool->name(), $subagents, true);

            return $asking;
        }, $tools);
    }

    /**
     * Asks the mode, then the application's policies, whose error ends the run.
     * Only a call with a stored approval comes here: that a person was asked
     * is known from it, whatever the tool's own condition says now.
     */
    public function admitsCall(array $arguments): bool
    {
        $this->asked = null;
        $this->asked = [$arguments, $this->notOffered($this->switched()) ?? $this->refusedByPolicy($arguments)];

        return $this->asked[1] === null;
    }

    /** Looks only whether the mode offers the tool: the thread is locked, so nothing of the application is asked here. */
    public function stillAdmitsCall(): bool
    {
        if ($this->asked !== null) {
            $this->asked[1] ??= $this->notOffered($this->switched());
        }

        return ($this->asked[1] ?? null) === null;
    }

    public function dropsCall(): void
    {
        $this->asked = null;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        [$asked, $this->asked] = [$this->asked, null];
        // The policies are asked once for a call. The mode is read again: it
        // can have been switched while they answered. An approved call has its
        // person's yes, also under a mode that asks.
        // Whether the run was stopped is asked last: a policy can have taken
        // its time. For an approved call that was asked before its start.
        $refused = $asked !== null && $asked[0] === $args
            ? $asked[1] ?? $this->notOffered($this->switched())
            : $this->refusedByMode() ?? $this->refusedByPolicy($args) ?? $this->refusedByMode() ?? $this->refusedByStop();
        $place = $refused === null ? RunningStep::entered($this->runId, $this->inner->name(), $args, array_keys($this->inner->parameters())) : null;
        $output = $refused ?? $this->inner->handle(...$args);
        RunningStep::completed($this->runId, $this->inner->name(), $args, $output, $place);

        return $output;
    }

    /** @param  array<int|string, mixed>  $args */
    private function refusedByPolicy(array $args): ?string
    {
        try {
            return AuthorizedTool::ask($this->inner, $args);
        } catch (Throwable $failure) {
            throw new PolicyCheckFailed($failure);
        }
    }

    /**
     * What a call no person approved reads when the current mode does not let
     * it run: one the mode asks about does not, whatever the tool's own
     * condition says now.
     *
     * @phpstan-impure the stored mode is read each time
     */
    private function refusedByMode(): ?string
    {
        $current = $this->switched();

        return $this->notOffered($current) ?? ($current instanceof AgentMode && $current->needsApproval($this->inner->name())
            ? ToolRefusals::record($this->runId, $this->inner->name(), sprintf(self::ASKS_NOW, $this->inner->name())) : null);
    }

    /** What the call reads when the run was cancelled, or its time is over. */
    private function refusedByStop(): ?string
    {
        return ! $this->delegates && RunningStep::stopped($this->runId)
            ? ToolRefusals::record($this->runId, $this->inner->name(), RunningStep::NOT_STARTED) : null;
    }

    /** What the call reads when the mode, as switched() gives it, does not offer the tool. */
    private function notOffered(AgentMode|false|null $current): ?string
    {
        return $current === false || ($current !== null && ! $this->offeredBy($current))
            ? ToolRefusals::record($this->runId, $this->inner->name(), Thread::NOT_OFFERED_RESULT) : null;
    }

    /** Nobody is asked about a tool the current mode does not offer: handle() refuses its call. */
    public function needsApproval(array $arguments = []): bool
    {
        $current = $this->switched();
        $waits = $current === null ? $this->inner->needsApproval($arguments) : ($current !== false && $this->offeredBy($current)
            && ($current->needsApproval($this->inner->name()) || $this->inner->needsApproval($arguments)));
        if ($waits) {
            RunningStep::waits($this->runId, $this->inner->name(), $arguments);
        }

        return $waits;
    }

    /** Core asks this once for each call it is about to run, and hands the call to another process then, unless its driver runs it here. */
    public function isConcurrent(): bool
    {
        $concurrent = $this->inner->isConcurrent();
        if ($concurrent && (config('concurrency.default') ?? config('concurrency.driver')) !== 'sync') {
            RunningStep::handedOver($this->runId, $this->inner->name());
        }

        return $concurrent;
    }

    /** Nor is its call handed to the client. */
    public function isClientExecuted(): bool
    {
        if (! $this->inner->isClientExecuted()) {
            return false;
        }
        $current = $this->switched();

        return $current === null || ($current !== false && $this->offeredBy($current));
    }

    /**
     * The mode the session was switched to since the run began; null when it
     * has the run's own, or holds none (a session told to forget its state
     * takes the default mode from its next run); false when it cannot be
     * read, and then no tool is offered.
     */
    private function switched(): AgentMode|false|null
    {
        try {
            $stores = app(SessionStoreManager::class);
            $name = Session::modeIn(Session::stateAt($stores->ephemeral(), $this->sessionKey), $stores->durable(), $this->sessionKey);

            return $name === null || $name === $this->mode ? null
                : app(ModeRegistry::class)->forAgent($this->agent)->resolve($name);
        } catch (Throwable) {
            return false;
        }
    }

    private function offeredBy(AgentMode $mode): bool
    {
        $name = $this->inner->name();

        return in_array('*', $mode->tools, true) || in_array($name, $mode->tools, true)
            // A named agent lists its skill reader and subagents as tools.
            || ($this->agent === null && (($name === 'skill_read' && $mode->skills !== []) || isset($mode->subagents[$name])));
    }
}
