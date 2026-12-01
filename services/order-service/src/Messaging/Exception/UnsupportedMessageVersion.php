<?php

declare(strict_types=1);

namespace Messaging\Exception;

use RuntimeException;

/**
 * The message is newer than this consumer understands: park it, upgrade the consumer, replay the DLQ.
 */
final class UnsupportedMessageVersion extends RuntimeException implements NonRetryable
{
    public static function newerThan(string $type, int $version, int $latest): self
    {
        return new self(sprintf('%s v%d is newer than the latest supported v%d', $type, $version, $latest));
    }

    public static function noUpcaster(string $type, int $version): self
    {
        return new self(sprintf('no upcaster for %s v%d', $type, $version));
    }
}
