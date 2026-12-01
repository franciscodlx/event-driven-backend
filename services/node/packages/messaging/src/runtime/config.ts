import { z } from 'zod';
import type { KafkaSecurity } from '../transport/kafka.js';

/**
 * Kafka connection security. PLAINTEXT is only for tests/local experiments; the compose stack runs
 * SASL_SSL, where the three other variables become mandatory.
 */
export const kafkaSecurityEnvSchema = z.object({
  KAFKA_SECURITY_PROTOCOL: z.enum(['PLAINTEXT', 'SASL_SSL']).default('PLAINTEXT'),
  KAFKA_SASL_USERNAME: z.string().min(1).optional(),
  KAFKA_SASL_PASSWORD: z.string().min(1).optional(),
  KAFKA_SSL_CA_FILE: z.string().min(1).optional(),
});

type KafkaSecurityEnv = z.infer<typeof kafkaSecurityEnvSchema>;

/** Credentials for `createKafka`, or undefined for PLAINTEXT. Throws if SASL_SSL is incomplete. */
export function kafkaSecurity(env: KafkaSecurityEnv): KafkaSecurity | undefined {
  if (env.KAFKA_SECURITY_PROTOCOL === 'PLAINTEXT') return undefined;
  const { KAFKA_SASL_USERNAME: username, KAFKA_SASL_PASSWORD: password, KAFKA_SSL_CA_FILE: caFile } = env;
  if (!username || !password || !caFile)
    throw new Error(
      'KAFKA_SECURITY_PROTOCOL=SASL_SSL needs KAFKA_SASL_USERNAME, KAFKA_SASL_PASSWORD and KAFKA_SSL_CA_FILE',
    );
  return { username, password, caFile };
}

/** Environment shared by every Node service. Services extend it with their own settings. */
export const baseEnvSchema = kafkaSecurityEnvSchema.extend({
  DATABASE_URL: z.string().url(),
  KAFKA_BROKERS: z
    .string()
    .min(1)
    .transform((v) => v.split(',').map((b) => b.trim())),
  KAFKA_CONSUMER_GROUP: z.string().min(1).optional(),
  KAFKA_SESSION_TIMEOUT_MS: z.coerce.number().int().positive().default(10_000),
  KAFKA_PARTITIONS_CONCURRENCY: z.coerce.number().int().positive().default(3),
  KAFKA_COMMIT_INTERVAL_MS: z.coerce.number().int().positive().default(1_000),
  HTTP_PORT: z.coerce.number().int().positive().default(8080),
  CONSUMER_MAX_ATTEMPTS: z.coerce.number().int().positive().default(5),
  CONSUMER_INITIAL_DELAY_MS: z.coerce.number().int().nonnegative().default(200),
  OUTBOX_POLL_INTERVAL_MS: z.coerce.number().int().positive().default(200),
  OUTBOX_MAX_ATTEMPTS: z.coerce.number().int().positive().default(12),
});

/** Fails fast at boot with a readable list of every invalid variable. */
export function loadConfig<S extends z.ZodTypeAny>(schema: S, env: NodeJS.ProcessEnv = process.env): z.infer<S> {
  const result = schema.safeParse(env);
  if (!result.success) {
    const problems = result.error.issues.map((i) => `  - ${i.path.join('.')}: ${i.message}`).join('\n');
    throw new Error(`Invalid configuration:\n${problems}`);
  }
  return result.data;
}
