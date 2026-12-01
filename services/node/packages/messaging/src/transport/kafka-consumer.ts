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
 * Feeds a MessageConsumer from a consumer group with manual commits (at-least-once): the offset
 * is committed only after the message was processed, deduplicated or parked.
 */
export class KafkaConsumerRunner {
  private readonly consumer: Consumer;

  constructor(
    kafka: Kafka,
    private readonly options: { groupId: string; topics: string[]; onCrash: (error: Error) => void },
    private readonly pipeline: MessageConsumer,
    private readonly logger: Logger,
  ) {
    this.consumer = kafka.consumer({ groupId: options.groupId, allowAutoTopicCreation: false, sessionTimeout: 30_000 });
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
      autoCommit: false,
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
        await consumer.commitOffsets([{ topic, partition, offset: (BigInt(message.offset) + 1n).toString() }]);
      },
    });
    this.logger.info({ groupId: this.options.groupId, topics: this.options.topics }, 'Kafka consumer started');
  }

  stop(): Promise<void> {
    return this.consumer.disconnect();
  }
}
