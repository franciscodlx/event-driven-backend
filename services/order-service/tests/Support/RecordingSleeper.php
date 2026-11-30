<?php

declare(strict_types=1);

namespace Tests\Support;

use Messaging\Support\Sleeper;

final class RecordingSleeper implements Sleeper
{
    /** @var list<int> */
    public array $sleeps = [];

    public function sleepMs(int $milliseconds): void
    {
        $this->sleeps[] = $milliseconds;
    }
}
