import type { Logger } from 'pino';

type Stoppable = { name: string; stop: () => Promise<unknown> };

/**
 * Graceful shutdown: on SIGTERM/SIGINT stops components in reverse start order, then exits.
 * A hard deadline guarantees the process never hangs during deploys.
 */
export function handleShutdown(logger: Logger, components: Stoppable[], timeoutMs = 15_000): void {
  let stopping = false;
  const shutdown = async (signal: string) => {
    if (stopping) return;
    stopping = true;
    logger.info({ signal }, 'Shutting down');
    const timer = setTimeout(() => {
      logger.error('Graceful shutdown timed out');
      process.exit(1);
    }, timeoutMs);
    timer.unref();
    for (const component of [...components].reverse()) {
      try {
        await component.stop();
        logger.info({ component: component.name }, 'Stopped');
      } catch (error) {
        logger.error({ err: error, component: component.name }, 'Error while stopping');
      }
    }
    process.exit(0);
  };
  process.once('SIGTERM', () => void shutdown('SIGTERM'));
  process.once('SIGINT', () => void shutdown('SIGINT'));
}
