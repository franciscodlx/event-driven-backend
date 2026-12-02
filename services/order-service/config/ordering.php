<?php

declare(strict_types=1);

return [
    'saga' => [
        // Maximum time a saga waits for a participant reply before compensating.
        'step_timeout_seconds' => (int) env('SAGA_STEP_TIMEOUT_SECONDS', 30),
        // How often the saga expirer (`saga:expire --watch`) looks for overdue sagas.
        'expire_interval_ms' => (int) env('SAGA_EXPIRE_INTERVAL_MS', 2000),
    ],
    // Load shedding by work in progress (ADR-0012): ~sustained throughput × acceptable settle time.
    'admission' => [
        'max_in_flight' => (int) env('ADMISSION_MAX_IN_FLIGHT', 1500),
        'drain_per_second' => (int) env('ADMISSION_DRAIN_PER_SECOND', 300),
        'cache_ms' => (int) env('ADMISSION_CACHE_MS', 250),
    ],
];
