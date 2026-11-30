import { setTimeout as delay } from 'node:timers/promises';
import { v7 as uuidv7 } from 'uuid';

export interface Clock {
  now(): Date;
}

export const systemClock: Clock = { now: () => new Date() };

export interface IdGenerator {
  generate(): string;
}

/** Time-ordered UUIDs: compact B-tree indexes and roughly creation-sorted ids. */
export const uuidV7Generator: IdGenerator = { generate: () => uuidv7() };

export type Sleeper = (ms: number) => Promise<void>;

export const sleep: Sleeper = async (ms) => {
  if (ms > 0) await delay(ms);
};
