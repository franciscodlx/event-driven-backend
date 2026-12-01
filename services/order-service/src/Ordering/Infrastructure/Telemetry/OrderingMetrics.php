<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Telemetry;

use Messaging\Support\Clock;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\ObserverInterface;
use Ordering\Application\Monitoring\OrderingStats;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Business gauges of the order saga, sampled from the database on every metrics export:
 *
 * - `edb.orders{status}`  orders per status (its delta over time is the order rate per outcome);
 * - `edb.saga.active`     sagas waiting for a participant's reply;
 * - `edb.saga.overdue`    sagas past their step deadline — non-zero for long means `saga:expire` is not running.
 */
final readonly class OrderingMetrics
{
    public function __construct(
        private MeterProviderInterface $provider,
        private OrderingStats $stats,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function observe(): void
    {
        $meter = $this->provider->getMeter('edb.ordering');
        $orders = $meter->createObservableGauge('edb.orders', '{order}', 'Orders per status');
        $active = $meter->createObservableGauge('edb.saga.active', '{saga}', 'Sagas waiting for a reply');
        $overdue = $meter->createObservableGauge('edb.saga.overdue', '{saga}', 'Sagas past their step deadline, not yet expired');

        // The callback is bound to $this: it stays registered while this (singleton) object lives.
        $meter->batchObserve(
            function (ObserverInterface $orders, ObserverInterface $active, ObserverInterface $overdue): void {
                try {
                    $snapshot = $this->stats->snapshot($this->clock->now());
                } catch (Throwable $e) {
                    $this->logger->warning('Could not sample ordering stats', ['error' => $e->getMessage()]);

                    return;
                }
                foreach ($snapshot->ordersByStatus as $status => $count) {
                    $orders->observe($count, ['status' => $status]);
                }
                $active->observe($snapshot->activeSagas);
                $overdue->observe($snapshot->overdueSagas);
            },
            $orders,
            $active,
            $overdue,
        );
    }
}
