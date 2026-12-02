<?php

declare(strict_types=1);

namespace Ordering\Application\Admission;

/**
 * Orders accepted but not settled yet (sagas waiting for a participant): the system's work in progress.
 */
interface InFlightOrders
{
    public function count(): int;
}
