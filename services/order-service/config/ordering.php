<?php

declare(strict_types=1);

return [
    'saga' => [
        // Maximum time a saga waits for a participant reply before compensating.
        'step_timeout_seconds' => (int) env('SAGA_STEP_TIMEOUT_SECONDS', 30),
        // How often the saga expirer (`saga:expire --watch`) looks for overdue sagas.
        'expire_interval_ms' => (int) env('SAGA_EXPIRE_INTERVAL_MS', 2000),
    ],
];
