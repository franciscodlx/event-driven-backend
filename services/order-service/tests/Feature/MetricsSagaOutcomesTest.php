<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ordering\Domain\OrderStatus;
use Ordering\Infrastructure\Telemetry\MetricsSagaOutcomes;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\InMemoryMetrics;

final class MetricsSagaOutcomesTest extends FeatureTestCase
{
    #[Test]
    public function only_committed_outcomes_are_recorded(): void
    {
        $metrics = new InMemoryMetrics;
        $outcomes = new MetricsSagaOutcomes($metrics->provider, DB::connection());

        try {
            DB::transaction(function () use ($outcomes): void {
                $outcomes->orderSettled(OrderStatus::Confirmed, 2.5);
                throw new RuntimeException('handler failed; the consumer will retry');
            });
        } catch (RuntimeException) {
        }
        self::assertNull($metrics->value('edb.saga.duration'), 'rolled back: nothing recorded');

        DB::transaction(fn () => $outcomes->orderSettled(OrderStatus::Confirmed, 2.5));
        self::assertSame(1, $metrics->value('edb.saga.duration', ['edb.order.status' => 'CONFIRMED']));
    }
}
