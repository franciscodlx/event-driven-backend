<?php

declare(strict_types=1);

namespace Ordering\Application\Monitoring;

use DateTimeImmutable;

interface OrderingStats
{
    public function snapshot(DateTimeImmutable $now): OrderingSnapshot;
}
