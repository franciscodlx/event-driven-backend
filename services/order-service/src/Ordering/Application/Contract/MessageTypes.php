<?php

declare(strict_types=1);

namespace Ordering\Application\Contract;

final class MessageTypes
{
    // Commands sent by the saga orchestrator
    public const string RESERVE_STOCK = 'ReserveStock';

    public const string RELEASE_STOCK = 'ReleaseStock';

    public const string PROCESS_PAYMENT = 'ProcessPayment';

    public const string REFUND_PAYMENT = 'RefundPayment';

    // Replies from participants
    public const string STOCK_RESERVED = 'StockReserved';

    public const string STOCK_RESERVATION_FAILED = 'StockReservationFailed';

    public const string STOCK_RELEASED = 'StockReleased';

    public const string PAYMENT_COMPLETED = 'PaymentCompleted';

    public const string PAYMENT_FAILED = 'PaymentFailed';

    public const string PAYMENT_REFUNDED = 'PaymentRefunded';

    // Public domain events of this service
    public const string ORDER_PLACED = 'OrderPlaced';

    public const string ORDER_CONFIRMED = 'OrderConfirmed';

    public const string ORDER_REJECTED = 'OrderRejected';

    public const string ORDER_CANCELLED = 'OrderCancelled';
}
