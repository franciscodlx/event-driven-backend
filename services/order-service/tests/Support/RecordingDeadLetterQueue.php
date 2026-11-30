<?php

declare(strict_types=1);

namespace Tests\Support;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\DeadLetterQueue;
use Throwable;

final class RecordingDeadLetterQueue implements DeadLetterQueue
{
    /** @var list<array{message: ConsumedMessage, reason: Throwable, attempts: int}> */
    public array $parked = [];

    public function park(ConsumedMessage $message, Throwable $reason, int $attempts): void
    {
        $this->parked[] = ['message' => $message, 'reason' => $reason, 'attempts' => $attempts];
    }
}
