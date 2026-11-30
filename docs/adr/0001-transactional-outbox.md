# ADR-0001 · Outbox transaccional en lugar de publicar directo a Kafka

**Estado:** aceptado

## Contexto
Un servicio que guarda en su base y luego publica en Kafka sufre el *dual write*: si cae entre ambos pasos queda
estado sin evento (o evento sin estado). Kafka y Postgres no comparten transacción.

## Decisión
Cada servicio escribe sus mensajes salientes en `outbox_messages` **dentro de la misma transacción** que el cambio
de negocio. Un *relay* los publica después:

- Polling con `pg_try_advisory_xact_lock`: **un relay activo por base**, el resto quedan en *hot standby*.
- Orden de publicación = `sequence` (orden de commit). Un mensaje con reintento pendiente **bloquea a los
  posteriores de la misma key** (no se adelantan), pero no a otras keys.
- Fallos de broker → backoff exponencial con jitter (`available_at`), y tras N intentos `status = failed`
  (alerta `critical`, intervención manual).
- `messaging:prune` / limpieza periódica de publicados.

## Consecuencias
- Entrega **at-least-once**: un crash entre el *ack* del broker y el `UPDATE … published` re-publica.
  → Todos los consumidores son idempotentes (ADR-0003).
- Latencia extra ≈ intervalo de polling (200 ms). Alternativa para alto volumen: CDC con Debezium sobre el WAL
  (mismo esquema de tabla, se elimina el relay).
