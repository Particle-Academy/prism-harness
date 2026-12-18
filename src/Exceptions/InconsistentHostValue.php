<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Harness\Contracts\HasErrorCode;

/**
 * Thrown when a value object a host passes (a tool call, an approval request,
 * a tool result or a decision) does not match its own serialised form: what
 * its properties say differs from what it would be stored as.
 *
 * Every check reads properties while every write stores the serialised form,
 * so such a value would be checked as one thing and stored as another. It is
 * refused before anything happens: nothing is recorded, no tool runs and no
 * event fires. Only the fields core defines are compared; a subclass may add
 * fields of its own.
 *
 * A host's tool call is also refused when its arguments, as stored, would be
 * sent back to a provider as something else: an object keyed `0`, `1`, ... in
 * order nested in them is stored as that object and sent as a list.
 *
 * The code is `inconsistent_host_value`, and the message names only the kind
 * of value, never a value it carries; both are spelled as in the ports.
 */
final class InconsistentHostValue extends InvalidArgumentException implements HasErrorCode
{
    public function code(): string
    {
        return 'inconsistent_host_value';
    }

    /** @param  'tool call'|'approval request'|'tool result'|'decision'  $kind */
    public static function of(string $kind): self
    {
        return new self("The {$kind} passed to the harness does not match its own serialised form, so it was refused.");
    }
}
