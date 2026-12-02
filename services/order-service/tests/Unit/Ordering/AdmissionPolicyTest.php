<?php

declare(strict_types=1);

namespace Tests\Unit\Ordering;

use InvalidArgumentException;
use Ordering\Application\Admission\AdmissionPolicy;
use Ordering\Application\Admission\InFlightOrders;
use Ordering\Infrastructure\Persistence\CachedInFlightOrders;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AdmissionPolicyTest extends TestCase
{
    #[Test]
    public function orders_are_admitted_below_the_work_in_progress_limit(): void
    {
        $decision = (new AdmissionPolicy(maxInFlight: 1500, drainPerSecond: 300))->decide(1499);

        self::assertTrue($decision->admitted);
    }

    #[Test]
    public function above_the_limit_clients_are_told_when_the_excess_will_have_drained(): void
    {
        $policy = new AdmissionPolicy(maxInFlight: 1500, drainPerSecond: 300);

        self::assertSame([false, 1], [$policy->decide(1500)->admitted, $policy->decide(1500)->retryAfterSeconds]);
        self::assertSame(4, $policy->decide(2400)->retryAfterSeconds);   // 901 excess / 300 per s
        self::assertSame(30, $policy->decide(90_000)->retryAfterSeconds); // capped
    }

    #[Test]
    public function limits_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AdmissionPolicy(0, 300);
    }

    #[Test]
    public function the_in_flight_count_is_cached_for_a_short_while(): void
    {
        $source = new class implements InFlightOrders
        {
            public int $calls = 0;

            public function count(): int
            {
                return ++$this->calls;
            }
        };
        $cached = new CachedInFlightOrders($source, ttlMs: 60_000);

        self::assertSame([1, 1, 1], [$cached->count(), $cached->count(), $cached->count()]);
        self::assertSame(1, $source->calls);
    }
}
