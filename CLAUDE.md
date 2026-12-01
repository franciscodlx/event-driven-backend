# CLAUDE.md — event-driven-backend

Plantilla de microservicios event-driven: **order-service** (Laravel 13, orquestador de saga) + **inventory-service**
y **payment-service** (Node/TS, monorepo pnpm) sobre Kafka + Postgres. Docs en español, código en inglés.

## Comandos
- `make up` / `make down` / `make reset` · `make e2e` (stack levantado) · `make test` · `make lint`
- PHP: `cd services/order-service && php artisan test` · `vendor/bin/phpstan analyse` (nivel 8) · `vendor/bin/pint`
- Node: `cd services/node && pnpm test` · `pnpm typecheck` (compila `packages/*` primero) · `pnpm lint`
- DLQ: `make dlq-list TOPIC=…` · `make dlq-replay TOPIC=… ARGS="--key <orderId>"` · `make outage ON=true|false`
- Resiliencia: `make chaos` (carga + caídas) · `make audit [SINCE=1h]` (invariantes entre servicios)
- Contratos: `make contracts` · `make inject TOPIC=… FILE=…` (sólo dev)
- Observabilidad: `make alerts-test` (promtool) · `make alerts` · Grafana :8187 · Prometheus :8188
- CI: `.github/workflows/ci.yml` (php · node · alerts · e2e)

## Secretos
- Nunca escribir credenciales en `docker-compose.yml` ni en el código: van en `.env` (git-ignored), generado por
  `make secrets`; el compose las referencia con `${VAR:?run make secrets}`. Variables nuevas: añadirlas a
  `scripts/generate-secrets.sh` y `.env.example`. Cambiar contraseñas de Postgres/Kafka exige `make reset`.

## Reglas de diseño (no romper)
- Todo mensaje saliente va por **outbox** dentro de la transacción de negocio. Nunca publicar directo a Kafka
  desde un caso de uso (excepción: DLQ).
- Todo handler corre dentro de la transacción del `MessageConsumer` (inbox + efecto atómicos). Errores de
  contrato → `NonRetryable` / `NonRetryableError` (DLQ inmediata); el resto se reintenta.
- `src/Ordering/Domain` y `apps/*/src/domain` no importan framework ni IO.
- El contrato vive en `contracts/schemas/<Type>.v<N>.schema.json` (+ `examples/`, referenciados por `asyncapi.yaml`);
  al cambiar un mensaje actualizar esquema, ejemplo y ambos lados (`Ordering\Application\Contract`,
  `apps/*/src/application/contract.ts`). Cambio incompatible = nueva versión + upcaster en el consumidor
  **antes** de que el productor la emita (ADR-0008, reglas en `contracts/README.md`).
- Compresión Kafka **gzip** (KafkaJS no soporta LZ4/zstd sin plugins); key = orderId.
- Los kits `src/Messaging` (PHP) y `packages/messaging` (TS) deben mantenerse equivalentes (ver ADR-0004),
  incluido `MessageTracing` (ADR-0005): los kits usan sólo la API de OpenTelemetry; el SDK lo cargan los procesos
  (`OTEL_PHP_AUTOLOAD_ENABLED`, `node --import @edb/telemetry/register`).
- La DLQ no se modifica: se reprocesa con `ops-cli` (`make dlq-replay`), que conserva id/key/bytes (ADR-0006).
- `SIMULATOR_CONTROLS` (PUT /simulator/outage) es sólo para desarrollo/e2e.
- Kafka: TLS + SASL en todos los listeners, un principal por servicio y ACLs de mínimo privilegio en
  `infra/kafka/create-topics.sh` (ADR-0010): un tópico o consumo nuevo necesita su ACL. La CLI de Kafka dentro de
  los brokers usa `--command-config /etc/kafka/secrets/admin.properties`.
- Kafka: 3 nodos, tópicos RF=3 / min ISR 2 (`infra/kafka/create-topics.sh`); `KAFKA_BROKERS` lista los 3.
  `KAFKA_SESSION_TIMEOUT_MS` (10 s) debe quedar por debajo de `SAGA_STEP_TIMEOUT_SECONDS` (ADR-0009).
  Tras tocar mensajería, saga o compensaciones: `make chaos` debe pasar con 0 violaciones de `ops-cli audit`.
- Métricas (ADR-0007): `MessagingMetrics` idéntico en ambos kits; nombres/atributos son contrato de
  `infra/prometheus/alerts.yml` y del dashboard. Al renombrar, actualizar reglas + `alerts.test.yml` + dashboard.
  Los gauges de BD los registra sólo el proceso del relay. En PHP sólo relay/consumer exportan métricas
  (`TelemetryFlusher::tick()` en su bucle). Toda alerta nueva lleva runbook (`docs/runbooks.md`) y test promtool.

## Puertos locales
8181 order-api · 8182 payment · 8183 inventory · 8186 jaeger · 8187 grafana · 8188 prometheus · 8190 kafka-ui · 29092–29094 kafka · 55432 postgres
