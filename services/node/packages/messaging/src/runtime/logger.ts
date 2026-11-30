import pino, { type Logger } from 'pino';

/** JSON logs to stdout with the service name on every line (12-factor). */
export const createLogger = (service: string, level = process.env.LOG_LEVEL ?? 'info'): Logger =>
  pino({ level, base: { service }, timestamp: pino.stdTimeFunctions.isoTime });

export type { Logger } from 'pino';
