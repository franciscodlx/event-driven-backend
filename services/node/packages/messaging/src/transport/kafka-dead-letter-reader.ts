import type { Kafka } from 'kafkajs';
import { v7 as uuidv7 } from 'uuid';
import type { DeadLetter, DeadLetterReader } from '../dlq/dead-letter-replayer.js';
import { decodeHeaders } from './kafka-consumer.js';

/**
 * Reads a DLQ topic from the beginning up to its current end (high watermark) with a throw-away
 * consumer group that commits nothing and is deleted afterwards, so reading has no side effects.
 */
export class KafkaDeadLetterReader implements DeadLetterReader {
  constructor(
    private readonly kafka: Kafka,
    private readonly timeoutMs = 30_000,
  ) {}

  async readAll(dlqTopic: string): Promise<DeadLetter[]> {
    const admin = this.kafka.admin();
    await admin.connect();
    try {
      // Last offset to read per partition (high watermark - 1); empty partitions are skipped.
      const pending = new Map<number, bigint>();
      for (const { partition, high, low } of await admin.fetchTopicOffsets(dlqTopic)) {
        if (BigInt(high) > BigInt(low)) pending.set(partition, BigInt(high) - 1n);
      }
      if (pending.size === 0) return [];

      const groupId = `ops-dlq-reader-${uuidv7()}`;
      try {
        return await this.consume(dlqTopic, groupId, pending);
      } finally {
        await admin.deleteGroups([groupId]).catch(() => undefined);
      }
    } finally {
      await admin.disconnect();
    }
  }

  private async consume(topic: string, groupId: string, pending: Map<number, bigint>): Promise<DeadLetter[]> {
    const consumer = this.kafka.consumer({ groupId, allowAutoTopicCreation: false });
    const letters: DeadLetter[] = [];
    try {
      await consumer.connect();
      await consumer.subscribe({ topics: [topic], fromBeginning: true });
      await new Promise<void>((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error(`Timed out reading ${topic}`)), this.timeoutMs);
        consumer
          .run({
            autoCommit: false,
            eachMessage: async ({ partition, message }) => {
              const last = pending.get(partition);
              if (last === undefined || BigInt(message.offset) > last) return;
              letters.push({
                topic,
                partition,
                offset: message.offset,
                key: message.key?.toString() ?? null,
                value: message.value?.toString() ?? '',
                headers: decodeHeaders(message.headers),
              });
              if (BigInt(message.offset) === last) pending.delete(partition);
              if (pending.size === 0) {
                clearTimeout(timer);
                resolve();
              }
            },
          })
          .catch(reject);
      });
    } finally {
      await consumer.disconnect();
    }
    return letters.sort((a, b) => a.partition - b.partition || Number(BigInt(a.offset) - BigInt(b.offset)));
  }
}
