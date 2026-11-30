# ADR-0003 · Idempotencia en tres niveles y reintentos acotados

**Estado:** aceptado

## Idempotencia
| Nivel | Mecanismo | Protege contra |
|---|---|---|
| HTTP | Header `Idempotency-Key` obligatorio + huella SHA-256 del body (`idempotency_keys`) | reintentos del cliente; misma key con otro body → 422 |
| Mensaje | **Inbox** `(message_id, consumer)` escrito en la *misma transacción* que el efecto (`INSERT … ON CONFLICT DO NOTHING`) | re-entregas de Kafka y re-publicaciones del outbox |
| Negocio | Unicidad natural: 1 pago y 1 reserva por `order_id`; la decisión ya tomada se **re-anuncia** | mensajes *distintos* que piden lo mismo (comando reenviado) |

Además, el gateway de pagos recibe una *idempotency key* (`charge:{orderId}`), como exigen Stripe/Adyen, porque la
llamada externa no participa de la transacción local.

## Reintentos
- **Consumer**: reintento *bloqueante* con backoff exponencial + jitter (5 intentos por defecto). Bloqueante a
  propósito: la partición no avanza, así se conserva el orden por pedido. Acotado para que un mensaje venenoso no
  detenga la partición indefinidamente.
- Errores **no reintentables** (`NonRetryable` / `NonRetryableError`: payload inválido, agregado inexistente) van
  directo a DLQ.
- **DLQ** `<topic>.dlq` conserva los bytes originales + cabeceras `dlq-*` (error, intentos, offset). Si no se
  puede escribir en la DLQ el proceso **falla rápido** sin commitear: no se pierde el mensaje.
- **Commit manual** del offset sólo tras procesar / deduplicar / aparcar (at-least-once).
- **Productor**: `acks=all`; PHP con `enable.idempotence`; Node con 1 request en vuelo.

## Alternativa descartada
*Retry topics* no bloqueantes (`.retry.1m`, `.retry.10m`): mayor throughput pero rompen el orden por key. Útiles
si el orden no importa; se pueden añadir sin tocar los handlers (sólo el `DeadLetterQueue`/router).
