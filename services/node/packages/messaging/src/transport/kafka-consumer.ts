import type { Consumer, IHeaders, Kafka } from 'kafkajs';
import type { Logger } from 'pino';
import type { MessageConsumer } from '../consumer/message-consumer.js';

export const decodeHeaders = (headers: IHeaders | undefined): Record<string, string> =>
  Object.fromEntries(
    Object.entries(headers ?? {}).flatMap(([name, value]) => {
      const first = Array.isArray(value) ? value[0] : value;
      return first === undefined ? [] : [[name, first.toString()]];
    }),
  );

/**
 * Feeds a MessageConsumer from a consumer group (at-least-once): an offset is committed only after its
 * message was processed, deduplicated or parked — in the background, batched (see `run`).
 */
export class KafkaConsumerRunner {
  private readonly consumer: Consumer;

  constructor(
    kafka: Kafka,
    private readonly options: {
      groupId: string;
      topics: string[];
      onCrash: (error: Error) => void;
      /**
       * Failover time of a crashed member: its partitions stay assigned until this expires. Keep it
       * well below the saga step timeout (ADR-0009). Retries heartbeat in between, so it is not a
       * limit on handler duration.
       */
      sessionTimeoutMs?: number;
      /**
       * Partitions processed in parallel. Each partition stays sequential, so per-key (per-order)
       * ordering holds; default 3 = partitions per topic (ADR-0011).
       */
      partitionsConsumedConcurrently?: number;
      /** Offsets of processed messages are committed at most this often (or every 100 messages). */
      commitIntervalMs?: number;
    },
    private readonly pipeline: MessageConsumer,
    private readonly logger: Logger,
  ) {
    const sessionTimeout = options.sessionTimeoutMs ?? 10_000;
    this.consumer = kafka.consumer({
      groupId: options.groupId,
      allowAutoTopicCreation: false,
      sessionTimeout,
      heartbeatInterval: Math.max(1_000, Math.floor(sessionTimeout / 3)),
    });
  }

  async start(): Promise<void> {
    const { consumer } = this;
    consumer.on(consumer.events.CRASH, ({ payload }) => {
      this.logger.error({ err: payload.error, restart: payload.restart }, 'Kafka consumer crashed');
      // KafkaJS restarts by itself on retriable errors; otherwise fail fast and let the orchestrator restart us.
      if (!payload.restart) this.options.onCrash(payload.error);
    });

    await consumer.connect();
    await consumer.subscribe({ topics: this.options.topics, fromBeginning: true });
    await consumer.run({
      // At-least-once still: KafkaJS only commits offsets of messages whose handler resolved. Committing
      // in the background instead of once per message removes a network round trip from every message;
      // after a crash, the few re-delivered messages are dropped by the inbox (ADR-0003, ADR-0011).
      autoCommit: true,
      autoCommitInterval: this.options.commitIntervalMs ?? 1_000,
      autoCommitThreshold: 100,
      partitionsConsumedConcurrently: this.options.partitionsConsumedConcurrently ?? 3,
      eachMessage: async ({ topic, partition, message, heartbeat }) => {
        await this.pipeline.process(
          {
            topic,
            partition,
            offset: message.offset,
            key: message.key?.toString() ?? null,
            body: message.value?.toString() ?? '',
            headers: decodeHeaders(message.headers),
          },
          heartbeat,
        );
      },
    });
    this.logger.info({ groupId: this.options.groupId, topics: this.options.topics }, 'Kafka consumer started');
  }

  stop(): Promise<void> {
    return this.consumer.disconnect();
  }
}
