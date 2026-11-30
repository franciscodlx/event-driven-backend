<?php

declare(strict_types=1);

namespace Ordering\Domain;

enum OrderStatus: string
{
    case Pending = 'PENDING';
    case Confirmed = 'CONFIRMED';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';

    public function canTransitionTo(self $next): bool
    {
        return $this === self::Pending && $next !== self::Pending;
    }

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
