import {
  createKafka,
  createLogger,
  DeadLetterReplayer,
  KafkaDeadLetterReader,
  KafkaProducer,
  loadConfig,
  systemClock,
  type DeadLetterSelector,
  type DeadLetterSummary,
} from '@edb/messaging';
import { parseArgs } from 'node:util';
import { z } from 'zod';

const USAGE = `Usage:
  ops-cli dlq list <topic>                                   list dead letters of <topic>.dlq
  ops-cli dlq replay <topic> [selectors] [--dry-run]         send them back to <topic>

Selectors (OR-ed, repeatable, at least one required):
  --id <messageId>   --key <aggregateId>   --type <messageType>   --all

<topic> may be given with or without the ".dlq" suffix. Output is JSON on stdout.`;

const env = z.object({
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
      help: { type: 'boolean', short: 'h', default: false },
    },
  });
  const [group, command, topic] = positionals;
  if (values.help || group !== 'dlq' || !topic || (command !== 'list' && command !== 'replay')) {
    process.stderr.write(`${USAGE}\n`);
    return values.help ? 0 : 2;
  }

  const selector: DeadLetterSelector = { ids: values.id, keys: values.key, types: values.type, all: values.all };
  if (command === 'replay' && !selector.all && !selector.ids && !selector.keys && !selector.types) {
    process.stderr.write('replay needs at least one selector (--id, --key, --type or --all)\n');
    return 2;
  }

  const { KAFKA_BROKERS } = loadConfig(env);
  // Logs go to stderr so stdout stays machine-readable.
  const logger = createLogger('ops-cli', process.env.LOG_LEVEL ?? 'warn', 2);
  const kafka = createKafka({ clientId: 'ops-cli', brokers: KAFKA_BROKERS, logger });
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
