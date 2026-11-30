<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Kafka;

use Messaging\Transport\DeliveryReport;
use Messaging\Transport\Producer;
use RdKafka\Exception as RdKafkaException;
use RdKafka\Message as RdKafkaMessage;
use RdKafka\Producer as RdProducer;

/**
 * Idempotent, acks=all producer. A batch is considered delivered only after every message has
 * received a positive delivery report; anything else is reported back as a failure.
 */
final class RdKafkaProducer implements Producer
{
    private ?RdProducer $producer = null;

    /** @var array<string, string|null> message id => null (acked) | error */
    private array $deliveries = [];

    public function __construct(
        private readonly KafkaConfig $config,
        private readonly int $flushTimeoutMs = 10_000,
    ) {}

    public function send(array $messages): DeliveryReport
    {
        $producer = $this->producer();
        $report = new DeliveryReport;
        $this->deliveries = [];

        foreach ($messages as $message) {
            try {
                $producer->newTopic($message->topic)->producev(
                    RD_KAFKA_PARTITION_UA,
                    0,
                    $message->value,
                    $message->key,
                    $message->headers,
                    0,
                    $message->id,
                );
            } catch (RdKafkaException $e) {
                $report->fail($message->id, $e->getMessage());
            }
            $producer->poll(0);
        }

        $producer->flush($this->flushTimeoutMs);

        foreach ($messages as $message) {
            if ($report->errorFor($message->id) !== null) {
                continue;
            }
            if (! array_key_exists($message->id, $this->deliveries)) {
                $report->fail($message->id, 'delivery not confirmed within flush timeout');
            } elseif ($this->deliveries[$message->id] !== null) {
                $report->fail($message->id, $this->deliveries[$message->id]);
            }
        }

        return $report;
    }

    private function producer(): RdProducer
    {
        if ($this->producer !== null) {
            return $this->producer;
        }

        $conf = $this->config->toConf();
        // Same partitioner as the Java client / KafkaJS default: a key maps to the same partition
        // no matter which stack produces it.
        $conf->set('partitioner', 'murmur2_random');
        $conf->set('enable.idempotence', 'true');   // no duplicates/reordering caused by producer retries
        $conf->set('acks', 'all');
        // gzip is the only codec KafkaJS (Node consumers) decodes without native plugins.
        $conf->set('compression.type', 'gzip');
        $conf->set('linger.ms', '5');
        $conf->set('message.timeout.ms', '15000');
        $conf->setDrMsgCb(function (RdProducer $kafka, RdKafkaMessage $message): void {
            $id = $message->opaque ?? ($message->headers['message-id'] ?? null);
            if (! is_string($id)) {
                return;
            }
            $this->deliveries[$id] = $message->err === RD_KAFKA_RESP_ERR_NO_ERROR ? null : $message->errstr();
        });

        return $this->producer = new RdProducer($conf);
    }
}
