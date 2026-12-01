<?php

declare(strict_types=1);

namespace Messaging\Metrics;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\ProcessingOutcome;
use Messaging\Outbox\OutboxMonitor;
use Messaging\Outbox\OutboxRecord;
use Messaging\Support\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Metrics\ObserverInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Metrics of the messaging kit (same names and attributes as `@edb/messaging` `MessagingMetrics`):
 *
 * | instrument                          | type      | attributes                                              |
 * |-------------------------------------|-----------|---------------------------------------------------------|
 * | messaging.process.duration (s)      | histogram | destination, consumer group, message type, outcome      |
 * | edb.consumer.retries                | counter   | destination, consumer group, message type               |
 * | edb.outbox.relayed                  | counter   | destination, edb.relay.outcome (published/retry/failed) |
 * | edb.outbox.pending / .failed        | gauge     | —                                                       |
 * | edb.outbox.oldest_pending_age (s)   | gauge     | —                                                       |
 *
 * Only the OpenTelemetry API is used: without an SDK every call is a no-op (ADR-0007).
 */
final readonly class MessagingMetrics
{
    /** Message handling is milliseconds when healthy and tens of seconds while retrying. */
    private const array DURATION_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30, 60];

    private MeterInterface $meter;

    private HistogramInterface $processDuration;

    private CounterInterface $retries;

    private CounterInterface $relayed;

    public function __construct(MeterProviderInterface $provider)
    {
        $this->meter = $provider->getMeter('edb.messaging');
        $this->processDuration = $this->meter->createHistogram(
            'messaging.process.duration',
            's',
            'Time to process a consumed message, retries included',
            ['ExplicitBucketBoundaries' => self::DURATION_BUCKETS],
        );
        $this->retries = $this->meter->createCounter('edb.consumer.retries', '{retry}', 'In-place retries of a failing message handler');
        $this->relayed = $this->meter->createCounter('edb.outbox.relayed', '{message}', 'Outbox messages handed to the broker, by outcome');
    }

    public static function fromGlobals(): self
    {
        return new self(Globals::meterProvider());
    }

    public static function disabled(): self
    {
        return new self(new NoopMeterProvider);
    }

    public function recordProcessed(ConsumedMessage $message, string $consumerGroup, ProcessingOutcome $outcome, float $seconds): void
    {
        $this->processDuration->record($seconds, self::consumerAttributes($message, $consumerGroup) + [
            'edb.processing.outcome' => $outcome->value,
        ]);
    }

    public function recordRetry(ConsumedMessage $message, string $consumerGroup): void
    {
        $this->retries->add(1, self::consumerAttributes($message, $consumerGroup));
    }

    public function recordRelayed(OutboxRecord $record, RelayOutcome $outcome): void
    {
        $this->relayed->add(1, [
            'messaging.destination.name' => $record->topic,
            'edb.message.type' => $record->type,
            'edb.relay.outcome' => $outcome->value,
        ]);
    }

    /**
     * Registers the outbox backlog gauges. They are sampled on every metrics export, so only one
     * process per database should call this (the relay).
     */
    public function observeOutbox(OutboxMonitor $monitor, Clock $clock, LoggerInterface $logger): void
    {
        $pending = $this->meter->createObservableGauge('edb.outbox.pending', '{message}', 'Outbox messages waiting to be published');
        $failed = $this->meter->createObservableGauge('edb.outbox.failed', '{message}', 'Outbox messages that exhausted their retries');
        $age = $this->meter->createObservableGauge('edb.outbox.oldest_pending_age', 's', 'Age of the oldest unpublished outbox message');

        // A static callback stays registered for the life of the meter provider (no owner to outlive).
        $this->meter->batchObserve(
            static function (ObserverInterface $pending, ObserverInterface $failed, ObserverInterface $age) use ($monitor, $clock, $logger): void {
                try {
                    $stats = $monitor->stats($clock->now());
                } catch (Throwable $e) {
                    // A missing sample is better than a crashed exporter; absent series trigger their own alert.
                    $logger->warning('Could not sample outbox stats', ['error' => $e->getMessage()]);

                    return;
                }
                $pending->observe($stats->pending);
                $failed->observe($stats->failed);
                $age->observe($stats->oldestPendingAgeSeconds);
            },
            $pending,
            $failed,
            $age,
        );
    }

    /**
     * @return array<non-empty-string, string>
     */
    private static function consumerAttributes(ConsumedMessage $message, string $consumerGroup): array
    {
        return [
            'messaging.destination.name' => $message->topic,
            'messaging.consumer.group.name' => $consumerGroup,
            'edb.message.type' => $message->headers['message-type'] ?? 'unknown',
        ];
    }
}
