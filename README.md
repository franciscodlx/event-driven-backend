# Backend event-driven

Plantilla de microservicios orientados a eventos con **outbox transaccional, sagas, idempotencia y reintentos**,
en **Laravel** y **Node.js** sobre **Kafka**.

| Servicio | Stack | Rol |
|---|---|---|
| `order-service` | Laravel 13 · PHP 8.4 · FrankenPHP (Octane, modo worker) · php-rdkafka | API de pedidos + **orquestador de la saga** |
| `inventory-service` | Node 22 · TypeScript · KafkaJS · Fastify | Reserva / liberación de stock |
| `payment-service` | Node 22 · TypeScript · KafkaJS · Fastify | Cobro / reembolso (gateway simulado) |
| `ops-cli` | Node 22 · TypeScript | Inspección y *replay* de DLQ, auditoría de consistencia entre servicios |
| Infra | Kafka 3.9 (KRaft, 3 nodos, RF=3, TLS + SASL + ACLs) · Postgres 17 · Kafka UI | Base de datos por servicio, DLQ por tópico, tolera la caída de un broker |
| Observabilidad | OTel Collector · Jaeger 2 · Prometheus 3 · Grafana 12 · kafka-exporter | Trazas, métricas, alertas con runbook |

## Arranque rápido

Los secretos (contraseñas de Postgres y de Kafka, `APP_KEY`) **no están en el repositorio**: `make up` ejecuta
`make secrets`, que crea `.env` con valores aleatorios (ignorado por git; ver `.env.example`).

