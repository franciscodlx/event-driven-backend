<?php

declare(strict_types=1);

namespace Messaging\Exception;

use RuntimeException;

/**
 * The raw record cannot be decoded into an envelope. Retrying will never fix it.
 */
final class MalformedMessage extends RuntimeException implements NonRetryable
{
    public static function because(string $reason): self
    {
        return new self('Malformed message: '.$reason);
    }
}
