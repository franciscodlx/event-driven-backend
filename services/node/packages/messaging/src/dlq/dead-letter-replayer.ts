import type { Clock } from '../support.js';
import { DLQ_SUFFIX } from '../consumer/dead-letter-queue.js';
import type { Producer } from '../transport/producer.js';

/** A record as stored in a "<topic>.dlq" topic (see ProducerDeadLetterQueue). */
export interface DeadLetter {
  readonly topic: string;
  readonly partition: number;
  readonly offset: string;
  readonly key: string | null;
  readonly value: string;
  readonly headers: Readonly<Record<string, string>>;
}

export interface DeadLetterReader {
  /** Every record currently in the DLQ topic, in partition/offset order. */
  readAll(dlqTopic: string): Promise<DeadLetter[]>;
}

/** Which dead letters to act on. Criteria are OR-ed; an empty selector matches nothing. */
export interface DeadLetterSelector {
  readonly ids?: readonly string[];
  readonly keys?: readonly string[];
  readonly types?: readonly string[];
  readonly all?: boolean;
}

export interface DeadLetterSummary {
  readonly messageId: string | null;
  readonly type: string | null;
  readonly key: string | null;
  readonly originalTopic: string;
  readonly consumer: string | null;
  readonly attempts: number | null;
  readonly error: string | null;
  readonly failedAt: string | null;
  readonly replayCount: number;
  readonly dlqOffset: string;
  readonly dlqPartition: number;
}

export interface ReplayResult {
  readonly replayed: DeadLetterSummary[];
  readonly failed: { summary: DeadLetterSummary; error: string }[];
}

export const REPLAY_COUNT_HEADER = 'replay-count';
export const REPLAYED_AT_HEADER = 'replayed-at';
const DLQ_HEADER_PREFIX = 'dlq-';

export const dlqTopicOf = (topic: string): string => (topic.endsWith(DLQ_SUFFIX) ? topic : `${topic}${DLQ_SUFFIX}`);

export const originalTopicOf = (letter: DeadLetter): string =>
  letter.headers['dlq-original-topic'] ?? letter.topic.slice(0, -DLQ_SUFFIX.length);

export function summarize(letter: DeadLetter): DeadLetterSummary {
  const h = letter.headers;
  const attempts = Number(h['dlq-attempts']);
  return {
    messageId: h['message-id'] ?? null,
    type: h['message-type'] ?? null,
    key: letter.key,
    originalTopic: originalTopicOf(letter),
    consumer: h['dlq-consumer'] ?? null,
    attempts: Number.isFinite(attempts) ? attempts : null,
    error: h['dlq-error-message'] ?? null,
    failedAt: h['dlq-failed-at'] ?? null,
    replayCount: Number(h[REPLAY_COUNT_HEADER] ?? 0) || 0,
    dlqOffset: letter.offset,
    dlqPartition: letter.partition,
  };
}

export function matches(letter: DeadLetter, selector: DeadLetterSelector): boolean {
  if (selector.all) return true;
  const { ids = [], keys = [], types = [] } = selector;
  const id = letter.headers['message-id'];
  const type = letter.headers['message-type'];
  return (
    (id !== undefined && ids.includes(id)) ||
    (letter.key !== null && keys.includes(letter.key)) ||
    (type !== undefined && types.includes(type))
  );
}

/**
 * Headers for the re-published record: the diagnostic `dlq-*` headers are dropped (a new failure
 * writes fresh ones), identity and trace context are kept, and the replay is counted.
 */
export function replayHeaders(headers: Readonly<Record<string, string>>, now: Date): Record<string, string> {
  const kept = Object.fromEntries(Object.entries(headers).filter(([name]) => !name.startsWith(DLQ_HEADER_PREFIX)));
  return {
    ...kept,
    [REPLAY_COUNT_HEADER]: String((Number(headers[REPLAY_COUNT_HEADER] ?? 0) || 0) + 1),
    [REPLAYED_AT_HEADER]: now.toISOString(),
  };
}

/**
 * Sends selected dead letters back to their original topic, byte-for-byte and with the same key
 * (so ordering per aggregate and partition placement are preserved) and the same message id.
 *
 * Replaying is safe to repeat: consumers deduplicate by message id, so a letter that was already
 * replayed and processed is skipped; one that fails again simply lands in the DLQ again.
 * The DLQ itself is never modified — it is an audit log; retention cleans it up.
 */
export class DeadLetterReplayer {
  constructor(
    private readonly reader: DeadLetterReader,
    private readonly producer: Producer,
    private readonly clock: Clock,
  ) {}

  async list(topic: string): Promise<DeadLetterSummary[]> {
    return (await this.reader.readAll(dlqTopicOf(topic))).map(summarize);
  }

  async replay(topic: string, selector: DeadLetterSelector, options: { dryRun?: boolean } = {}): Promise<ReplayResult> {
    const selected = (await this.reader.readAll(dlqTopicOf(topic))).filter((l) => matches(l, selector));
    if (options.dryRun || selected.length === 0) return { replayed: selected.map(summarize), failed: [] };

    const now = this.clock.now();
    // The producer reports failures by id; DLQ coordinates stay unique even when one message was
    // parked twice (e.g. it failed again after a previous replay).
    const deliveryId = (l: DeadLetter) => `${l.topic}/${l.partition}/${l.offset}`;
    const failures = await this.producer.send(
      selected.map((letter) => ({
        id: deliveryId(letter),
        topic: originalTopicOf(letter),
        key: letter.key,
        value: letter.value,
        headers: replayHeaders(letter.headers, now),
      })),
    );

    const result: ReplayResult = { replayed: [], failed: [] };
    for (const letter of selected) {
      const error = failures.get(deliveryId(letter));
      if (error === undefined) result.replayed.push(summarize(letter));
      else result.failed.push({ summary: summarize(letter), error });
    }
    return result;
  }
}
