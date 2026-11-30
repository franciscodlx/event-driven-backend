import type { Queryable } from '../db/pg.js';

/**
 * Idempotent-consumer store. Called with the handler's transaction client, so "processed" is
 * recorded atomically with the side effects and forgotten if they roll back.
 */
export interface Inbox {
  /** Resolves to false when this consumer already processed the message. */
  markAsProcessed(db: Queryable, messageId: string, consumer: string): Promise<boolean>;
}

export class PgInbox implements Inbox {
  async markAsProcessed(db: Queryable, messageId: string, consumer: string): Promise<boolean> {
    // ON CONFLICT DO NOTHING never aborts the surrounding transaction.
    const result = await db.query(
      'INSERT INTO inbox_messages (message_id, consumer) VALUES ($1, $2) ON CONFLICT DO NOTHING',
      [messageId, consumer],
    );
    return result.rowCount === 1;
  }
}
