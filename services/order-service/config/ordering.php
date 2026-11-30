<?php

declare(strict_types=1);

return [
    'saga' => [
        // Maximum time a saga waits for a participant reply before compensating.
        'step_timeout_seconds' => (int) env('SAGA_STEP_TIMEOUT_SECONDS', 30),
    ],
];
