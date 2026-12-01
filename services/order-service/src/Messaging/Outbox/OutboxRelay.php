<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use Messaging\Metrics\MessagingMetrics;
use Messaging\Metrics\RelayOutcome;
use Messaging\RetryPolicy;
use Messaging\Support\Clock;
use Messaging\Tracing\MessageTracing;
use Messaging\Transport\Producer;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;

/**
 * Polls the outbox and forwards pending messages to the broker (at-least-once).
 *
 * A crash between "broker ack" and "mark published" re-sends the message on the next run;
 * consumers are idempotent (inbox), so duplicates are harmless by design.
 *
 * Every record is published under a PRODUCER span that continues the trace stored with the row,
 * and that span's context travels in the Kafka headers to the consumer.
 */
final readonly class OutboxRelay
{
    public function __construct(
        private OutboxStore $store,
        private Producer $producer,
        private RetryPolicy $retryPolicy,
        private Clock $clock,
        private LoggerInterface $logger,
        private int $batchSize = 100,
        private ?MessageTracing $tracing = null,
        private ?MessagingMetrics $metrics = null,
    ) {}

    /**
     * @return int number of messages published in this run
     */
    public function relayOnce(): int
    {
        $published = 0;

        $this->store->processBatch($this->batchSize, function (array $records) use (&$published): void {
            if ($records === []) {
                return;
            }

            $tracing = $this->tracing ?? MessageTracing::disabled();
            /** @var array<string, SpanInterface> $spans */
            $spans = [];
            $outbound = [];
            foreach ($records as $record) {
                $spans[$record->id] = $span = $tracing->startSend($record);
                $outbound[] = $record->toOutbound($tracing->headersFor($span));
            }

            $report = $this->producer->send($outbound);

            $delivered = [];
            foreach ($records as $record) {
                $error = $report->errorFor($record->id);
                if ($error === null) {
                    $delivered[] = $record->id;
                    $this->metrics?->recordRelayed($record, RelayOutcome::Published);
                } else {
                    $spans[$record->id]->setStatus(StatusCode::STATUS_ERROR, $error);
                    $this->scheduleRetry($record, $error);
                }
                $spans[$record->id]->end();
            }

            $this->store->markPublished($delivered, $this->clock->now());
            $published = count($delivered);
        });

        return $published;
    }

    private function scheduleRetry(OutboxRecord $record, string $error): void
    {
        $attempts = $record->attempts + 1;
        $context = ['messageId' => $record->id, 'messageType' => $record->type, 'topic' => $record->topic, 'attempts' => $attempts, 'error' => $error];

        if (! $this->retryPolicy->canRetry($attempts)) {
            $this->store->markFailed($record->id, $error, $attempts, null);
            $this->metrics?->recordRelayed($record, RelayOutcome::Failed);
            $this->logger->critical('Outbox message permanently failed; manual intervention required', $context);

            return;
        }

        $delayMs = $this->retryPolicy->delayMs($attempts);
        $retryAt = $this->clock->now()->modify(sprintf('+%d milliseconds', $delayMs));
        $this->store->markFailed($record->id, $error, $attempts, $retryAt);
        $this->metrics?->recordRelayed($record, RelayOutcome::RetryScheduled);
        $this->logger->warning('Outbox publish failed; retry scheduled', $context + ['retryInMs' => $delayMs]);
    }
}
