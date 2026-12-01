<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Telemetry;

use Illuminate\Database\Connection;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use Ordering\Application\Saga\SagaOutcomes;
use Ordering\Domain\OrderStatus;

/**
 * `edb.saga.duration` (s): time from "order placed" to its final status, by status. It is the SLI of
 * the "orders settle quickly" SLO (ADR-0011); recorded after commit so retries do not double-count.
 */
final readonly class MetricsSagaOutcomes implements SagaOutcomes
{
    /** The SLO threshold (10 s) must be a bucket boundary for the SLI to be exact. */
    private const array BUCKETS = [0.25, 0.5, 1, 2, 3, 5, 10, 15, 20, 30, 60, 120, 300];

    private HistogramInterface $duration;

    public function __construct(MeterProviderInterface $meters, private Connection $db)
    {
        $this->duration = $meters->getMeter('edb.ordering')->createHistogram(
            'edb.saga.duration',
            's',
            'Time from order placed to its final status',
            ['ExplicitBucketBoundaries' => self::BUCKETS],
        );
    }

    public function orderSettled(OrderStatus $status, float $secondsSincePlaced): void
    {
        $record = fn () => $this->duration->record(max(0.0, $secondsSincePlaced), ['edb.order.status' => $status->value]);

        $this->db->transactionLevel() > 0 ? $this->db->afterCommit($record) : $record();
    }
}
