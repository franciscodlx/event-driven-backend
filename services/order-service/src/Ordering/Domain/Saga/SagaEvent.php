<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga;

/**
 * Everything the saga can react to: replies from participants plus its own timeout.
 */
enum SagaEvent: string
{
    case StockReserved = 'StockReserved';
    case StockReservationFailed = 'StockReservationFailed';
    case PaymentCompleted = 'PaymentCompleted';
    case PaymentFailed = 'PaymentFailed';
    case StockReleased = 'StockReleased';
    case TimedOut = 'TimedOut';
}
