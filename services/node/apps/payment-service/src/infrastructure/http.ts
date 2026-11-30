import Fastify, { type FastifyInstance } from 'fastify';
import type pg from 'pg';
import { PgPaymentRepository } from './pg-payment-repository.js';

export function buildHttpServer(pool: pg.Pool): FastifyInstance {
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

  return app;
}
