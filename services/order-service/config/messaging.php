<?php

declare(strict_types=1);

return [
    // Value of the envelope "source" field and default Kafka client id.
    'source' => env('MESSAGING_SOURCE', 'order-service'),

    'kafka' => [
        'brokers' => env('KAFKA_BROKERS', 'localhost:29092'),
        'client_id' => env('KAFKA_CLIENT_ID', 'order-service'),
        // TLS + SASL/PLAIN principal of this service (ADR-0010). PLAINTEXT only for local experiments.
        'security' => [
            'protocol' => env('KAFKA_SECURITY_PROTOCOL', 'PLAINTEXT'),
            'username' => env('KAFKA_SASL_USERNAME'),
            'password' => env('KAFKA_SASL_PASSWORD'),
            'ca_file' => env('KAFKA_SSL_CA_FILE'),
        ],
    ],

    'consumer' => [
        'name' => env('KAFKA_CONSUMER_GROUP', 'order-service'),
        'topics' => ['inventory.events', 'payment.events'],
        // A crashed member keeps its partitions until this expires: keep it well below the saga step
        // timeout, or replies stall long enough to cancel healthy orders (ADR-0009).
        'session_timeout_ms' => (int) env('KAFKA_SESSION_TIMEOUT_MS', 10_000),
        'retry' => [
            'max_attempts' => (int) env('CONSUMER_MAX_ATTEMPTS', 5),
            'initial_delay_ms' => (int) env('CONSUMER_INITIAL_DELAY_MS', 200),
            'multiplier' => 2.0,
            'max_delay_ms' => 5_000,
        ],
    ],

    'outbox' => [
        'batch_size' => (int) env('OUTBOX_BATCH_SIZE', 100),
        'poll_interval_ms' => (int) env('OUTBOX_POLL_INTERVAL_MS', 200),
        'retention_hours' => (int) env('OUTBOX_RETENTION_HOURS', 72),
        'retry' => [
            'max_attempts' => (int) env('OUTBOX_MAX_ATTEMPTS', 12),
            'initial_delay_ms' => 1_000,
            'multiplier' => 2.0,
            'max_delay_ms' => 60_000,
        ],
    ],
];
