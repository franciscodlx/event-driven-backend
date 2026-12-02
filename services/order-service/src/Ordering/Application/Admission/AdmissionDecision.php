<?php

declare(strict_types=1);

namespace Ordering\Application\Admission;

final readonly class AdmissionDecision
{
    private function __construct(
        public bool $admitted,
        public int $inFlight,
        public int $retryAfterSeconds,
    ) {}

    public static function admit(int $inFlight): self
    {
        return new self(true, $inFlight, 0);
    }

    public static function reject(int $inFlight, int $retryAfterSeconds): self
    {
        return new self(false, $inFlight, $retryAfterSeconds);
    }
}
