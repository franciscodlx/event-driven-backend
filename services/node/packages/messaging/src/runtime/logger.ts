import { trace } from '@opentelemetry/api';
import pino, { type Logger } from 'pino';

/** Ids of the active span, so every log line can be joined with its trace (same fields as PHP). */
const traceFields = (): Record<string, string> => {
  const ctx = trace.getActiveSpan()?.spanContext();
  return ctx && trace.isSpanContextValid(ctx) ? { traceId: ctx.traceId, spanId: ctx.spanId } : {};
};

/**
 * JSON logs with the service name (and active trace ids) on every line (12-factor). Services log
 * to stdout (fd 1); CLIs pass fd 2 so stdout stays reserved for their output.
 */
export const createLogger = (service: string, level = process.env.LOG_LEVEL ?? 'info', fd: 1 | 2 = 1): Logger =>
  pino(
    { level, base: { service }, timestamp: pino.stdTimeFunctions.isoTime, mixin: traceFields },
    pino.destination({ fd, sync: fd === 2 }),
  );

export type { Logger } from 'pino';
