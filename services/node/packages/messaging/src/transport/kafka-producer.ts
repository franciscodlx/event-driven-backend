import { Partitioners, type Kafka, type Producer as KafkaJsProducer } from 'kafkajs';
import { errorMessage } from '../errors.js';
import type { DeliveryFailures, OutboundMessage, Producer } from './producer.js';

/**
 * acks=all producer with a single in-flight request, so broker-side ordering per partition holds
 * across retries. Retries are bounded (the outbox relay owns long-term retrying); KafkaJS'
 * idempotent mode would require unbounded retries, and possible duplicates are already absorbed
 * by every consumer's inbox.
 * Messages are sent sequentially; once a key fails, its later messages in the batch are held back
 * so they can never overtake it.
 */
export class KafkaProducer implements Producer {
  private readonly producer: KafkaJsProducer;

  constructor(kafka: Kafka) {
    this.producer = kafka.producer({
      maxInFlightRequests: 1,
      allowAutoTopicCreation: false,
      createPartitioner: Partitioners.DefaultPartitioner, // murmur2, same as Java/librdkafka murmur2_random
    });
  }

  connect(): Promise<void> {
    return this.producer.connect();
  }

  disconnect(): Promise<void> {
    return this.producer.disconnect();
  }

  async send(messages: readonly OutboundMessage[]): Promise<DeliveryFailures> {
    const failures: DeliveryFailures = new Map();
    const failedKeys = new Set<string>();

    for (const message of messages) {
      const orderingKey = `${message.topic}|${message.key ?? ''}`;
      if (failedKeys.has(orderingKey)) {
        failures.set(message.id, 'held back: an earlier message with the same key failed');
        continue;
      }
      try {
        await this.producer.send({
          topic: message.topic,
          acks: -1,
          messages: [{ key: message.key, value: message.value, headers: { ...message.headers } }],
        });
      } catch (error) {
        failures.set(message.id, errorMessage(error));
        failedKeys.add(orderingKey);
      }
    }
    return failures;
  }
}
