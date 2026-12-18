<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Prism\Harness\Sessions\Session;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * What a tool returns when its work outlasts the turn (G-391.6 A).
 *
 * The tool does NOT start its outside job itself. It returns this, and the
 * harness records the call as pending (durably, before anything starts),
 * mints a single-use completion capability, and only then calls `$start`
 * with it, exactly once. The job finishes by calling
 * {@see Session::completeTool()} with that
 * capability; the turn then resumes as a new run.
 *
 * Only an ungated call that runs inside a model step of a harness run may go
 * pending. Anywhere else (core used directly, a flow tool, an approved call
 * resolved on resume) this is read as an ordinary output whose text refuses
 * the call, and `$start` is never called.
 */
final readonly class PendingTool extends ToolOutput
{
    /** The default deadline: one hour. */
    public const DEFAULT_DEADLINE = 3600;

    /** @param Closure(string): void $start called once, with the raw capability, after the call is recorded */
    private function __construct(
        public Closure $start,
        public mixed $deadlineSeconds,
        public mixed $handle,
    ) {
        parent::__construct(PendingTools::NOT_HERE);
    }

    /**
     * @param  Closure(string): void  $start  starts the outside job and hands it the capability.
     *                                        Declare its parameter `#[\SensitiveParameter] string $capability`, so a
     *                                        stack trace taken inside it never carries the value.
     * @param  int  $deadlineSeconds  1..86400; an expired call becomes an error result
     * @param  string|null  $handle  the host's own label for the job, shown in pendingTools()
     */
    public static function start(Closure $start, int $deadlineSeconds = self::DEFAULT_DEADLINE, ?string $handle = null): self
    {
        return new self($start, $deadlineSeconds, $handle);
    }
}
