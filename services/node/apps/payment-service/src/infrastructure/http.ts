import Fastify, { type FastifyInstance } from 'fastify';
import type pg from 'pg';
import { z } from 'zod';
import { PgPaymentRepository } from './pg-payment-repository.js';
import type { SimulatedPaymentGateway } from './simulated-payment-gateway.js';

export interface HttpOptions {
  /** Dev-only chaos controls; leave undefined in any real environment. */
  simulator?: SimulatedPaymentGateway;
}

const outageBody = z.object({ enabled: z.boolean() });

export function buildHttpServer(pool: pg.Pool, options: HttpOptions = {}): FastifyInstance {
  const app = Fastify({ logger: false });

  app.get('/health', async () => ({ status: 'ok' }));

  app.get('/ready', async (_request, reply) => {
    try {
      await pool.query('SELECT 1');
      return { status: 'ready' };
    } catch {
      return reply.code(503).send({ status: 'unavailable' });
    }
  });

  app.get<{ Params: { orderId: string } }>('/payments/:orderId', async (request, reply) => {
    if (!/^[0-9a-f-]{36}$/i.test(request.params.orderId))
      return reply.code(400).send({ message: 'orderId must be a UUID' });
    const payment = await new PgPaymentRepository(pool).findByOrderId(request.params.orderId);
    return payment ? { data: payment.snapshot() } : reply.code(404).send({ message: 'Payment not found' });
  });

  const { simulator } = options;
  if (simulator) {
    app.get('/simulator/outage', async () => ({ enabled: simulator.isInOutage }));
    app.put('/simulator/outage', async (request, reply) => {
      const body = outageBody.safeParse(request.body);
      if (!body.success) return reply.code(422).send({ message: 'body must be {"enabled": boolean}' });
      simulator.setOutage(body.data.enabled);
      return { enabled: simulator.isInOutage };
    });
  }

  return app;
}
