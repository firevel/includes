<?php

namespace Firevel\Includes\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when a requested include is rejected by the allowlist or the
 * maximum nesting depth, and "on_disallowed" is configured to "throw".
 *
 * @package Firevel\Includes
 */
class DisallowedIncludeException extends InvalidArgumentException
{
}
