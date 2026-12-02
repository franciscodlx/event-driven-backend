# Arquitectura

## Vista de componentes

```
                    POST /api/orders (Idempotency-Key)
                               │
┌──────────────────────────────▼─────────────────────────────────┐
│ order-service · Laravel 13 / PHP 8.4                            │
│  order-api (Octane)  order-consumer ×3  order-relay             │
│  order-saga-expirer (saga:expire --watch)  order-scheduler      │
│  Postgres "orders": orders · order_sagas · idempotency_keys     │
│                    outbox_messages · inbox_messages             │
└───────▲──────────────────────────┬─────────────────────────────┘
        │ inventory.events          │ inventory.commands
        │ payment.events            │ payment.commands      order.events
┌───────┴──────────────────────────▼─────────────────────────────┐
│        Kafka (KRaft, 3 nodos · RF=3 · min ISR 2 · 3 particiones)│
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
| Mensajes auténticos y aislados por servicio | TLS + SASL por servicio + ACLs de mínimo privilegio en Kafka ([ADR-0010](adr/0010-security-tls-sasl-acls-and-secrets.md)) |
| Degradación elegante bajo sobrecarga | API en modo worker + control de admisión por pedidos en vuelo (429) ([ADR-0012](adr/0012-worker-mode-and-admission-control.md)) |
| Servicio medido contra objetivos | SLOs de disponibilidad y de latencia de saga con alertas por burn rate y capacidad medida con k6 ([ADR-0011](adr/0011-slos-alerting-and-capacity.md), [capacity.md](capacity.md)) |
| Tolerancia a fallos | 3 brokers (RF=3), 2 réplicas del consumer, failover de 10 s < timeout de saga; verificado con `make chaos` + `make audit` ([ADR-0009](adr/0009-high-availability-and-chaos-testing.md)) |
| Contratos compatibles entre servicios | JSON Schema por versión + contract tests de productor/consumidor; upcasters para versiones viejas ([ADR-0008](adr/0008-contract-testing-and-versioning.md)) |

## Observabilidad
- **Trazas distribuidas** (OpenTelemetry → collector → Jaeger en http://localhost:8186): el `traceparent` se guarda con la fila
  del outbox y viaja en las cabeceras Kafka, así un pedido es una sola traza a través de los 3 servicios
  ([ADR-0005](adr/0005-distributed-tracing.md)). `X-Trace-Id` en cada respuesta HTTP.

  ```
  order-service      POST /api/orders
  order-service       └ send inventory.commands
  inventory-service     └ process inventory.commands   (+ pg.query BEGIN/INSERT inbox/…/COMMIT)
  inventory-service       └ send inventory.events
  order-service             └ process inventory.events   (saga: AWAITING_STOCK → AWAITING_PAYMENT)
  order-service               └ send payment.commands
  payment-service               └ process payment.commands
  payment-service                 └ send payment.events
  order-service                     └ process payment.events   (saga: → COMPLETED)
  ```
- Logs JSON en ambos stacks con `traceId`/`spanId`, `messageId`, `correlationId` (= orderId) y `causationId`.
- `X-Request-Id` en HTTP; historial de la saga en `GET /api/orders/{id}`.
- **Métricas y alertas** ([ADR-0007](adr/0007-metrics-and-alerting.md)):

  ```
  order-relay · order-consumer ─┐                    ┌─ traces ──▶ Jaeger        :8186
  payment-service ──────────────┼─ OTLP ─▶ collector ┤
  inventory-service ────────────┘                    └─ metrics ─▶ Prometheus    :8188 ─▶ Grafana :8187
  kafka (lag, offsets DLQ) ──▶ kafka-exporter ─────────────────────▶ Prometheus      (alerts.yml + runbooks)
  ```

  Métricas del kit (iguales en PHP y Node): `messaging.process.duration` por resultado, reintentos, mensajes
  relayados, backlog y antigüedad del outbox; del order-service: pedidos por estado y sagas activas/vencidas.
  Nueve alertas con runbook en [`runbooks.md`](runbooks.md), probadas con `promtool`.
- Kafka UI en http://localhost:8190 para tópicos, DLQs y lag de consumer groups.
- DLQ inspeccionable y reprocesable con `ops-cli` ([ADR-0006](adr/0006-dlq-replay.md)).
