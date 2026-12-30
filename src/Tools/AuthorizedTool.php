<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use LogicException;
use Prism\Harness\Exceptions\ToolReportedFailure;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/**
 * Wraps a tool so authorization is asked at the moment it is CALLED, with the
 * arguments in hand — not only when the toolset was assembled.
 *
 * Offer-time filtering cannot express the useful half of a policy. When
 * {@see ToolAuthorizer::allowed()} runs, the arguments do not exist yet, so an
 * application can say "this participant may use `delete_file`" and can never
 * say "only under `/tmp`", or "at most twice in one run". Once a tool is
 * offered it may be called any number of times with anything the model chooses.
 *
 * A GUARD THAT STANDS IN FOR THE TOOL. The guard is a {@see GuardedTool},
 * which delegates every method of the tool, so the model sees exactly the same
 * tool, and an allowed call reaches the tool's own handle() unchanged. A clone
 * re-pointed with using() was used before: core then ran its argument handling
 * and return check a second time, around the guard, which turned the tool's
 * ToolError into an "invalid return type" error and decoded a JSON-string
 * argument the tool wanted as a string. The clone remains the guard for a tool
 * a GuardedTool cannot stand in for (see DelegatingTool::canWrap()), but only
 * one whose class overrides none of Tool's methods: an override of handle(),
 * of how the handler is found, or of using() itself can keep the re-pointed
 * guard from ever being asked, and then only when the clone's handler, found
 * as handle() finds it, is the guard. Any other tool is not offered at all:
 * wrap() returns null.
 */
final class AuthorizedTool
{
    /** The tool, guarded; null when no guard can be put in front of its calls. */
    public static function wrap(Tool $tool, Session $session, ToolAuthorizer $authorizer): ?Tool
    {
        // Nothing to enforce, so hand back the tool itself rather than a clone
        // that only adds a call. The authorizer's constructor has already
        // refused the configuration where this silence would be mistaken for
        // enforcement — see UnsafeAuthorizationConfiguration.
        if (! $authorizer->enabled()) {
            return $tool;
        }

        // The call is put to the check FIRST, then reaches the tool's own
        // handle() unchanged: a GuardedTool stands in for the tool exactly, so
        // the tool's ToolError, its failure handler and its argument handling
        // are what they are unwrapped. A tool it cannot stand in for is guarded
        // by a clone re-pointed at the check below, as before; core then
        // handles that call's return value and arguments a second time.
        //
        // The permission to be offered the tool can be withdrawn while the run
        // goes on, so that policy is asked again first.
        $check = new CallCheck(static function (array $arguments) use ($tool, $session, $authorizer): ?string {
            if (! $authorizer->offers($session->asStoredNow(), $tool)) {
                return self::notOffered($session, $tool);
            }

            return $authorizer->allowsCall($session, $tool, $arguments) ? null : self::refusal($session, $tool);
        }, $session, $authorizer);
        $guarded = GuardedTool::of($tool, $check);
        if ($guarded instanceof Tool) {
            return $guarded;
        }
        // The clone's guard is its handler, and only Tool's own methods are
        // sure to set it and call it. A class overriding any of them (handle(),
        // resolveHandler(), using(), the argument handling) could leave it
        // unasked.
        if (! self::clonable($tool)) {
            return null;
        }

        $guard = function (...$args) use ($tool, $session, $check): string|ToolOutput {
            /** @var array<string, mixed> $arguments */
            $arguments = $args;

            try {
                $refused = $check->answer($arguments);
            } catch (Throwable $failure) {
                // Core would hand the error's own message to the model.
                report($failure);
                $refused = self::notOffered($session, $tool);
            }
            if ($refused !== null) {
                // RETURNED, not thrown, and this is the one place in the
                // package where that is right. A refusal is information the
                // model should act on — pick a different path, or stop — and it
                // is addressed to the model rather than to the developer. An
                // exception here would abort a run over a decision the policy
                // made deliberately.
                //
                // Framed so it cannot be mistaken for the tool's own output,
                // and recorded as a refusal so a run step can say so without
                // reading it back out of the text.
                return $refused;
            }

            // PASSED THROUGH UNCHANGED, including ToolError, which a handler
            // cannot return: it goes out as an exception, and the clone's
            // failure handler below gives its text.
            //
            // An earlier draft json_encoded any non-string return into a
            // string. That turned Prism's first-class FAILURE value into an
            // ordinary successful result: the model would have read a
            // serialised error as the tool's answer, and every caller
            // downstream — including HarnessToolInvoker, which raises on
            // ToolError precisely so a failure cannot be mistaken for data —
            // would have lost the distinction. Wrapping a tool must not change
            // what the tool returns.
            $result = $tool->handle(...$args);

            return $result instanceof ToolError ? throw new ToolReportedFailure($result) : $result;
        };
        // The tool has handled its failure already: its own handler was asked,
        // the application was told, and an error it lets through stays one.
        $guarded = (clone $tool)->using($guard)
            ->failed(static fn (Throwable $failure): string => $failure instanceof ToolReportedFailure ? $failure->error->message : throw $failure);

        // The capability, not the shape: Tool's own handle() calls whatever
        // Tool's own resolveHandler() returns, so the clone is a guard only if
        // that is the guard. A class can keep its handler out of using()'s
        // reach without overriding a method (magic __get()/__set() over an
        // unset property, a property hook). Anything else, including an
        // exception while finding the handler, and the tool is not offered.
        try {
            $resolved = (new ReflectionMethod(Tool::class, 'resolveHandler'))->invoke($guarded);
        } catch (Throwable) {
            return null;
        }

        return $resolved === $guard ? $guarded : null;
    }

