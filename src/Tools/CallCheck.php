<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Tool;

/**
 * The application's policies in front of one tool's calls. A run asks them
 * itself, before the call is recorded as started (see CurrentModeTool), and
 * the guard then takes that answer; a call nobody asked about is asked here.
 * Either way they are asked once for each call.
 *
 * @internal
 */
final class CallCheck
{
    /** @var array{0: array<int|string, mixed>, 1: string|null}|null the call asked about last, and its refusal */
    private ?array $asked = null;

    /** @var list<array{0: self, 1: Tool, 2: array<int|string, mixed>}> the allowed calls that are running, the innermost last */
    private static array $allowed = [];

    /** @param Closure(array<string, mixed>): (string|null) $refusal the refusal to return in place of the call, or null to allow it */
    public function __construct(private readonly Closure $refusal, private readonly ?Session $session = null, private readonly ?ToolAuthorizer $authorizer = null) {}

    /** @param array<int|string, mixed> $arguments */
    public function ask(array $arguments): ?string
    {
        $this->asked = null;
        $refused = ($this->refusal)($arguments);
        $this->asked = [$arguments, $refused];

        return $refused;
    }

    /**
     * The answer given for this call, which counts for one call only.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    public function answer(array $arguments): ?string
    {
        [$asked, $this->asked] = [$this->asked, null];

        return $asked !== null && $asked[0] === $arguments ? $asked[1] : ($this->refusal)($arguments);
    }

    /**
     * @template T
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  Closure(): T  $call
     * @return T
     */
    public function whileAllowed(Tool $tool, array $arguments, Closure $call): mixed
    {
        self::$allowed[] = [$this, $tool, $arguments];
        try {
            return $call();
        } finally {
            array_pop(self::$allowed);
        }
    }

    /**
     * Whether the call of this tool that is running is one this very policy
     * allowed for this session with these arguments. A call that leaves some
     * out counts too.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    public static function allowed(Tool $tool, array $arguments, Session $session, ToolAuthorizer $authorizer): bool
    {
        if (self::$allowed === []) {
            return false;
        }
        [$check, $running, $given] = self::$allowed[count(self::$allowed) - 1];
        $given += $arguments;
        ksort($given);
        ksort($arguments);

        return $running->name() === $tool->name() && $given === $arguments
            && $check->session === $session && $check->authorizer?->asksTheSame($authorizer) === true;
    }
}
