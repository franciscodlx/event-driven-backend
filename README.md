# Backend event-driven

Plantilla de microservicios orientados a eventos con **outbox transaccional, sagas, idempotencia y reintentos**,
en **Laravel** y **Node.js** sobre **Kafka**.

| Servicio | Stack | Rol |
|---|---|---|
| `order-service` | Laravel 13 · PHP 8.4 · FrankenPHP · php-rdkafka | API de pedidos + **orquestador de la saga** |
| `inventory-service` | Node 22 · TypeScript · KafkaJS · Fastify | Reserva / liberación de stock |
| `payment-service` | Node 22 · TypeScript · KafkaJS · Fastify | Cobro / reembolso (gateway simulado) |
| `ops-cli` | Node 22 · TypeScript | Inspección y *replay* de DLQ |
| Infra | Kafka 3.9 (KRaft) · Postgres 17 · Kafka UI · Jaeger 2 | Base de datos por servicio, DLQ por tópico, trazas |

## Arranque rápido

```bash
make up        # construye y levanta todo (≈1 min la primera vez)
make e2e       # 9 escenarios end-to-end contra el stack real
make down      # o `make reset` para borrar volúmenes
```

Ejemplos listos para usar (payloads, colección `.http` y demos guiadas por iteración) en [`examples/`](examples).

| URL | |
|---|---|
| http://localhost:8181/api/orders | order-service |
| http://localhost:8183/products | inventario |
| http://localhost:8182/payments/{orderId} | pagos |
| http://localhost:8190 | Kafka UI (tópicos, DLQ, lag) |
| http://localhost:8186 | Jaeger (trazas distribuidas) |

### Probarlo a mano

```bash
curl -s -X POST localhost:8181/api/orders \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $(uuidgen)" \
  -d '{"customerId":"cust-1","currency":"MXN","items":[{"sku":"SKU-001","quantity":2,"unitPriceCents":15000}]}' | jq

curl -s localhost:8181/api/orders/<id> | jq '.data | {status, statusReason, saga}'
```

Cada respuesta trae `X-Trace-Id`: ábrelo en `http://localhost:8186/trace/<traceId>` para ver el pedido recorrer los
tres servicios (HTTP → outbox → Kafka → inventario → saga → pagos → saga), con las consultas SQL de Node incluidas.

`customerId` y montos actúan como **disparadores de escenarios**:

| Entrada | Resultado | Patrón que demuestra |
|---|---|---|
| `cust-1`, total ≤ $10,000 | `CONFIRMED` | saga feliz |
| SKU `SKU-LIMITED`, cantidad > 1 | `REJECTED` | fallo sin compensación |
| total > $10,000 (`> 1000000` cents) | `CANCELLED` | compensación (`ReleaseStock`) |
| `cust-flaky` | `CONFIRMED` tras 2 fallos | reintentos con backoff |
| `cust-gateway-down` | `CANCELLED` (~15 s) | DLQ → timeout de saga → compensación |
| misma `Idempotency-Key` | mismo pedido / 422 si cambia el body | idempotencia HTTP |
| `make outage ON=true`, pedido, `make outage ON=false`, `make dlq-replay …` | `CANCELLED` + pago reembolsado | replay de DLQ + respuesta tardía compensada |

## Qué patrones cubre y dónde

| Patrón | PHP | Node |
|---|---|---|
| Outbox transaccional + relay | `src/Messaging/Outbox`, `Infrastructure/Database/DatabaseOutbox.php` | `packages/messaging/src/outbox` |
| Inbox / consumidor idempotente | `Infrastructure/Database/DatabaseInbox.php` | `packages/messaging/src/inbox` |
| Pipeline con reintentos + DLQ | `src/Messaging/Consumer/MessageConsumer.php` | `packages/messaging/src/consumer` |
| Saga orquestada + timeouts | `src/Ordering/Domain/Saga/OrderSaga.php` | — (participantes) |
| Compensaciones idempotentes | — | `ReleaseStockHandler`, `RefundPaymentHandler` |
| Idempotencia HTTP | `Application/PlaceOrder/PlaceOrderHandler.php` | — |
| Idempotencia de negocio | unicidad saga/pedido | 1 pago y 1 reserva por pedido |
| Trazas distribuidas (OTel) | `src/Messaging/Tracing`, `app/Http/Middleware/TraceRequests.php` | `packages/messaging/src/tracing.ts`, `packages/telemetry` |
| Replay de DLQ | — | `packages/messaging/src/dlq`, `apps/ops-cli` |

