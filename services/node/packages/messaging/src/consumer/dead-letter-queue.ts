import { errorMessage } from '../errors.js';
import type { Clock } from '../support.js';
import type { Producer } from '../transport/producer.js';
import type { ConsumedMessage } from './types.js';

export interface DeadLetterQueue {
  /** Must reject if the message could not be parked, so its offset is not committed. */
  park(message: ConsumedMessage, reason: unknown, attempts: number): Promise<void>;
}

export const DLQ_SUFFIX = '.dlq';

/** Publishes poison messages to "<topic>.dlq" with the original bytes plus diagnostic headers. */
export class ProducerDeadLetterQueue implements DeadLetterQueue {
  constructor(
    private readonly producer: Producer,
    private readonly clock: Clock,
    private readonly consumerName: string,
  ) {}

  async park(message: ConsumedMessage, reason: unknown, attempts: number): Promise<void> {
    const id = message.headers['message-id'] ?? `${message.topic}-${message.partition}-${message.offset}`;
    const failures = await this.producer.send([
      {
        id,
        topic: `${message.topic}${DLQ_SUFFIX}`,
        key: message.key,
        value: message.body,
        headers: {
          ...message.headers,
          'dlq-original-topic': message.topic,
          'dlq-original-partition': String(message.partition),
          'dlq-original-offset': message.offset,
          'dlq-consumer': this.consumerName,
          'dlq-attempts': String(attempts),
          'dlq-error-class': reason instanceof Error ? reason.name : typeof reason,
          'dlq-error-message': errorMessage(reason).slice(0, 1000),
          'dlq-failed-at': this.clock.now().toISOString(),
        },
      },
    ]);
    const failure = failures.get(id);
    if (failure !== undefined) throw new Error(`Could not park message ${id} in DLQ: ${failure}`);
  }
}
