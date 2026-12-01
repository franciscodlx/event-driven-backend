import type pg from 'pg';
import { withTransaction } from '../db/pg.js';
import type { Clock } from '../support.js';

export interface OutboxRecord {
  readonly sequence: string;
  readonly id: string;
  readonly topic: string;
  readonly key: string;
  readonly type: string;
  readonly payload: string;
  readonly attempts: number;
  /** W3C trace context captured when the row was written (empty if there was no active span). */
  readonly traceContext?: Readonly<Record<string, string>>;
}

export interface BatchSession {
  markPublished(ids: string[]): Promise<void>;
  /** `retryAt === null` marks the message as permanently failed. */
  markFailed(id: string, error: string, attempts: number, retryAt: Date | null): Promise<void>;
}

export interface OutboxStore {
  /**
   * Opens a transaction, takes the relay lock (one active relay per database, the rest are hot
   * standbys) and hands `work` the next publishable records in commit order.
   * Resolves to false when another relay holds the lock.
   */
  processBatch(
    limit: number,
    work: (records: OutboxRecord[], session: BatchSession) => Promise<void>,
  ): Promise<boolean>;
  prunePublished(before: Date): Promise<number>;
}

/** Point-in-time health of an outbox table (sampled by the `edb.outbox.*` gauges). */
export interface OutboxStats {
  /** Messages waiting to be published, including the ones scheduled for a retry. */
  pending: number;
  /** Messages that exhausted their retries and need manual intervention. */
  failed: number;
  /** Age of the oldest pending message; 0 when there is none. Growing means the relay is stuck. */
  oldestPendingAgeSeconds: number;
}

export interface OutboxMonitor {
  stats(): Promise<OutboxStats>;
}

const RELAY_LOCK_ID = 7_270_001;

export class PgOutboxStore implements OutboxStore, OutboxMonitor {
  constructor(
    private readonly pool: pg.Pool,
    private readonly clock: Clock,
  ) {}

  processBatch(
    limit: number,
    work: (records: OutboxRecord[], session: BatchSession) => Promise<void>,
  ): Promise<boolean> {
    return withTransaction(this.pool, async (client) => {
      const lock = await client.query<{ locked: boolean }>('SELECT pg_try_advisory_xact_lock($1) AS locked', [
        RELAY_LOCK_ID,
      ]);
      if (!lock.rows[0]?.locked) return false;

      const now = this.clock.now();
      const { rows } = await client.query<OutboxRecord>(
        `SELECT o.sequence::text AS sequence, o.id, o.topic, o.message_key AS key, o.type, o.payload::text AS payload, o.attempts,
                COALESCE(o.trace_context, '{}'::jsonb) AS "traceContext"
           FROM outbox_messages o
          WHERE o.status = 'pending' AND o.available_at <= $1
            -- never overtake an earlier message of the same key that is waiting for a retry
            AND NOT EXISTS (
              SELECT 1 FROM outbox_messages b
               WHERE b.message_key = o.message_key AND b.sequence < o.sequence
                 AND b.status = 'pending' AND b.available_at > $1)
          ORDER BY o.sequence
          LIMIT $2`,
        [now, limit],
      );

      await work(rows, {
        markPublished: async (ids) => {
          if (ids.length === 0) return;
          await client.query(
            `UPDATE outbox_messages SET status = 'published', published_at = $2, last_error = NULL WHERE id = ANY($1::uuid[])`,
            [ids, this.clock.now()],
          );
        },
        markFailed: async (id, error, attempts, retryAt) => {
          await client.query(
            `UPDATE outbox_messages SET status = $2, attempts = $3, last_error = $4, available_at = $5 WHERE id = $1`,
            [id, retryAt ? 'pending' : 'failed', attempts, error.slice(0, 2000), retryAt ?? this.clock.now()],
          );
        },
      });
      return true;
    });
  }

  async stats(): Promise<OutboxStats> {
    const { rows } = await this.pool.query<{ pending: string; failed: string; oldest: Date | null }>(
      `SELECT COUNT(*) FILTER (WHERE status = 'pending') AS pending,
              COUNT(*) FILTER (WHERE status = 'failed')  AS failed,
              MIN(created_at) FILTER (WHERE status = 'pending') AS oldest
         FROM outbox_messages
        WHERE status IN ('pending', 'failed')`,
    );
    const row = rows[0];
    const oldest = row?.oldest ?? null;
    return {
      pending: Number(row?.pending ?? 0),
      failed: Number(row?.failed ?? 0),
      oldestPendingAgeSeconds: oldest ? Math.max(0, (this.clock.now().getTime() - oldest.getTime()) / 1000) : 0,
    };
  }

  async prunePublished(before: Date): Promise<number> {
    const result = await this.pool.query(
      `DELETE FROM outbox_messages WHERE status = 'published' AND published_at < $1`,
      [before],
    );
    return result.rowCount ?? 0;
  }
}
