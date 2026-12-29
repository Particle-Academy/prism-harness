<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Prism\Harness\Support\RunHooks;
use Prism\Harness\Support\RunningStep;
use Prism\Harness\Support\UnserialisableResult;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use ReflectionClass;
use ReflectionMethod;

/**
 * A tool that checks its run's cancel flag immediately before it runs (G-285).
 *
 * Several tool calls in one model step run one after another inside core, so
 * a check between steps alone would let every call after a cancel still run.
 * This is the check before each one. A call already running is never
 * interrupted: a half-executed tool is the state the durable record exists
 * to protect, so it finishes and the NEXT call is refused.
 *
 * The same tool in every other respect (see DelegatingTool): the call is
 * delegated to the original, so its own handler, error handling and approval
 * settings are untouched.
 *
 * @internal Built by the runtime around each tool it offers a run.
 */
final class CancelGuardedTool extends DelegatingTool
{
    public const REFUSAL = RunningStep::NOT_STARTED;

    /** @var Closure(): bool */
    private Closure $cancelled;

    private ?string $runId = null;

    /**
     * The guarded tool, or the tool itself when it cannot be guarded without
     * changing what it does: a tool class that overrides anything but
     * handle(), a Laravel MCP tool (core filters those by class), or one that
     * runs concurrently with the other calls of its step (those start
     * together, so there is no "next" call to refuse). A tool left as it is
     * is still stopped by the check before the next model step. A policy or a
     * gate already in front of the tool does not change that: only the tool
     * itself is asked about.
     *
     * @param  Closure(): bool  $cancelled
     */
    public static function guard(Tool $tool, Closure $cancelled, ?string $runId): Tool
    {
        if (self::layer($tool, self::class) !== null || ! self::guardable(self::beneath($tool))) {
            return $tool;
        }
        $guarded = new self;
        $guarded->adopt($tool);
        $guarded->cancelled = $cancelled;
        $guarded->runId = $runId;

        return $guarded;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        if (($this->cancelled)()) {
            return ToolRefusals::record($this->runId, $this->name(), self::REFUSAL);
        }

        // The write-ahead journal row of an ungated call core runs inside a
        // model step, whose step is not stored yet (G-387 round 16): until
        // its result is durable, the thread says it ran, or may have. Its
        // arguments stand under their names, as in the stored step: the row
        // goes when a call with the same tool and arguments is stored.
        RunHooks::beforeUngatedCall($this->runId, $this->name(), RunningStep::named($args, array_keys($this->inner->parameters())));

        // While it runs, a successful skill_read inside it is this run's
        // (G-391.4).
        $output = RunHooks::inTool($this->runId, fn (): mixed => $this->inner->handle(...$args));

        // A tool whose work outlasts the turn (G-391.6 A): recorded, started
        // and marked here, or refused with a fixed text if it may not. Any
        // other result that cannot be serialised is the tool failing, with a
        // fixed message: the model is sent what the thread stores.
        return $output instanceof PendingTool
            ? app(PendingTools::class)->open($this->runId, $this->name(), $output)
            : UnserialisableResult::output($output);
    }

    private static function guardable(Tool $tool): bool
    {
        // Core decides by CLASS whether to offer a Laravel MCP tool at all
        // (its eligibleForRegistration()), so a copy of another class would
        // slip an ineligible tool past that filter. Left as it is.
        if ($tool instanceof LaravelMcpTool) {
            return false;
        }
        if (Closure::bind(static fn (Tool $source): bool => $source->concurrent, null, Tool::class)($tool)) {
            return false;
        }
        if ($tool::class === Tool::class) {
            return true;
        }
        // A subclass with state of its own would need that state on the copy,
        // as dynamic properties PHP deprecates. Left as it is.
        foreach ((new ReflectionClass($tool))->getProperties() as $property) {
            if (! $property->isStatic() && $property->getDeclaringClass()->getName() !== Tool::class) {
                return false;
            }
        }
        foreach ((new ReflectionClass(Tool::class))->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if (in_array($method->getName(), ['handle', '__construct'], true) || $method->isStatic()) {
                continue;
            }
            if ((new ReflectionMethod($tool, $method->getName()))->getDeclaringClass()->getName() !== Tool::class) {
                return false;
            }
        }

        return true;
    }
}
