<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;
use Messaging\Consumer\DeadLetterQueue;
use Messaging\Consumer\HandlerMap;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\ProducerDeadLetterQueue;
use Messaging\Inbox\Inbox;
use Messaging\Infrastructure\Database\DatabaseInbox;
use Messaging\Infrastructure\Database\DatabaseOutbox;
use Messaging\Infrastructure\Database\DatabaseTransactionManager;
use Messaging\Infrastructure\Kafka\KafkaConfig;
use Messaging\Infrastructure\Kafka\KafkaConsumerLoop;
use Messaging\Infrastructure\Kafka\RdKafkaProducer;
use Messaging\MessageFactory;
use Messaging\Metrics\MessagingMetrics;
use Messaging\Outbox\Outbox;
use Messaging\Outbox\OutboxMonitor;
use Messaging\Outbox\OutboxRelay;
use Messaging\Outbox\OutboxStore;
use Messaging\RetryPolicy;
use Messaging\Support\Clock;
use Messaging\Support\IdGenerator;
use Messaging\Support\Sleeper;
use Messaging\Support\SystemClock;
use Messaging\Support\SystemSleeper;
use Messaging\Support\TransactionManager;
use Messaging\Support\UuidV7Generator;
use Messaging\Telemetry\TelemetryFlusher;
use Messaging\Tracing\MessageTracing;
use Messaging\Transport\Producer;
use Psr\Log\LoggerInterface;

/**
 * Composition root of the messaging kit: binds ports to their Laravel/Postgres/Kafka adapters.
 * Kafka classes are resolved lazily, so HTTP requests and tests never need ext-rdkafka loaded.
 */
final class MessagingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(IdGenerator::class, UuidV7Generator::class);
        $this->app->singleton(Sleeper::class, SystemSleeper::class);
        // Resolves the globals lazily: the OpenTelemetry SDK (if enabled through OTEL_* env vars)
        // registers itself during composer autoload, before any service is built.
        $this->app->singleton(MessageTracing::class, fn () => MessageTracing::fromGlobals());
        $this->app->singleton(MessagingMetrics::class, fn () => MessagingMetrics::fromGlobals());
        $this->app->singleton(TelemetryFlusher::class, fn () => TelemetryFlusher::fromGlobals());
        $this->app->singleton(TransactionManager::class, fn (Application $app) => new DatabaseTransactionManager($app->make(ConnectionInterface::class)));

        $this->app->singleton(MessageFactory::class, fn (Application $app) => new MessageFactory(
            (string) config('messaging.source'),
            $app->make(IdGenerator::class),
            $app->make(Clock::class),
        ));

        $this->app->singleton(DatabaseOutbox::class, fn (Application $app) => new DatabaseOutbox(
            $app->make('db')->connection(),
            $app->make(Clock::class),
            $app->make(MessageTracing::class),
        ));
        $this->app->alias(DatabaseOutbox::class, Outbox::class);
        $this->app->alias(DatabaseOutbox::class, OutboxStore::class);
        $this->app->alias(DatabaseOutbox::class, OutboxMonitor::class);

        $this->app->singleton(Inbox::class, fn (Application $app) => new DatabaseInbox(
            $app->make(ConnectionInterface::class),
            $app->make(Clock::class),
        ));

        $this->app->singleton(KafkaConfig::class, fn () => new KafkaConfig(
            (string) config('messaging.kafka.brokers'),
            (string) config('messaging.kafka.client_id'),
            config('messaging.kafka.security.protocol') === 'SASL_SSL'
                ? KafkaConfig::saslSsl(
                    (string) config('messaging.kafka.security.username'),
                    (string) config('messaging.kafka.security.password'),
                    (string) config('messaging.kafka.security.ca_file'),
                )
                : [],
        ));
        $this->app->singleton(Producer::class, fn (Application $app) => new RdKafkaProducer($app->make(KafkaConfig::class)));

        $this->app->singleton(OutboxRelay::class, fn (Application $app) => new OutboxRelay(
            $app->make(OutboxStore::class),
            $app->make(Producer::class),
            self::retryPolicy('messaging.outbox.retry'),
            $app->make(Clock::class),
            $app->make(LoggerInterface::class),
            (int) config('messaging.outbox.batch_size'),
            $app->make(MessageTracing::class),
            $app->make(MessagingMetrics::class),
        ));

        $this->app->singleton(HandlerMap::class);

        $this->app->singleton(DeadLetterQueue::class, fn (Application $app) => new ProducerDeadLetterQueue(
            $app->make(Producer::class),
            $app->make(Clock::class),
            (string) config('messaging.consumer.name'),
        ));

        $this->app->singleton(MessageConsumer::class, fn (Application $app) => new MessageConsumer(
            (string) config('messaging.consumer.name'),
            $app->make(HandlerMap::class),
            $app->make(Inbox::class),
            $app->make(TransactionManager::class),
            self::retryPolicy('messaging.consumer.retry'),
            $app->make(DeadLetterQueue::class),
            $app->make(Sleeper::class),
            $app->make(LoggerInterface::class),
            $app->make(MessageTracing::class),
            $app->make(MessagingMetrics::class),
        ));

        $this->app->singleton(KafkaConsumerLoop::class, fn (Application $app) => new KafkaConsumerLoop(
            $app->make(KafkaConfig::class),
            (string) config('messaging.consumer.name'),
            $app->make(MessageConsumer::class),
            $app->make(LoggerInterface::class),
            $app->make(TelemetryFlusher::class),
            sessionTimeoutMs: (int) config('messaging.consumer.session_timeout_ms'),
        ));
    }

    private static function retryPolicy(string $key): RetryPolicy
    {
        return new RetryPolicy(
            maxAttempts: (int) config("$key.max_attempts"),
            initialDelayMs: (int) config("$key.initial_delay_ms"),
            multiplier: (float) config("$key.multiplier"),
            maxDelayMs: (int) config("$key.max_delay_ms"),
        );
    }
}