Diseño y decisiones: [`docs/architecture.md`](docs/architecture.md) · ADRs en [`docs/adr/`](docs/adr) ·
contrato en [`contracts/asyncapi.yaml`](contracts/asyncapi.yaml).

## Estructura

```
contracts/                 AsyncAPI 3 + reglas de evolución del envelope
docs/                      arquitectura y ADRs
infra/                     init de Postgres (DB por servicio) y creación de tópicos/DLQ
scripts/e2e.sh             escenarios end-to-end
services/order-service/    Laravel
  src/Messaging/           kit reutilizable (envelope, outbox, inbox, consumer, Kafka)
  src/Ordering/            bounded context: Domain · Application · Infrastructure
  app/                     sólo glue de Laravel: providers, comandos, middleware
services/node/             monorepo pnpm
  packages/messaging/      @edb/messaging — mismo kit en TypeScript (+ /testing)
  packages/telemetry/      @edb/telemetry — bootstrap del SDK de OpenTelemetry (--import)
  apps/inventory-service/  domain · application · infrastructure · main.ts
  apps/payment-service/
  apps/ops-cli/            CLI de operación (DLQ list / replay)
.github/workflows/ci.yml   lint + tests por stack y e2e con el stack completo
```

## Calidad

```bash
make test   # PHPUnit (46) + Vitest (42)
make lint   # Pint + PHPStan nivel 8 + ESLint strict + tsc strict
```

- Dominio puro sin framework (saga, agregados) → tests unitarios sin IO.
- Pipeline de mensajería probado con dobles en memoria (inbox con rollback real, productor que falla a demanda).
- Tests feature de Laravel recorren HTTP → outbox → consumer → saga sobre una base real (SQLite en memoria).
- La propagación de trazas (petición → outbox → relay → cabeceras → consumer) se prueba en ambos kits con un SDK en memoria.
- `make e2e` valida los 9 escenarios contra Kafka + Postgres reales (incluye que la traza llegue a Jaeger desde los 3 servicios).
- CI (`.github/workflows/ci.yml`): Pint/PHPStan/PHPUnit y tsc/ESLint/Vitest en paralelo; después el e2e completo.

## Operación

| Comando | |
|---|---|
| `make logs` | logs JSON de todos los procesos (filtra por orderId: es el `correlationId`) |
| `make dlq` | contenido crudo de todas las DLQ con cabeceras `dlq-*` |
| `make dlq-list TOPIC=payment.commands` | DLQ resumida (id, tipo, key, intentos, error) |
| `make dlq-replay TOPIC=payment.commands ARGS="--key <orderId>"` | reinyecta al tópico original (`--id`, `--type`, `--all`, `--dry-run`) |
| `make outage ON=true\|false` | simula la caída de la pasarela de pagos (sólo dev) |
| `OTEL_SDK_DISABLED=true make up` | apagar las trazas |
| `make outbox` | estado del outbox de cada servicio |
| `SAGA_STEP_TIMEOUT_SECONDS=30 make up` | cambiar el timeout de paso de la saga |

Procesos del order-service (misma imagen, distinto comando): `order-api`, `order-relay` (`outbox:relay`),
`order-consumer` (`messaging:consume`), `order-scheduler` (`schedule:work` → `saga:expire`, `messaging:prune`).
Todos manejan `SIGTERM` para apagado ordenado. Los servicios Node corren consumer + relay + HTTP en un proceso.

## Llevarlo a producción (lo que falta a propósito)

- Kafka con replicación ≥ 3, `min.insync.replicas=2`, TLS/SASL; secretos fuera del compose (la `APP_KEY` del
  compose es sólo de desarrollo).
- CDC (Debezium) en lugar de polling si el volumen lo exige.
- Métricas (lag de consumer groups, outbox pendiente/fallido, tamaño de DLQ) y alertas sobre
  `outbox_messages.status = 'failed'`; OpenTelemetry Collector en lugar de exportar directo a Jaeger.
- Deshabilitar `SIMULATOR_CONTROLS` (y el gateway simulado) fuera de desarrollo.
- Registry de esquemas (Avro/Protobuf) si el número de consumidores crece.
