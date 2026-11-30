<?php

declare(strict_types=1);

namespace Messaging\Support;

interface TransactionManager
{
    /**
     * Runs $work atomically: commits when it returns, rolls back and rethrows when it throws.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(callable $work): mixed;
}
