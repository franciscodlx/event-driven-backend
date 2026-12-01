export * from './errors.js';
export * from './support.js';
export * from './envelope.js';
export * from './retry-policy.js';
export * from './tracing.js';
export * from './metrics.js';
export * from './upcasters.js';
export * from './db/pg.js';
export * from './db/migrator.js';
export * from './outbox/outbox.js';
export * from './outbox/outbox-store.js';
export * from './outbox/outbox-relay.js';
export * from './inbox/inbox.js';
export * from './consumer/types.js';
export * from './consumer/handler-map.js';
export * from './consumer/dead-letter-queue.js';
export * from './consumer/message-consumer.js';
export * from './consumer/pg-transaction.js';
export * from './dlq/dead-letter-replayer.js';
export * from './transport/producer.js';
export * from './transport/kafka.js';
export * from './transport/kafka-producer.js';
export * from './transport/kafka-consumer.js';
export * from './transport/kafka-dead-letter-reader.js';
export * from './runtime/logger.js';
export * from './runtime/lifecycle.js';
export * from './runtime/config.js';

import { fileURLToPath } from 'node:url';

/** Directory holding the toolkit's own SQL migrations (outbox + inbox tables). */
export const messagingMigrationsDir = fileURLToPath(new URL('../migrations', import.meta.url));
