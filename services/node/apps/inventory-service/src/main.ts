import {
  createKafka,
  createLogger,
  createPool,
  handleShutdown,
  kafkaSecurity,
  HandlerMap,
  KafkaConsumerRunner,
  KafkaProducer,
  MessageConsumer,
  MessageFactory,
  MessagingMetrics,
  messagingMigrationsDir,
  migrate,
  OutboxRelay,
  PgInbox,
  PgOutboxStore,
  type Queryable,
  pgTransactionRunner,
  ProducerDeadLetterQueue,
  RetryPolicy,
  systemClock,
  uuidV7Generator,
} from '@edb/messaging';
import { fileURLToPath } from 'node:url';
import { MessageTypes, Topics } from './application/contract.js';
import { ReleaseStockHandler, ReserveStockHandler } from './application/stock-handlers.js';
import { readConfig } from './config.js';
import { buildHttpServer } from './infrastructure/http.js';
import { PgReservationRepository, PgStockRepository } from './infrastructure/pg-repositories.js';

const SERVICE = 'inventory-service';

/** Composition root: the only place that knows about concrete adapters. */
async function main(): Promise<void> {
  const config = readConfig();
  const logger = createLogger(SERVICE);
  const clock = systemClock;
  const consumerName = config.KAFKA_CONSUMER_GROUP ?? SERVICE;

  const pool = createPool(config.DATABASE_URL);
  await migrate(
    pool,
    [
      { namespace: 'messaging', dir: messagingMigrationsDir },
      { namespace: 'inventory', dir: fileURLToPath(new URL('../migrations', import.meta.url)) },
    ],
    logger,
  );

  const metrics = new MessagingMetrics();
  const outboxStore = new PgOutboxStore(pool, clock);
  metrics.observeOutbox(outboxStore, logger); // this process runs the relay: it owns the backlog gauges

  const kafka = createKafka({
    clientId: SERVICE,
    brokers: config.KAFKA_BROKERS,
    logger,
    security: kafkaSecurity(config),
  });
  const producer = new KafkaProducer(kafka);
  await producer.connect();

  const deps = {
    stock: (db: Queryable) => new PgStockRepository(db),
    reservations: (db: Queryable) => new PgReservationRepository(db),
    messages: new MessageFactory(SERVICE, uuidV7Generator, clock),
    ids: uuidV7Generator,
    clock,
    logger,
  };
  const handlers = new HandlerMap()
    .register(MessageTypes.reserveStock, new ReserveStockHandler(deps))
    .register(MessageTypes.releaseStock, new ReleaseStockHandler(deps));

  const consumer = new KafkaConsumerRunner(
    kafka,
    {
      groupId: consumerName,
      topics: [Topics.inventoryCommands],
      onCrash: () => process.exit(1),
      sessionTimeoutMs: config.KAFKA_SESSION_TIMEOUT_MS,
      partitionsConsumedConcurrently: config.KAFKA_PARTITIONS_CONCURRENCY,
      commitIntervalMs: config.KAFKA_COMMIT_INTERVAL_MS,
    },
    new MessageConsumer({
      consumerName,
      handlers,
      inbox: new PgInbox(),
      transaction: pgTransactionRunner(pool, clock),
      retryPolicy: new RetryPolicy({
        maxAttempts: config.CONSUMER_MAX_ATTEMPTS,
        initialDelayMs: config.CONSUMER_INITIAL_DELAY_MS,
        maxDelayMs: 5_000,
      }),
      deadLetters: new ProducerDeadLetterQueue(producer, clock, consumerName),
      logger,
      metrics,
    }),
    logger,
  );

  const relay = new OutboxRelay(
    outboxStore,
    producer,
    new RetryPolicy({ maxAttempts: config.OUTBOX_MAX_ATTEMPTS, initialDelayMs: 1_000, maxDelayMs: 60_000 }),
    clock,
    logger.child({ component: 'outbox-relay' }),
    { pollIntervalMs: config.OUTBOX_POLL_INTERVAL_MS, metrics },
  );

  const http = buildHttpServer(pool);
  await http.listen({ host: '0.0.0.0', port: config.HTTP_PORT });
  relay.start();
  await consumer.start();
  logger.info({ port: config.HTTP_PORT }, `${SERVICE} ready`);

  handleShutdown(logger, [
    { name: 'db-pool', stop: () => pool.end() },
    { name: 'producer', stop: () => producer.disconnect() },
    { name: 'http', stop: () => http.close() },
    { name: 'outbox-relay', stop: () => relay.stop() },
    { name: 'consumer', stop: () => consumer.stop() },
  ]);
}

main().catch((error: unknown) => {
  createLogger(SERVICE).fatal({ err: error }, 'Failed to start');
  process.exit(1);
});
