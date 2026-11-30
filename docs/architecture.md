# Arquitectura

## Vista de componentes

```
                    POST /api/orders (Idempotency-Key)
                               │
┌──────────────────────────────▼─────────────────────────────────┐
│ order-service · Laravel 13 / PHP 8.4                            │
│  order-api (FrankenPHP)   order-consumer    order-relay         │
│  order-scheduler (saga:expire, messaging:prune)                 │
│  Postgres "orders": orders · order_sagas · idempotency_keys     │
│                    outbox_messages · inbox_messages             │
└───────▲──────────────────────────┬─────────────────────────────┘
        │ inventory.events          │ inventory.commands
        │ payment.events            │ payment.commands      order.events
┌───────┴──────────────────────────▼─────────────────────────────┐
│                     Kafka (KRaft, 3 particiones)                │
│               + <topic>.dlq por cada tópico consumido           │
└───────▲──────────────────┬──────────────▲──────────────┬───────┘
        │                  │              │              │
┌───────┴──────────────────▼──┐   ┌───────┴──────────────▼──────────┐
│ inventory-service · Node/TS │   │ payment-service · Node/TS        │
│ consumer + relay + HTTP     │   │ consumer + relay + HTTP          │
│ Postgres "inventory"        │   │ Postgres "payments"              │
└─────────────────────────────┘   └──────────────────────────────────┘
```

Base de datos **por servicio** (mismo servidor en dev, usuarios distintos). La única integración es Kafka.

## Capas (hexagonal / clean architecture)

```
Domain          entidades, value objects, máquina de estados de la saga, puertos de repositorio
   ▲            (sin framework, sin IO — 100 % testeable en unitario)
Application     casos de uso (PlaceOrder, coordinador de saga, handlers de mensajes), contrato de mensajes
   ▲
Infrastructure  Postgres, Kafka, HTTP, gateway de pagos, composition root (providers / main.ts)
```

La dependencia apunta siempre hacia adentro. En Laravel, el framework vive en `app/` (providers, comandos,
middleware) y en `Infrastructure/`; `src/Ordering/Domain` no importa nada de Illuminate.

## Secuencia — camino feliz

```
Cliente        order-service                Kafka              inventory         payment
  │ POST /orders  │                            │                    │                 │
  │──────────────▶│ TX: order+saga+key+outbox  │                    │                 │
  │◀── 202 ───────│                            │                    │                 │
  │               │ relay ─ ReserveStock ─────▶│───────────────────▶│ TX: inbox+stock │
  │               │                            │◀── StockReserved ──│     +outbox     │
  │               │◀─ consumer (inbox+saga) ───│                    │                 │
  │               │ relay ─ ProcessPayment ───▶│─────────────────────────────────────▶│ charge
  │               │                            │◀───────────────────── PaymentCompleted
  │               │◀─ consumer: CONFIRMED ─────│                    │                 │
```

## Garantías

| Propiedad | Cómo se logra |
|---|---|
| Sin dual write | Outbox en la transacción de negocio |
| At-least-once extremo a extremo | Relay re-publica hasta *ack*; commit de offset tras procesar |
| Efecto exactamente-una-vez | Inbox transaccional + unicidad de negocio |
| Orden por pedido | key = orderId, reintento bloqueante, relay no adelanta keys con reintento pendiente |
| Sin pérdida ante mensajes venenosos | DLQ con bytes originales; si la DLQ falla, crash sin commit |
| Consistencia eventual acotada | Timeouts de saga + compensaciones reintentadas |

## Observabilidad
- Logs JSON en ambos stacks con `messageId`, `correlationId` (= orderId) y `causationId` → se reconstruye
  la cadena completa de un pedido con un `grep` del orderId.
- `X-Request-Id` en HTTP; historial de la saga en `GET /api/orders/{id}`.
- Kafka UI en http://localhost:8190 para tópicos, DLQs y lag de consumer groups.
- Siguiente paso natural: OpenTelemetry propagando `traceparent` en las cabeceras Kafka.
