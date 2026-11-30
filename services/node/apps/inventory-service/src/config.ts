import { baseEnvSchema, loadConfig } from '@edb/messaging';
import type { z } from 'zod';

export type Config = z.infer<typeof baseEnvSchema>;
export const readConfig = (): Config => loadConfig(baseEnvSchema);
