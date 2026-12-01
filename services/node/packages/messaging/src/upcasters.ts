import type { Message } from './envelope.js';
import { NonRetryableError } from './errors.js';

type Payload = Record<string, unknown>;
/** Upgrades a payload from version `n` to `n + 1`. Must be pure: replays and redeliveries run it again. */
export type Upcast = (payload: Payload, message: Message) => Payload;

/** The message is newer than this consumer understands: park it, upgrade the consumer, replay the DLQ. */
export class UnsupportedMessageVersionError extends NonRetryableError {
  override readonly name = 'UnsupportedMessageVersionError';
}

/**
 * Chain of payload upgrades per message type (ADR-0008, iteration 4). Consumers keep accepting old
 * versions — in-flight, retried or replayed from a DLQ — while handlers only know the latest one.
 */
export class Upcasters {
  private readonly chains = new Map<string, Map<number, Upcast>>();

  register(type: string, fromVersion: number, upcast: Upcast): this {
    const chain = this.chains.get(type) ?? new Map<number, Upcast>();
    chain.set(fromVersion, upcast);
    this.chains.set(type, chain);
    return this;
  }

  /** Latest version reachable for `type` (1 when it never had a breaking change). */
  latest(type: string): number {
    const versions = [...(this.chains.get(type)?.keys() ?? [])];
    return versions.length === 0 ? 1 : Math.max(...versions) + 1;
  }

  upcast(message: Message): Message {
    const latest = this.latest(message.type);
    if (message.version > latest) {
      throw new UnsupportedMessageVersionError(
        `${message.type} v${message.version} is newer than the latest supported v${latest}`,
      );
    }
    let current = message;
    while (current.version < latest) {
      const step = this.chains.get(current.type)?.get(current.version);
      if (!step) throw new UnsupportedMessageVersionError(`no upcaster for ${current.type} v${current.version}`);
      current = { ...current, version: current.version + 1, payload: step(current.payload, current) };
    }
    return current;
  }
}
