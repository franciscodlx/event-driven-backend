import { Kafka, logLevel, type LogEntry, type logCreator } from 'kafkajs';
import type { Logger } from 'pino';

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

export function createKafka(options: { clientId: string; brokers: string[]; logger: Logger }): Kafka {
  return new Kafka({
    clientId: options.clientId,
    brokers: options.brokers,
    logLevel: logLevel.WARN,
    logCreator: pinoLogCreator(options.logger.child({ component: 'kafkajs' })),
    retry: { initialRetryTime: 300, retries: 10 },
  });
}
