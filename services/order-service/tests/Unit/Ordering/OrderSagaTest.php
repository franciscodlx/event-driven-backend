<?php

declare(strict_types=1);

namespace Tests\Unit\Ordering;

use DateTimeImmutable;
use Ordering\Domain\Order;
use Ordering\Domain\OrderStatus;
use Ordering\Domain\Saga\Command\ProcessPayment;
use Ordering\Domain\Saga\Command\RefundPayment;
use Ordering\Domain\Saga\Command\ReleaseStock;
use Ordering\Domain\Saga\Command\ReserveStock;
use Ordering\Domain\Saga\Command\SagaCommand;
use Ordering\Domain\Saga\OrderSaga;
use Ordering\Domain\Saga\SagaEvent;
use Ordering\Domain\Saga\SagaSignal;
use Ordering\Domain\Saga\SagaState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OrderSagaTest extends TestCase
{
    private Order $order;

    private OrderSaga $saga;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $this->order = OrderTest::order();
        $this->saga = OrderSaga::start($this->order, $this->now, stepTimeoutSeconds: 30);
    }

    #[Test]
    public function it_starts_by_reserving_stock(): void
    {
        self::assertSame(SagaState::AwaitingStock, $this->saga->state());
        self::assertSame([ReserveStock::class], $this->commandTypes());
        self::assertEquals($this->now->modify('+30 seconds'), $this->saga->deadline());
    }

    #[Test]
    public function happy_path_confirms_the_order(): void
    {
        $this->signal(SagaEvent::StockReserved);
        self::assertSame([ReserveStock::class, ProcessPayment::class], $this->commandTypes());

        $this->signal(SagaEvent::PaymentCompleted);

        self::assertSame(SagaState::Completed, $this->saga->state());
        self::assertSame(OrderStatus::Confirmed, $this->order->status());
        self::assertNull($this->saga->deadline());
    }

    #[Test]
    public function stock_failure_rejects_without_compensation(): void
    {
        $this->signal(SagaEvent::StockReservationFailed, 'out of stock');

        self::assertSame(SagaState::Rejected, $this->saga->state());
        self::assertSame(OrderStatus::Rejected, $this->order->status());
        self::assertSame('out of stock', $this->order->statusReason());
        self::assertSame([ReserveStock::class], $this->commandTypes());
    }

    #[Test]
    public function payment_failure_releases_stock_then_cancels(): void
    {
        $this->signal(SagaEvent::StockReserved);
        $this->signal(SagaEvent::PaymentFailed, 'insufficient_funds');

        self::assertSame(SagaState::Compensating, $this->saga->state());
        self::assertSame(ReleaseStock::class, $this->commandTypes()[2]);
        self::assertSame(OrderStatus::Pending, $this->order->status(), 'cancelled only after compensation completes');

        $this->signal(SagaEvent::StockReleased);

        self::assertSame(SagaState::Cancelled, $this->saga->state());
        self::assertSame(OrderStatus::Cancelled, $this->order->status());
        self::assertSame('insufficient_funds', $this->order->statusReason());
    }

    #[Test]
    public function timeouts_trigger_compensation_and_are_retried(): void
    {
        $this->signal(SagaEvent::StockReserved);

        self::assertFalse($this->signal(SagaEvent::TimedOut), 'not overdue yet');

        $this->now = $this->now->modify('+31 seconds');
        self::assertTrue($this->signal(SagaEvent::TimedOut));
        self::assertSame(SagaState::Compensating, $this->saga->state());

        $this->now = $this->now->modify('+31 seconds');
        self::assertTrue($this->signal(SagaEvent::TimedOut), 'compensation is re-sent');

        $types = $this->commandTypes();
        self::assertSame([ReleaseStock::class, ReleaseStock::class], array_slice($types, -2));
    }

    #[Test]
    public function a_late_payment_after_cancellation_is_refunded(): void
    {
        $this->signal(SagaEvent::StockReserved);
        $this->now = $this->now->modify('+31 seconds');
        $this->signal(SagaEvent::TimedOut);
        $this->signal(SagaEvent::StockReleased);

        self::assertTrue($this->signal(SagaEvent::PaymentCompleted));
        self::assertSame(RefundPayment::class, $this->commandTypes()[array_key_last($this->commandTypes())]);
        self::assertSame(OrderStatus::Cancelled, $this->order->status());
    }

    #[Test]
    public function duplicate_or_out_of_order_replies_are_ignored(): void
    {
        $this->signal(SagaEvent::StockReserved);

        self::assertFalse($this->signal(SagaEvent::StockReserved));
        self::assertFalse($this->signal(SagaEvent::StockReleased));
        self::assertSame(SagaState::AwaitingPayment, $this->saga->state());
        self::assertCount(2, $this->saga->history());
    }

    /** @var list<class-string<SagaCommand>> */
    private array $sent = [];

    private function signal(SagaEvent $event, ?string $reason = null): bool
    {
        return $this->saga->handle(SagaSignal::of($event, $reason), $this->order, $this->now);
    }

    /**
     * @return list<class-string<SagaCommand>>
     */
    private function commandTypes(): array
    {
        foreach ($this->saga->pullCommands() as $command) {
            $this->sent[] = $command::class;
        }

        return $this->sent;
    }
}
