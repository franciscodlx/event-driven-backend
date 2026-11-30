import type pg from 'pg';
import { withTransaction } from '../db/pg.js';
import { PgOutboxWriter } from '../outbox/outbox.js';
import type { Clock } from '../support.js';
import type { TransactionRunner } from './types.js';

export const pgTransactionRunner =
  (pool: pg.Pool, clock: Clock): TransactionRunner =>
  (work) =>
    withTransaction(pool, (client) => work({ db: client, outbox: new PgOutboxWriter(client, clock) }));
