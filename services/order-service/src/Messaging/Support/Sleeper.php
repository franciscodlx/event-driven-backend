<?php

declare(strict_types=1);

namespace Messaging\Support;

interface Sleeper
{
    public function sleepMs(int $milliseconds): void;
}
