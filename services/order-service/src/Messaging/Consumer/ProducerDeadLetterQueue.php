<?php

declare(strict_types=1);

namespace Messaging\Consumer;

use Messaging\Support\Clock;
use Messaging\Transport\OutboundMessage;
use Messaging\Transport\Producer;
use RuntimeException;
use Throwable;

/**
 * Publishes poison messages to "<topic>.dlq", keeping the original bytes and adding diagnostics
 * as headers so they can be inspected and replayed later.
 */
final readonly class ProducerDeadLetterQueue implements DeadLetterQueue
{
    public const string SUFFIX = '.dlq';

    public function __construct(
        private Producer $producer,
        private Clock $clock,
        private string $consumerName,
    ) {}

    public function park(ConsumedMessage $message, Throwable $reason, int $attempts): void
    {
        $id = $message->headers['message-id'] ?? sprintf('%s-%d-%d', $message->topic, $message->partition, $message->offset);

        $outbound = new OutboundMessage(
            id: $id,
            topic: $message->topic.self::SUFFIX,
            key: $message->key,
            value: $message->body,
            headers: $message->headers + [
                'dlq-original-topic' => $message->topic,
                'dlq-original-partition' => (string) $message->partition,
                'dlq-original-offset' => (string) $message->offset,
                'dlq-consumer' => $this->consumerName,
                'dlq-attempts' => (string) $attempts,
                'dlq-error-class' => $reason::class,
                'dlq-error-message' => mb_substr($reason->getMessage(), 0, 1000),
                'dlq-failed-at' => $this->clock->now()->format(DATE_RFC3339_EXTENDED),
            ],
        );

        $report = $this->producer->send([$outbound]);
        $error = $report->errorFor($id);
        if ($error !== null) {
            throw new RuntimeException(sprintf('Could not park message %s in DLQ: %s', $id, $error));
        }
    }
}
