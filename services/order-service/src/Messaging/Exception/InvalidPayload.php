<?php

declare(strict_types=1);

namespace Messaging\Exception;

use RuntimeException;

final class InvalidPayload extends RuntimeException implements NonRetryable
{
    public static function missing(string $type, string $field): self
    {
        return new self(sprintf('Message "%s" has an invalid or missing "%s" field', $type, $field));
    }

    public static function because(string $type, string $reason): self
    {
        return new self(sprintf('Message "%s" cannot be handled: %s', $type, $reason));
    }
}
