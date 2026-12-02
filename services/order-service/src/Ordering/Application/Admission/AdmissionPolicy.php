<?php

declare(strict_types=1);

namespace Ordering\Application\Admission;

use InvalidArgumentException;

/**
 * Load shedding by work in progress (ADR-0012). By Little's law, orders in flight = throughput × time to
 * settle; capping them caps the time a new order waits. Above the cap it is better to say "try again in
 * a moment" right away than to accept an order whose saga will time out and be compensated — those
 * cancellations and compensations are what turned overload into a metastable failure (docs/capacity.md).
 */
final readonly class AdmissionPolicy
{
    private const int MAX_RETRY_AFTER_SECONDS = 30;

    /**
     * @param  int  $maxInFlight  throughput the system sustains × the settle time we accept (e.g. 300/s × 5 s)
     * @param  int  $drainPerSecond  expected settle rate, used to tell clients when to retry
     */
    public function __construct(
        private int $maxInFlight,
        private int $drainPerSecond,
    ) {
        if ($maxInFlight < 1 || $drainPerSecond < 1) {
            throw new InvalidArgumentException('Admission limits must be positive');
        }
    }

    public function decide(int $inFlight): AdmissionDecision
    {
        if ($inFlight < $this->maxInFlight) {
            return AdmissionDecision::admit($inFlight);
        }

        // Time for the excess to drain at the expected rate, plus a second so retries do not stampede at once.
        $excess = $inFlight - $this->maxInFlight + 1;
        $retryAfter = min(self::MAX_RETRY_AFTER_SECONDS, 1 + intdiv($excess, $this->drainPerSecond));

        return AdmissionDecision::reject($inFlight, $retryAfter);
    }
}
