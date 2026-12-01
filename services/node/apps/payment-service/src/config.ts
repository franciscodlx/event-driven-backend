import { baseEnvSchema, loadConfig } from '@edb/messaging';
import { z } from 'zod';

const schema = baseEnvSchema.extend({
  PAYMENT_APPROVAL_LIMIT_CENTS: z.coerce.number().int().nonnegative().default(1_000_000),
  PAYMENT_FLAKY_FAILURES: z.coerce.number().int().nonnegative().default(2),
  /** Exposes PUT /simulator/outage. Never enable outside local/dev environments. */
  SIMULATOR_CONTROLS: z
    .enum(['true', 'false'])
    .default('false')
    .transform((v) => v === 'true'),
});

export type Config = z.infer<typeof schema>;
export const readConfig = (): Config => loadConfig(schema);
