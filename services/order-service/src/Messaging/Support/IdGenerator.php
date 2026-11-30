<?php

declare(strict_types=1);

namespace Messaging\Support;

interface IdGenerator
{
    public function generate(): string;
}
