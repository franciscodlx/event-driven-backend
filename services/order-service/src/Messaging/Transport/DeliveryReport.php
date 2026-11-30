<?php

declare(strict_types=1);

namespace Messaging\Transport;

/**
 * Per-message outcome of a producer batch. Messages without a recorded failure were acknowledged.
 */
final class DeliveryReport
{
    /** @var array<string, string> */
    private array $failures = [];

    public function fail(string $messageId, string $reason): void
    {
        $this->failures[$messageId] = $reason;
    }

    public function errorFor(string $messageId): ?string
    {
        return $this->failures[$messageId] ?? null;
    }

    public function hasFailures(): bool
    {
        return $this->failures !== [];
    }
}
