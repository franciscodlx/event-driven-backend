<?php

declare(strict_types=1);

namespace Messaging\Consumer;

use Throwable;

interface DeadLetterQueue
{
    /**
     * Parks a message that cannot be processed. Must throw if the message could not be parked,
     * so the consumer does not commit the offset and the message is not lost.
     */
    public function park(ConsumedMessage $message, Throwable $reason, int $attempts): void;
}
