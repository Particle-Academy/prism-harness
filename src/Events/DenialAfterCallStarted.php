<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A denial was recorded for an approval whose call id several calls share,
 * after one of those calls had started. The calls not yet started do not run.
 */
final readonly class DenialAfterCallStarted
{
    public function __construct(
        public string $sessionKey,
        public string $approvalId,
    ) {}
}
