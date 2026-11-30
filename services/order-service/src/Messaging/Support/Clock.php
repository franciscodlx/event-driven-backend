<?php

declare(strict_types=1);

namespace Messaging\Support;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;
}