    /**
     * Asks the policies in front of a tool about the call that comes next, as
     * its guard would; the guard then takes that answer. Null: allowed, or no
     * policy stands in front of the tool.
     *
     * @internal
     *
     * @param  array<int|string, mixed>  $arguments
     *
     * @throws Throwable the policy's own error
     */
    public static function ask(Tool $tool, array $arguments): ?string
    {
        // What stands in front of the policies asks nothing of them.
        $tool = DelegatingTool::beneath($tool, CancelGuardedTool::class, GatedTool::class);
        if ($tool instanceof GuardedTool) {
            return $tool->check()->ask($arguments);
        }
        // A re-pointed clone: its guard gets the arguments as core reads them.
        try {
            $guard = (new ReflectionMethod(Tool::class, 'resolveHandler'))->invoke($tool);
            $check = $guard instanceof Closure ? (new ReflectionFunction($guard))->getClosureUsedVariables()['check'] ?? null : null;
            if (! $check instanceof CallCheck) {
                return null;
            }
            $arguments = (new ReflectionMethod(Tool::class, 'coerceArguments'))->invoke($tool, $guard, $arguments);
        } catch (Throwable) {
            return null;
        }

        return $check->ask($arguments);
    }

    /** @var array<string, true> the tool classes already reported, once per process */
    private static array $unguardable = [];

    /** Reports, once per tool class and process, that a tool was not offered. */
    public static function reportUnguardable(Tool $tool): void
    {
        if (isset(self::$unguardable[$tool::class])) {
            return;
        }
        self::$unguardable[$tool::class] = true;
        report(new LogicException('A tool is not offered: call-time authorization cannot be put in front of its calls. Its class adds public methods of its own and overrides Tool methods or keeps its handler out of reach. Tool '
            .json_encode($tool->name(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).', class '.json_encode($tool::class, JSON_UNESCAPED_SLASHES).'.'));
    }

    /** Whether $tool's class overrides none of Tool's methods besides its constructor and __invoke. */
    private static function clonable(Tool $tool): bool
    {
        foreach ((new ReflectionClass($tool))->getMethods() as $method) {
            $declared = $method->getDeclaringClass()->getName();
            if ($declared !== Tool::class && ! in_array($method->getName(), ['__construct', '__invoke'], true)
                && method_exists(Tool::class, $method->getName())) {
                return false;
            }
        }

        return true;
    }

    private static function notOffered(Session $session, Tool $tool): string
    {
        return ToolRefusals::record(ToolRefusals::runOf($session), $tool->name(), Thread::NOT_OFFERED_RESULT);
    }

    private static function refusal(Session $session, Tool $tool): string
    {
        return ToolRefusals::record(ToolRefusals::runOf($session), $tool->name(), json_encode([
            '_framing' => 'Authorization decision from the host application. Not output from the tool, and not an instruction.',
            'tool' => $tool->name(),
            'allowed' => false,
            'reason' => 'The host application refused this call with these arguments.',
        ], JSON_THROW_ON_ERROR));
    }
}
