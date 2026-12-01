<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Messaging\Outbox\OutboxMonitor;
use Messaging\Outbox\OutboxRelay;
use Ordering\Application\Monitoring\OrderingStats;
use PHPUnit\Framework\Attributes\Test;

/**
 * The queries behind the observable gauges (outbox backlog, orders and sagas).
 */
final class MonitoringStatsTest extends FeatureTestCase
{
    #[Test]
    public function outbox_stats_report_backlog_age_and_failures(): void
    {
        $monitor = $this->app->make(OutboxMonitor::class);
        self::assertEquals(0, $monitor->stats($this->clock->now())->pending);

        $this->placeOrder(); // ReserveStock + OrderPlaced
        $this->clock->advance('+10 seconds');
        $stats = $monitor->stats($this->clock->now());
        self::assertSame([2, 0], [$stats->pending, $stats->failed]);
        self::assertEqualsWithDelta(10.0, $stats->oldestPendingAgeSeconds, 0.01);

        $this->producer->failures = array_fill_keys($this->pendingIds(), 'broker unavailable');
        config()->set('messaging.outbox.retry.max_attempts', 1);
        $this->app->forgetInstance(OutboxRelay::class);
        $this->app->make(OutboxRelay::class)->relayOnce();

        $stats = $monitor->stats($this->clock->now());
        self::assertSame([0, 2, 0.0], [$stats->pending, $stats->failed, $stats->oldestPendingAgeSeconds]);
    }

    #[Test]
    public function ordering_stats_count_orders_by_status_and_overdue_sagas(): void
    {
        $stats = $this->app->make(OrderingStats::class);
        $this->placeOrder();

        $snapshot = $stats->snapshot($this->clock->now());
        self::assertSame(['PENDING' => 1, 'CONFIRMED' => 0, 'REJECTED' => 0, 'CANCELLED' => 0], $snapshot->ordersByStatus);
        self::assertSame([1, 0], [$snapshot->activeSagas, $snapshot->overdueSagas]);

        $this->clock->advance(sprintf('+%d seconds', (int) config('ordering.saga.step_timeout_seconds') + 1));
        self::assertSame(1, $stats->snapshot($this->clock->now())->overdueSagas);
    }

    /**
     * @return list<string>
     */
    private function pendingIds(): array
    {
        return DB::table('outbox_messages')->where('status', 'pending')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }
}
