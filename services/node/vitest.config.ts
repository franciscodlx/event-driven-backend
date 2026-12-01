import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

const src = (file: string) => fileURLToPath(new URL(`./packages/messaging/src/${file}`, import.meta.url));

export default defineConfig({
  resolve: {
    // Tests run against sources; no build step needed.
    alias: [
      { find: /^@edb\/messaging\/testing$/, replacement: src('testing.ts') },
      { find: /^@edb\/messaging$/, replacement: src('index.ts') },
    ],
  },
  test: {
    include: ['packages/*/test/**/*.test.ts', 'apps/*/test/**/*.test.ts', 'test-support/**/*.test.ts'],
    environment: 'node',
  },
});
