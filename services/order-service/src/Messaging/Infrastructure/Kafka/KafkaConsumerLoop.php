<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Kafka;

use Closure;
use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\MessageConsumer;
use Messaging\Telemetry\TelemetryFlusher;
use Psr\Log\LoggerInterface;
use RdKafka\KafkaConsumer;
use RdKafka\Message as RdKafkaMessage;

/**
 * Drives a MessageConsumer from a Kafka consumer group with manual commits (at-least-once):
 * the offset is committed only after the message was processed, deduplicated or parked.
 *
 * If processing throws (e.g. DLQ unreachable) the loop crashes on purpose; the supervisor restarts
 * the process and consumption resumes from the last committed offset.
 */
final readonly class KafkaConsumerLoop
{
    public function __construct(
        private KafkaConfig $config,
        private string $groupId,
        private MessageConsumer $consumer,
        private LoggerInterface $logger,
        private TelemetryFlusher $telemetry,
        private int $pollTimeoutMs = 1000,
        private int $sessionTimeoutMs = 10_000,
    ) {}

    /**
     * @param  list<string>  $topics
     * @param  Closure(): bool  $shouldStop
     */
    public function run(array $topics, Closure $shouldStop): void
    {
        $conf = $this->config->toConf();
        $conf->set('group.id', $this->groupId);
        $conf->set('enable.auto.commit', 'false');
        $conf->set('auto.offset.reset', 'earliest');
        $conf->set('enable.partition.eof', 'false');
        // Failover time of a crashed member (heartbeats run on librdkafka's own thread).
        $conf->set('session.timeout.ms', (string) $this->sessionTimeoutMs);
        $conf->set('heartbeat.interval.ms', (string) max(1000, intdiv($this->sessionTimeoutMs, 3)));

        $kafka = new KafkaConsumer($conf);
        $kafka->subscribe($topics);
        $this->logger->info('Kafka consumer started', ['group' => $this->groupId, 'topics' => $topics]);

        try {
            while (! $shouldStop()) {
                $record = $kafka->consume($this->pollTimeoutMs);

                match ($record->err) {
                    RD_KAFKA_RESP_ERR_NO_ERROR => $this->handle($kafka, $record),
                    // Idle: export buffered spans now instead of waiting for the next busy period.
                    RD_KAFKA_RESP_ERR__TIMED_OUT, RD_KAFKA_RESP_ERR__PARTITION_EOF => $this->telemetry->flushTraces(),
                    default => $this->logger->error('Kafka consume error', ['error' => $record->errstr(), 'code' => $record->err]),
                };
                $this->telemetry->tick();
            }
        } finally {
            $this->telemetry->flush();
            $kafka->close();
            $this->logger->info('Kafka consumer stopped', ['group' => $this->groupId]);
        }
    }

    private function handle(KafkaConsumer $kafka, RdKafkaMessage $record): void
    {
        $this->consumer->process(new ConsumedMessage(
            topic: (string) $record->topic_name,
            partition: (int) $record->partition,
            offset: (int) $record->offset,
            key: $record->key,
            body: (string) $record->payload,
            headers: array_map('strval', $record->headers ?? []),
        ));

        // Commits the consumed position of every assigned partition, asynchronously. This loop handles one
        // message at a time, so everything consumed is already processed: still at-least-once. If the
        // process dies before the commit lands, messages are redelivered and the inbox drops them
        // (ADR-0003, ADR-0011). A synchronous commit per message capped throughput.
        $kafka->commitAsync();
    }
}
