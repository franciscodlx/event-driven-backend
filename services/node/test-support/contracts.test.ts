import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { contractsDir, contractViolations, example, exampleFiles, schemaFiles } from './contracts.js';

/** The contract catalog is consistent: schemas compile, every version has a valid example, AsyncAPI points to them. */
describe('contract catalog', () => {
  const versions = schemaFiles.filter((f) => f !== 'envelope.schema.json').map((f) => f.replace('.schema.json', ''));

  it('has one example per schema version, and each conforms', () => {
    expect(exampleFiles.map((f) => f.replace('.json', '')).sort()).toEqual([...versions].sort());
    for (const name of versions) {
      const [type = '', v = ''] = name.split('.v');
      expect(contractViolations(example(type, Number(v))), name).toEqual([]);
    }
  });

  it('every AsyncAPI payload reference exists', () => {
    const asyncapi = readFileSync(contractsDir + 'asyncapi.yaml', 'utf8');
    const refs = [...asyncapi.matchAll(/\$ref: '\.\/schemas\/([^']+)'/g)].map((m) => m[1]);
    expect(refs.length).toBeGreaterThan(versions.length);
    for (const ref of refs) expect(schemaFiles, ref).toContain(ref);
  });

  it('rejects a message that breaks its contract', () => {
    const broken = { ...example('ProcessPayment', 2), payload: { orderId: 'not-a-uuid', amountCents: 1 } };
    expect(contractViolations(broken)).not.toEqual([]);
  });
});
