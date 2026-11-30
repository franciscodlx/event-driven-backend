<?php

declare(strict_types=1);

namespace Messaging\Exception;

use Throwable;

/**
 * Marker for failures that are deterministic (bad payload, unknown aggregate…).
 * The consumer sends these straight to the dead-letter topic instead of retrying.
 */
interface NonRetryable extends Throwable {}
