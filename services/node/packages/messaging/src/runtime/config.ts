import { z } from 'zod';

/** Environment shared by every Node service. Services extend it with their own settings. */
export const baseEnvSchema = z.object({
  DATABASE_URL: z.string().url(),
  KAFKA_BROKERS: z
    .string()
    .min(1)
    .transform((v) => v.split(',').map((b) => b.trim())),
  KAFKA_CONSUMER_GROUP: z.string().min(1).optional(),
  KAFKA_SESSION_TIMEOUT_MS: z.coerce.number().int().positive().default(10_000),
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
