import type { Queryable } from '../db/pg.js';
import { encodeMessage, type Message } from '../envelope.js';
import type { Clock } from '../support.js';

/**
 * Write side of the transactional outbox. Always call it with the transaction client that also
 * changes business state, so both are committed or rolled back together.
 */
export interface OutboxWriter {
  add(topic: string, message: Message<unknown>): Promise<void>;
}

export class PgOutboxWriter implements OutboxWriter {
  constructor(
    private readonly db: Queryable,
    private readonly clock: Clock,
  ) {}

  async add(topic: string, message: Message<unknown>): Promise<void> {
    const now = this.clock.now();
    await this.db.query(
      `INSERT INTO outbox_messages (id, topic, message_key, type, payload, available_at, created_at)
       VALUES ($1, $2, $3, $4, $5, $6, $6)`,
      [message.id, topic, message.aggregateId, message.type, encodeMessage(message), now],
    );
  }
}
