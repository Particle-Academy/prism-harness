<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Carries the error of an application's policy out of a run. Prism would give
 * the message of one of its own exceptions to the model as the call's result.
 * The run ends with the policy's error itself, never with this one.
 *
 * A tool that runs in another process hands over only the values it is built
 * from: the error is then made again from its class and message.
 *
 * @internal
 */
final class PolicyCheckFailed extends RuntimeException
{
    public readonly string $class;

    public readonly string $text;

    public function __construct(Throwable|string $class, string $text = '')
    {
        $this->class = is_string($class) ? $class : $class::class;
        $this->text = is_string($class) ? $text : $class->getMessage();
        parent::__construct('A policy could not be asked.', 0, is_string($class) ? null : $class);
    }

    /** The error the application receives. */
    public static function unwrapped(Throwable $failure): Throwable
    {
        if (! $failure instanceof self) {
            return $failure;
        }
        if ($failure->getPrevious() !== null) {
            return $failure->getPrevious();
        }
        try {
            $error = new ($failure->class)($failure->text);
        } catch (Throwable) {
            $error = null;
        }

        return $error instanceof Throwable ? $error : new RuntimeException($failure->text);
    }
}
