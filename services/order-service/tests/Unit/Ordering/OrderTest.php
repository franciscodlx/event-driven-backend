<?php

declare(strict_types=1);

namespace Tests\Unit\Ordering;

use DateTimeImmutable;
use InvalidArgumentException;
use Ordering\Domain\Event\OrderConfirmed;
use Ordering\Domain\Event\OrderPlaced;
use Ordering\Domain\Exception\InvalidOrderTransition;
use Ordering\Domain\Money;
use Ordering\Domain\Order;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderItem;
use Ordering\Domain\OrderStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    #[Test]
    public function placing_computes_the_total_and_records_an_event(): void
    {
        $order = self::order();

        self::assertTrue($order->total->equals(new Money(2 * 1500 + 300, 'MXN')));
        self::assertSame(OrderStatus::Pending, $order->status());
        self::assertInstanceOf(OrderPlaced::class, $order->pullEvents()[0]);
        self::assertSame([], $order->pullEvents(), 'events are pulled only once');
    }

    #[Test]
    public function a_final_order_cannot_change_again(): void
    {
        $order = self::order();
        $order->confirm();

        self::assertInstanceOf(OrderConfirmed::class, $order->pullEvents()[1]);
        $this->expectException(InvalidOrderTransition::class);
        $order->cancel('too late');
    }

    #[Test]
    public function mixed_currencies_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Order::place(self::id(), 'c', [
            new OrderItem('A', 1, new Money(1, 'MXN')),
            new OrderItem('B', 1, new Money(1, 'USD')),
        ], new DateTimeImmutable);
    }

    public static function order(): Order
    {
        return Order::place(self::id(), 'cust-1', [
            new OrderItem('SKU-1', 2, new Money(1500, 'MXN')),
            new OrderItem('SKU-2', 1, new Money(300, 'MXN')),
        ], new DateTimeImmutable('2026-01-01T12:00:00Z'));
    }

    public static function id(): OrderId
    {
        return OrderId::fromString('0190c5a4-7b7e-7000-8000-000000000001');
    }
}
