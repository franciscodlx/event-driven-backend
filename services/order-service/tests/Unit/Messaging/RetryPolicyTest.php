<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use InvalidArgumentException;
use Messaging\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    #[Test]
    public function it_grows_exponentially_and_caps_the_delay(): void
    {
        $policy = new RetryPolicy(maxAttempts: 10, initialDelayMs: 100, multiplier: 2.0, maxDelayMs: 500, jitter: 0.0);

        self::assertSame([100, 200, 400, 500, 500], array_map($policy->delayMs(...), [1, 2, 3, 4, 5]));
    }

    #[Test]
    public function jitter_stays_within_bounds(): void
    {
        $policy = new RetryPolicy(maxAttempts: 3, initialDelayMs: 1000, jitter: 0.2);

        for ($i = 0; $i < 50; $i++) {
            self::assertThat($policy->delayMs(1), self::logicalAnd(self::greaterThanOrEqual(800), self::lessThanOrEqual(1200)));
        }
    }

    #[Test]
    public function it_allows_retries_until_max_attempts(): void
    {
        $policy = new RetryPolicy(maxAttempts: 3, initialDelayMs: 0);

        self::assertTrue($policy->canRetry(2));
        self::assertFalse($policy->canRetry(3));
    }

    #[Test]
    public function it_rejects_invalid_configuration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RetryPolicy(maxAttempts: 0, initialDelayMs: 10);
    }
}
