/**
 * Contract-test helpers (ADR-0008): validate envelopes against contracts/schemas and load the
 * canonical examples in contracts/examples. Dev-only: never imported by runtime code.
 */
import { Ajv2020 } from 'ajv/dist/2020.js';
import addFormatsModule from 'ajv-formats';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { Message } from '@edb/messaging';

export const contractsDir = fileURLToPath(new URL('../../../contracts/', import.meta.url));
const read = (path: string): unknown => JSON.parse(readFileSync(contractsDir + path, 'utf8'));

const ajv = new Ajv2020({
  allErrors: true,
  strict: true,
  strictTuples: false,
  keywords: ['x-producer', 'x-topic', 'x-version'],
});
(addFormatsModule as unknown as (a: Ajv2020) => void)(ajv);

export const schemaFiles = readdirSync(contractsDir + 'schemas').filter((f) => f.endsWith('.schema.json'));
export const exampleFiles = readdirSync(contractsDir + 'examples').filter((f) => f.endsWith('.json'));

const envelope = ajv.compile(read('schemas/envelope.schema.json') as object);
const payloads = new Map(
  schemaFiles
    .filter((f) => f !== 'envelope.schema.json')
    .map((f) => [f.replace('.schema.json', ''), ajv.compile(read(`schemas/${f}`) as object)]),
);

/** Problems of `message` against its contract (`<type>.v<version>`); empty when it conforms. */
export function contractViolations(message: Message<unknown>): string[] {
  const errors: string[] = [];
  if (!envelope(message)) errors.push(...(envelope.errors ?? []).map((e) => `envelope${e.instancePath} ${e.message}`));
  const name = `${message.type}.v${message.version}`;
  const payload = payloads.get(name);
  if (!payload) return [...errors, `no schema contracts/schemas/${name}.schema.json`];
  if (!payload(message.payload))
    errors.push(...(payload.errors ?? []).map((e) => `${name}${e.instancePath} ${e.message}`));
  return errors;
}

/** Canonical example envelope of a message version, with its orderId optionally replaced. */
export function example(type: string, version = 1, orderId?: string): Message {
  const message = read(`examples/${type}.v${version}.json`) as Message;
  if (!orderId) return message;
  return { ...message, aggregateId: orderId, correlationId: orderId, payload: { ...message.payload, orderId } };
}
