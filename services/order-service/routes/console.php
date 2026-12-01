<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Saga timeouts are enforced by the long-running `saga:expire --watch` worker (order-saga-expirer), not here:
// a wall-clock, per-minute scheduler stalls when the clock jumps (ADR-0009).
Schedule::command('messaging:prune')->hourly();
