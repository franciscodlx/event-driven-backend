<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use Messaging\RetryPolicy;
use Messaging\Support\Clock;
use Messaging\Transport\Producer;
use Psr\Log\LoggerInterface;

/**
 * Polls the outbox and forwards pending messages to the broker (at-least-once).
 *
 * A crash between "broker ack" and "mark published" re-sends the message on the next run;
 * consumers are idempotent (inbox), so duplicates are harmless by design.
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

            $report = $this->producer->send(array_map(
                static fn (OutboxRecord $record) => $record->toOutbound(),
                $records,
            ));

            $delivered = [];
            foreach ($records as $record) {
                $error = $report->errorFor($record->id);
                if ($error === null) {
                    $delivered[] = $record->id;

                    continue;
                }
                $this->scheduleRetry($record, $error);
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
            $this->logger->critical('Outbox message permanently failed; manual intervention required', $context);

            return;
        }

        $delayMs = $this->retryPolicy->delayMs($attempts);
        $retryAt = $this->clock->now()->modify(sprintf('+%d milliseconds', $delayMs));
        $this->store->markFailed($record->id, $error, $attempts, $retryAt);
        $this->logger->warning('Outbox publish failed; retry scheduled', $context + ['retryInMs' => $delayMs]);
    }
}
