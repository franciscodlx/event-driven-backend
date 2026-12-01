import {
  context,
  propagation,
  SpanKind,
  SpanStatusCode,
  trace,
  type Context,
  type Span,
  type TextMapPropagator,
  type Tracer,
} from '@opentelemetry/api';
import type { ConsumedMessage } from './consumer/types.js';
import type { OutboxRecord } from './outbox/outbox-store.js';

export type TraceCarrier = Record<string, string>;

/**
 * Carries W3C trace context across the asynchronous hops of the kit (same model as the PHP
 * `Messaging\Tracing\MessageTracing`):
 *
 *   active span ──captureContext()──▶ outbox row ──startSend()──▶ Kafka headers ──process()──▶ handler
 *
 * Only `@opentelemetry/api` is used: without an SDK registered (see `@edb/telemetry`) every call is
 * a no-op. Tracer and propagator are resolved lazily so the SDK may be registered after import.
 */
export class MessageTracing {
  constructor(
    private readonly tracerOf: () => Tracer = () => trace.getTracer('edb.messaging'),
    private readonly propagator: () => TextMapPropagator = () => propagationApi,
  ) {}

  /** Serialised context of the active span, to be stored with an outbox row. */
  captureContext(ctx: Context = context.active()): TraceCarrier {
    const carrier: TraceCarrier = {};
    this.propagator().inject(ctx, carrier, defaultSetter);
    return carrier;
  }

  /** PRODUCER span for one outbox record, child of the context captured when it was written. */
  startSend(record: OutboxRecord): Span {
    const parent = this.propagator().extract(context.active(), record.traceContext ?? {}, defaultGetter);
    return this.tracerOf().startSpan(
      `send ${record.topic}`,
      {
        kind: SpanKind.PRODUCER,
        attributes: {
          'messaging.system': 'kafka',
          'messaging.operation.type': 'send',
          'messaging.destination.name': record.topic,
          'messaging.message.id': record.id,
          'messaging.kafka.message.key': record.key,
          'edb.message.type': record.type,
          'edb.outbox.attempt': record.attempts + 1,
        },
      },
      parent,
    );
  }

  /** Headers that make `span` the parent of whatever consumes the record. */
  headersFor(span: Span): TraceCarrier {
    return this.captureContext(trace.setSpan(context.active(), span));
  }

  /**
   * Runs `work` inside a CONSUMER span that continues the trace carried in the record headers.
   * The span is active during `work`, so messages written to the outbox join the same trace.
   */
  async process<T>(raw: ConsumedMessage, consumerGroup: string, work: (span: Span) => Promise<T>): Promise<T> {
    const parent = this.propagator().extract(context.active(), raw.headers, defaultGetter);
    const span = this.tracerOf().startSpan(
      `process ${raw.topic}`,
      {
        kind: SpanKind.CONSUMER,
        attributes: {
          'messaging.system': 'kafka',
          'messaging.operation.type': 'process',
          'messaging.destination.name': raw.topic,
          'messaging.destination.partition.id': String(raw.partition),
          'messaging.kafka.offset': Number(raw.offset),
          'messaging.consumer.group.name': consumerGroup,
          ...(raw.headers['message-id'] ? { 'messaging.message.id': raw.headers['message-id'] } : {}),
          ...(raw.key ? { 'messaging.kafka.message.key': raw.key } : {}),
          ...(raw.headers['message-type'] ? { 'edb.message.type': raw.headers['message-type'] } : {}),
        },
      },
      parent,
    );
    try {
      return await context.with(trace.setSpan(parent, span), () => work(span));
    } catch (error) {
      markFailed(span, error);
      throw error;
    } finally {
      span.end();
    }
  }
}

export const markFailed = (span: Span, error: unknown, message?: string): void => {
  if (error instanceof Error) span.recordException(error);
  span.setStatus({
    code: SpanStatusCode.ERROR,
    message: message ?? (error instanceof Error ? error.message : String(error)),
  });
};

/** Delegates to whatever propagator is globally registered at call time. */
const propagationApi: TextMapPropagator = {
  inject: (ctx, carrier, setter) => propagation.inject(ctx, carrier, setter),
  extract: (ctx, carrier, getter) => propagation.extract(ctx, carrier, getter),
  fields: () => propagation.fields(),
};

const defaultSetter = {
  set: (carrier: TraceCarrier, key: string, value: string) => {
    carrier[key] = value;
  },
};

const defaultGetter = {
  keys: (carrier: Readonly<TraceCarrier>) => Object.keys(carrier),
  get: (carrier: Readonly<TraceCarrier>, key: string) => carrier[key],
};
