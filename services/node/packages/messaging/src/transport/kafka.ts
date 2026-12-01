import { Kafka, logLevel, type LogEntry, type logCreator } from 'kafkajs';
import { readFileSync } from 'node:fs';
import type { Logger } from 'pino';

/** TLS + SASL/PLAIN credentials of this service's Kafka principal (ADR-0010). */
export interface KafkaSecurity {
  username: string;
  password: string;
  /** PEM file of the CA that signed the broker certificates. */
  caFile: string;
}

const levels: Record<number, 'error' | 'warn' | 'info' | 'debug'> = {
  [logLevel.ERROR]: 'error',
  [logLevel.WARN]: 'warn',
  [logLevel.INFO]: 'info',
  [logLevel.DEBUG]: 'debug',
};

/** Routes KafkaJS internal logs through the service's structured logger. */
const pinoLogCreator =
  (logger: Logger): logCreator =>
  () =>
  ({ level, namespace, log }: LogEntry) => {
    const { message, ...extra } = log;
    logger[levels[level] ?? 'info']({ kafka: namespace, ...extra }, message);
  };

export function createKafka(options: {
  clientId: string;
  brokers: string[];
  logger: Logger;
  security?: KafkaSecurity | undefined;
}): Kafka {
  const { security } = options;
  return new Kafka({
    clientId: options.clientId,
    brokers: options.brokers,
    // Broker certificates are verified against our CA (hostname included); no plaintext fallback.
    ...(security && {
      ssl: { ca: [readFileSync(security.caFile, 'utf8')], rejectUnauthorized: true },
      sasl: { mechanism: 'plain' as const, username: security.username, password: security.password },
    }),
    logLevel: logLevel.WARN,
    logCreator: pinoLogCreator(options.logger.child({ component: 'kafkajs' })),
    retry: { initialRetryTime: 300, retries: 10 },
  });
}
