<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use DateTimeImmutable;

/**
 * Read-only view of the outbox backlog, sampled by the metrics (observable gauges).
 */
interface OutboxMonitor
{
    public function stats(DateTimeImmutable $now): OutboxStats;
}
