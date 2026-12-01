<?php

declare(strict_types=1);

namespace Tests\Feature;

use Ordering\Application\Contract\MessageTypes;
use Ordering\Application\Saga\SagaOutcomes;
use Ordering\Domain\OrderStatus;
use PHPUnit\Framework\Attributes\Test;

/**
 * The saga-duration SLI is recorded exactly once per order, when it reaches its final status.
 */
final class SagaOutcomesTest extends FeatureTestCase
{
    /** @var list<array{string, float}> */
    private array $recorded = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SagaOutcomes::class, new class($this->recorded) implements SagaOutcomes
        {
            /** @param list<array{string, float}> $recorded */
            public function __construct(private array &$recorded) {}

            public function orderSettled(OrderStatus $status, float $secondsSincePlaced): void
            {
                $this->recorded[] = [$status->value, $secondsSincePlaced];
            }
        });
    }

    #[Test]
    public function settling_an_order_records_its_duration_once(): void
    {
        $orderId = $this->placeOrder();
        $this->clock->advance('+3 seconds');
        $this->deliver(MessageTypes::STOCK_RESERVED, $orderId);
        self::assertSame([], $this->recorded, 'still in flight');

        $this->clock->advance('+2 seconds');
        $this->deliver(MessageTypes::PAYMENT_COMPLETED, $orderId);
        $this->deliver(MessageTypes::PAYMENT_COMPLETED, $orderId); // late duplicate reply: no second sample

        self::assertCount(1, $this->recorded);
        self::assertSame('CONFIRMED', $this->recorded[0][0]);
        self::assertEqualsWithDelta(5.0, $this->recorded[0][1], 0.01);
    }
}
