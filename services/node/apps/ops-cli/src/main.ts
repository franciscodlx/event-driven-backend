import {
  createKafka,
  createLogger,
  DeadLetterReplayer,
  KafkaDeadLetterReader,
  KafkaProducer,
  kafkaSecurity,
  kafkaSecurityEnvSchema,
  loadConfig,
  systemClock,
  type DeadLetterSelector,
  type DeadLetterSummary,
} from '@edb/messaging';
import { parseArgs } from 'node:util';
import { audit } from './audit/consistency.js';
import { readSnapshot } from './audit/pg-snapshot.js';
import { z } from 'zod';

const USAGE = `Usage:
  ops-cli dlq list <topic>                                   list dead letters of <topic>.dlq
  ops-cli dlq replay <topic> [selectors] [--dry-run]         send them back to <topic>
  ops-cli audit [--since 1h] [--grace 30] [--stuck-after 120]
                                                             cross-check orders, payments and stock

Selectors (OR-ed, repeatable, at least one required):
  --id <messageId>   --key <aggregateId>   --type <messageType>   --all

<topic> may be given with or without the ".dlq" suffix. --since accepts an ISO date or 30s/15m/2h.
Output is JSON on stdout; audit exits 1 when an invariant is broken.`;

const auditEnv = z.object({
  ORDERS_DATABASE_URL: z.string().url(),
  PAYMENTS_DATABASE_URL: z.string().url(),
  INVENTORY_DATABASE_URL: z.string().url(),
});

const parseSince = (value: string, now: Date): Date => {
  const relative = /^(\d+)([smh])$/.exec(value);
  if (!relative) return new Date(value);
  const seconds = Number(relative[1]) * { s: 1, m: 60, h: 3600 }[relative[2] as 's' | 'm' | 'h'];
  return new Date(now.getTime() - seconds * 1000);
};

async function runAudit(values: { since?: string; grace?: string; 'stuck-after'?: string }): Promise<number> {
  const urls = loadConfig(auditEnv);
  const now = new Date();
  const since = parseSince(values.since ?? '1h', now);
  if (Number.isNaN(since.getTime())) throw new Error(`invalid --since ${values.since}`);
  const snapshot = await readSnapshot(
    { orders: urls.ORDERS_DATABASE_URL, payments: urls.PAYMENTS_DATABASE_URL, inventory: urls.INVENTORY_DATABASE_URL },
    since,
  );
  const report = audit(snapshot, {
    now,
    graceSeconds: Number(values.grace ?? 30),
    stuckAfterSeconds: Number(values['stuck-after'] ?? 120),
  });
  process.stdout.write(`${JSON.stringify({ since: since.toISOString(), ...report }, null, 2)}\n`);
  return report.violations.length > 0 ? 1 : 0;
}

const env = kafkaSecurityEnvSchema.extend({
  KAFKA_BROKERS: z
    .string()
    .min(1)
    .transform((v) => v.split(',').map((b) => b.trim())),
});

const brief = (s: DeadLetterSummary) => ({
  messageId: s.messageId,
  type: s.type,
  key: s.key,
  attempts: s.attempts,
  replayCount: s.replayCount,
  failedAt: s.failedAt,
  error: s.error,
});

async function main(argv: string[]): Promise<number> {
  const { values, positionals } = parseArgs({
    args: argv,
    allowPositionals: true,
    options: {
      id: { type: 'string', multiple: true },
      key: { type: 'string', multiple: true },
      type: { type: 'string', multiple: true },
      all: { type: 'boolean', default: false },
      'dry-run': { type: 'boolean', default: false },
      since: { type: 'string' },
      grace: { type: 'string' },
      'stuck-after': { type: 'string' },
      help: { type: 'boolean', short: 'h', default: false },
    },
  });
  const [group, command, topic] = positionals;
  if (group === 'audit' && !values.help) return runAudit(values);
  if (values.help || group !== 'dlq' || !topic || (command !== 'list' && command !== 'replay')) {
    process.stderr.write(`${USAGE}\n`);
    return values.help ? 0 : 2;
  }

  const selector: DeadLetterSelector = { ids: values.id, keys: values.key, types: values.type, all: values.all };
  if (command === 'replay' && !selector.all && !selector.ids && !selector.keys && !selector.types) {
    process.stderr.write('replay needs at least one selector (--id, --key, --type or --all)\n');
    return 2;
  }

  const config = loadConfig(env);
  // Logs go to stderr so stdout stays machine-readable.
  const logger = createLogger('ops-cli', process.env.LOG_LEVEL ?? 'warn', 2);
  const kafka = createKafka({
    clientId: 'ops-cli',
    brokers: config.KAFKA_BROKERS,
    logger,
    security: kafkaSecurity(config),
  });
  const producer = new KafkaProducer(kafka);
  const replayer = new DeadLetterReplayer(new KafkaDeadLetterReader(kafka), producer, systemClock);

  if (command === 'list') {
    const letters = await replayer.list(topic);
    process.stdout.write(`${JSON.stringify({ topic, count: letters.length, letters: letters.map(brief) }, null, 2)}\n`);
    return 0;
  }

  await producer.connect();
  try {
    const result = await replayer.replay(topic, selector, { dryRun: values['dry-run'] });
    process.stdout.write(
      `${JSON.stringify(
        {
          topic,
          dryRun: values['dry-run'],
          replayed: result.replayed.map(brief),
          failed: result.failed.map((f) => ({ ...brief(f.summary), replayError: f.error })),
        },
        null,
        2,
      )}\n`,
    );
    return result.failed.length > 0 ? 1 : 0;
  } finally {
    await producer.disconnect();
  }
}

main(process.argv.slice(2)).then(
  (code) => process.exit(code),
  (error: unknown) => {
    process.stderr.write(`ops-cli failed: ${error instanceof Error ? error.message : String(error)}\n`);
    process.exit(1);
  },
);
