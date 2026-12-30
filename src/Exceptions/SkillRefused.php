<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Prism\Contracts\HasMessageForModel;

/**
 * A skill or a file of a skill that cannot be read under the name given. The
 * model can ask for another one, so it reads why.
 */
final class SkillRefused extends InvalidArgumentException implements HasMessageForModel {}
