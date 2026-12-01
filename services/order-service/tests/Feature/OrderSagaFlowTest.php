<?php

declare(strict_types=1);

namespace Tests\Feature;

use Messaging\Consumer\ProcessingOutcome;
use Ordering\Application\Contract\MessageTypes;
use Ordering\Application\Contract\Topics;
use Ordering\Application\Saga\ExpireOverdueSagas;
use PHPUnit\Framework\Attributes\Test;

final class OrderSagaFlowTest extends FeatureTestCase
{
    #[Test]
    public function stock_and_payment_success_confirm_the_order(): void
    {
        $orderId = $this->placeOrder();

        $this->deliver(MessageTypes::STOCK_RESERVED, $orderId, ['reservationId' => 'r-1']);
        self::assertSame('AWAITING_PAYMENT', $this->sagaState($orderId));

        $payment = $this->lastOutboxMessage(MessageTypes::PROCESS_PAYMENT);
        self::assertSame(['orderId' => $orderId, 'customerId' => 'cust-1', 'amount' => ['cents' => 3000, 'currency' => 'MXN']], $payment->payload);
        self::assertSame(2, $payment->version, 'ProcessPayment is emitted with contract v2 (ADR-0008)');
        self::assertSame($orderId, $payment->correlationId);
        self::assertNotNull($payment->causationId, 'causation links the command to the reply that triggered it');

        $this->deliver(MessageTypes::PAYMENT_COMPLETED, $orderId, ['paymentId' => 'p-1']);

        self::assertSame('CONFIRMED', $this->orderStatus($orderId));
        self::assertSame('COMPLETED', $this->sagaState($orderId));
        self::assertContains(MessageTypes::ORDER_CONFIRMED, $this->outboxTypes(Topics::ORDER_EVENTS));
    }

    #[Test]
    public function redelivered_messages_are_processed_exactly_once(): void
    {
        $orderId = $this->placeOrder();
        $messageId = '0190c5a4-7b7e-7000-8000-0000000000aa';

        self::assertSame(ProcessingOutcome::Processed, $this->deliver(MessageTypes::STOCK_RESERVED, $orderId, [], $messageId));
        self::assertSame(ProcessingOutcome::Duplicate, $this->deliver(MessageTypes::STOCK_RESERVED, $orderId, [], $messageId));

        self::assertCount(1, array_filter($this->outboxTypes(), fn (string $t) => $t === MessageTypes::PROCESS_PAYMENT));
    }

    #[Test]
    public function stock_shortage_rejects_the_order(): void
    {
        $orderId = $this->placeOrder();

        $this->deliver(MessageTypes::STOCK_RESERVATION_FAILED, $orderId, ['reason' => 'insufficient stock for SKU-001']);

        self::assertSame('REJECTED', $this->orderStatus($orderId));
        self::assertNotContains(MessageTypes::PROCESS_PAYMENT, $this->outboxTypes());
    }

    #[Test]
    public function payment_failure_compensates_by_releasing_stock(): void
    {
        $orderId = $this->placeOrder();
        $this->deliver(MessageTypes::STOCK_RESERVED, $orderId);

        $this->deliver(MessageTypes::PAYMENT_FAILED, $orderId, ['reason' => 'insufficient_funds']);
        self::assertSame('COMPENSATING', $this->sagaState($orderId));
        self::assertSame('insufficient_funds', $this->lastOutboxMessage(MessageTypes::RELEASE_STOCK)->payload['reason']);

        $this->deliver(MessageTypes::STOCK_RELEASED, $orderId);

        self::assertSame('CANCELLED', $this->orderStatus($orderId));
        self::assertSame('CANCELLED', $this->sagaState($orderId));
    }

    #[Test]
    public function stalled_sagas_time_out_and_compensate(): void
    {
        $orderId = $this->placeOrder();
        $this->deliver(MessageTypes::STOCK_RESERVED, $orderId);
        $expire = $this->app->make(ExpireOverdueSagas::class);

        self::assertSame(0, $expire());

        $this->clock->advance('+31 seconds');
        self::assertSame(1, $expire());
        self::assertSame('COMPENSATING', $this->sagaState($orderId));
        self::assertContains(MessageTypes::RELEASE_STOCK, $this->outboxTypes(Topics::INVENTORY_COMMANDS));

        // A payment that finally succeeds after we gave up must be refunded.
        $this->deliver(MessageTypes::STOCK_RELEASED, $orderId);
        $this->deliver(MessageTypes::PAYMENT_COMPLETED, $orderId);

        self::assertSame('CANCELLED', $this->orderStatus($orderId));
        self::assertContains(MessageTypes::REFUND_PAYMENT, $this->outboxTypes(Topics::PAYMENT_COMMANDS));
    }

    #[Test]
    public function replies_for_unknown_orders_are_dead_lettered(): void
    {
        $outcome = $this->deliver(MessageTypes::STOCK_RESERVED, '0190c5a4-7b7e-7000-8000-00000000dead');

        self::assertSame(ProcessingOutcome::DeadLettered, $outcome);
        self::assertCount(1, $this->dlq->parked);
    }
}
