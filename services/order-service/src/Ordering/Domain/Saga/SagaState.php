<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga;

enum SagaState: string
{
    case AwaitingStock = 'AWAITING_STOCK';
    case AwaitingPayment = 'AWAITING_PAYMENT';
    case Compensating = 'COMPENSATING';
    case Completed = 'COMPLETED';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Rejected, self::Cancelled => true,
            default => false,
        };
    }
}
