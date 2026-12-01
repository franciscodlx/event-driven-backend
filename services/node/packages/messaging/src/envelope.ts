import { z, type ZodType } from 'zod';
import { InvalidPayloadError, MalformedMessageError } from './errors.js';
import type { Clock, IdGenerator } from './support.js';

/**
 * Message envelope shared by every service (see contracts/README.md). Kafka sees its JSON as the
 * record value and `aggregateId` as the record key, which keeps per-aggregate ordering.
 */
export interface Message<P = Record<string, unknown>> {
  readonly id: string;
  readonly type: string;
  readonly version: number;
  readonly source: string;
  readonly occurredAt: string;
  readonly aggregateId: string;
  readonly correlationId: string;
  readonly causationId: string | null;
  readonly payload: P;
}

const envelopeSchema = z.object({
  id: z.string().uuid(),
  type: z.string().min(1),
  version: z.number().int().positive(),
  source: z.string().min(1),
  occurredAt: z.string().datetime({ offset: true }),
  aggregateId: z.string().min(1),
  correlationId: z.string().min(1),
  causationId: z
    .string()
    .nullish()
    .transform((value) => value ?? null),
  payload: z.record(z.unknown()),
});

export function decodeMessage(raw: string): Message {
  let json: unknown;
  try {
    json = JSON.parse(raw);
  } catch (error) {
    throw new MalformedMessageError(`invalid JSON: ${(error as Error).message}`);
  }
  const result = envelopeSchema.safeParse(json);
  if (!result.success) {
    throw new MalformedMessageError(`invalid envelope: ${result.error.issues.map((i) => i.path.join('.')).join(', ')}`);
  }
  return result.data;
}

export const encodeMessage = (message: Message<unknown>): string => JSON.stringify(message);

/** Validates a message payload against its contract; violations are not retryable. */
export function parsePayload<T>(schema: ZodType<T>, message: Message): T {
  const result = schema.safeParse(message.payload);
  if (!result.success) {
    const fields = result.error.issues.map((i) => `${i.path.join('.')}: ${i.message}`).join('; ');
    throw new InvalidPayloadError(`${message.type} has an invalid payload (${fields})`);
  }
  return result.data;
}

export const logContextOf = (message: Message<unknown>) => ({
  messageId: message.id,
  messageType: message.type,
  correlationId: message.correlationId,
  causationId: message.causationId,
});

/** Builds envelopes with ids, timestamps and causal metadata filled in consistently. */
export class MessageFactory {
  constructor(
    private readonly source: string,
    private readonly ids: IdGenerator,
    private readonly clock: Clock,
  ) {}

  create<P extends object>(
    type: string,
    aggregateId: string,
    payload: P,
    causedBy?: Message<unknown>,
    version = 1,
  ): Message<P> {
    return {
      id: this.ids.generate(),
      type,
      version,
      source: this.source,
      occurredAt: this.clock.now().toISOString(),
      aggregateId,
      correlationId: causedBy?.correlationId ?? aggregateId,
      causationId: causedBy?.id ?? null,
      payload,
    };
  }
}