```bash
make up        # genera secretos en .env si faltan, construye y levanta todo (≈2 min la primera vez)
make e2e       # 12 escenarios end-to-end contra el stack real
make chaos     # carga + caídas (pago, broker, consumer, Postgres, relay) + auditoría de consistencia
make load      # k6 a ritmo constante + SLIs + auditoría (RATE=400 sostenido; RATE=600 muestra la admisión)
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
| http://localhost:8187 | Grafana — dashboard *Event-driven backend* (sin login) |
| http://localhost:8188/alerts | Prometheus — alertas y SLOs |
| http://localhost:8189 | Alertmanager — notificaciones (`make notifications`) |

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
| más de 1 500 pedidos en vuelo | `429` + `Retry-After`, nada creado | control de admisión |
| `make outage ON=true`, pedido, `make outage ON=false`, `make dlq-replay …` | `CANCELLED` + pago reembolsado | replay de DLQ + respuesta tardía compensada |
| cualquier mensaje a DLQ | alerta `DeadLetterQueueReceivingMessages` | métricas + alertas |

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
| Métricas (OTel) | `src/Messaging/Metrics`, `src/Messaging/Telemetry`, `Ordering/Infrastructure/Telemetry` | `packages/messaging/src/metrics.ts` |
| Contratos (JSON Schema) + contract tests | `tests/Contract`, `tests/Support/Contracts.php` | `test-support/`, `apps/*/test/contract.test.ts` |
| Versionado (upcasters) | `src/Messaging/Versioning` | `packages/messaging/src/upcasters.ts` |
| Alta disponibilidad + caos | `order-consumer` ×2, `session.timeout.ms` acotado | `scripts/chaos.sh`, `apps/ops-cli/src/audit` |
| Seguridad (TLS, SASL, ACLs, secretos) | `KafkaConfig::saslSsl` | `kafkaSecurity()`, `infra/kafka/*.sh`, `scripts/generate-secrets.sh` |
| SLOs + burn rate + Alertmanager | `MetricsSagaOutcomes` (`edb.saga.duration`), métricas HTTP de Caddy | `infra/prometheus/slos.yml`, `infra/alertmanager/` |
| Prueba de carga | — | `load/orders.js` (k6), `scripts/load.sh` |
| Control de admisión (429 + Retry-After) | `Application/Admission`, `AdmissionControl` middleware | — |
| Alertas + runbooks | `infra/prometheus/alerts.yml` (+ tests), [`docs/runbooks.md`](docs/runbooks.md) | ← compartidas |

Diseño y decisiones: [`docs/architecture.md`](docs/architecture.md) · ADRs en [`docs/adr/`](docs/adr) ·
runbooks en [`docs/runbooks.md`](docs/runbooks.md) · capacidad en [`docs/capacity.md`](docs/capacity.md) ·
contrato en [`contracts/asyncapi.yaml`](contracts/asyncapi.yaml).

## Estructura

```
contracts/                 JSON Schema por mensaje/versión, ejemplos canónicos, AsyncAPI 3 y reglas de evolución
docs/                      arquitectura, ADRs y runbooks de alertas
infra/                     init de Postgres (DB por servicio) y creación de tópicos/DLQ
  otel-collector/          pipeline de telemetría (traces → Jaeger, metrics → Prometheus)
  prometheus/              scrape, alerts.yml y sus tests (promtool)
  grafana/                 datasources y dashboard provisionados
scripts/e2e.sh             escenarios end-to-end
scripts/chaos.sh           prueba de caos bajo carga + auditoría
services/order-service/    Laravel
  src/Messaging/           kit reutilizable (envelope, outbox, inbox, consumer, Kafka)
  src/Ordering/            bounded context: Domain · Application · Infrastructure
  app/                     sólo glue de Laravel: providers, comandos, middleware
services/node/             monorepo pnpm
  packages/messaging/      @edb/messaging — mismo kit en TypeScript (+ /testing)
  packages/telemetry/      @edb/telemetry — bootstrap del SDK de OpenTelemetry (--import)
  apps/inventory-service/  domain · application · infrastructure · main.ts
  apps/payment-service/
  apps/ops-cli/            CLI de operación (DLQ list / replay, audit)
.github/workflows/ci.yml   lint + tests por stack y e2e con el stack completo
```

## Calidad

```bash
make test         # PHPUnit (67) + Vitest (61)
make contracts    # sólo contract tests (productor/consumidor contra contracts/schemas)
make lint         # Pint + PHPStan nivel 8 + ESLint strict + tsc strict
make alerts-test  # promtool (12 alertas + SLOs) y amtool (Alertmanager); no necesita el stack
```

- Dominio puro sin framework (saga, agregados) → tests unitarios sin IO.
- Pipeline de mensajería probado con dobles en memoria (inbox con rollback real, productor que falla a demanda).
- Tests feature de Laravel recorren HTTP → outbox → consumer → saga sobre una base real (SQLite en memoria).
- La propagación de trazas (petición → outbox → relay → cabeceras → consumer) se prueba en ambos kits con un SDK en memoria.
- Las métricas de ambos kits se prueban con el SDK en memoria (mismos nombres/atributos en PHP y Node).
- Contract tests: todo lo que cada servicio escribe en el outbox cumple `contracts/schemas`, y cada servicio
  procesa los ejemplos canónicos de lo que consume (ADR-0008).
- `make e2e` valida los 12 escenarios contra Kafka + Postgres reales (incluye que la traza llegue a Jaeger desde los
  3 servicios, que los 3 reporten métricas a Prometheus y que la alerta de DLQ se dispare, que un `ProcessPayment` v1 legado siga funcionando y que Kafka rechace clientes anónimos, contraseñas
  incorrectas y accesos fuera de las ACLs).
- CI (`.github/workflows/ci.yml`): Pint/PHPStan/PHPUnit, tsc/ESLint/Vitest y promtool en paralelo; después el e2e.

## Operación

| Comando | |
|---|---|
| `make logs` | logs JSON de todos los procesos (filtra por orderId: es el `correlationId`) |
| `make dlq` | contenido crudo de todas las DLQ con cabeceras `dlq-*` |
| `make dlq-list TOPIC=payment.commands` | DLQ resumida (id, tipo, key, intentos, error) |
| `make dlq-replay TOPIC=payment.commands ARGS="--key <orderId>"` | reinyecta al tópico original (`--id`, `--type`, `--all`, `--dry-run`) |
| `make outage ON=true\|false` | simula la caída de la pasarela de pagos (sólo dev) |
| `make inject TOPIC=… FILE=…` | publica un sobre crudo (sólo dev: probar versiones viejas/futuras) |
| `make secrets` | genera/completa `.env` con secretos aleatorios (no sobrescribe los existentes) |
| `make audit [SINCE=1h]` | verifica que pedidos, pagos y stock cuadren entre los 3 servicios (exit 1 si no) |
| `make chaos` | prueba de caos completa (~2 min) |
| `make load RATE=… DURATION=…` | prueba de carga con SLIs; falla si se incumple un SLO |
| `make notifications` · `make notify-test` | notificaciones enviadas por Alertmanager · enviar una alerta sintética |
| `make restock` | fixture: repone stock disponible (pruebas) |
| `make alerts` | alertas pending/firing (también en Grafana y http://localhost:8188/alerts) |
| `OTEL_SDK_DISABLED=true make up` | apagar trazas y métricas |
| `make outbox` | estado del outbox de cada servicio |
| `ADMISSION_MAX_IN_FLIGHT=… make up` | límite de pedidos en vuelo antes de responder 429 (por defecto 1 500) |
| `SAGA_STEP_TIMEOUT_SECONDS=30 make up` | cambiar el timeout de paso de la saga (mantenerlo > `KAFKA_SESSION_TIMEOUT_MS`) |

Procesos del order-service (misma imagen, distinto comando): `order-api`, `order-relay` (`outbox:relay`),
`order-consumer` (`messaging:consume`, ×2), `order-saga-expirer` (`saga:expire --watch`), `order-scheduler`
(`schedule:work` → `messaging:prune`).
Todos manejan `SIGTERM` para apagado ordenado. Los servicios Node corren consumer + relay + HTTP en un proceso.

## Llevarlo a producción (lo que falta a propósito)

- Brokers en hosts/zonas distintas; SCRAM u OAuth en lugar de PLAIN; certificados de una PKI real; secretos desde un
  gestor (Vault, Secrets Manager) en lugar de `.env`; autenticación en Grafana/Prometheus/Jaeger.
- CDC (Debezium) en lugar de polling si el volumen lo exige.
- Receptores reales en Alertmanager (PagerDuty/Opsgenie para `pager`, Slack/Jira para `ticket`); retención y HA
  de Prometheus (o un backend remoto vía el collector); muestreo de trazas (`TRACE_SAMPLING_PERCENT`).
- Calibrar `ADMISSION_MAX_IN_FLIGHT` con `make load` en el hardware real y tras cada escalado (`docs/capacity.md`).
- Deshabilitar `SIMULATOR_CONTROLS` (y el gateway simulado) fuera de desarrollo.
- Registry de esquemas (o generar zod/validadores PHP desde `contracts/schemas`) si el número de consumidores crece.
