import Fastify, { type FastifyInstance } from 'fastify';
import type pg from 'pg';
import { PgReservationRepository } from './pg-repositories.js';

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

  app.get('/products', async () => {
    const { rows } = await pool.query('SELECT sku, name, available, reserved FROM products ORDER BY sku');
    return { data: rows };
  });

  app.get<{ Params: { orderId: string } }>('/reservations/:orderId', async (request, reply) => {
    if (!/^[0-9a-f-]{36}$/i.test(request.params.orderId))
      return reply.code(400).send({ message: 'orderId must be a UUID' });
    const reservation = await new PgReservationRepository(pool).findByOrderId(request.params.orderId);
    return reservation ? { data: reservation.snapshot() } : reply.code(404).send({ message: 'Reservation not found' });
  });

  return app;
}
