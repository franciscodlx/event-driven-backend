# CLAUDE.md — event-driven-backend

Plantilla de microservicios event-driven: **order-service** (Laravel 13, orquestador de saga) + **inventory-service**
y **payment-service** (Node/TS, monorepo pnpm) sobre Kafka + Postgres. Docs en español, código en inglés.

## Comandos
- `make up` / `make down` / `make reset` · `make e2e` (stack levantado) · `make test` · `make lint`
- PHP: `cd services/order-service && php artisan test` · `vendor/bin/phpstan analyse` (nivel 8) · `vendor/bin/pint`
- Node: `cd services/node && pnpm test` · `pnpm typecheck` · `pnpm lint` (tests usan fuentes vía alias, sin build)

## Reglas de diseño (no romper)
- Todo mensaje saliente va por **outbox** dentro de la transacción de negocio. Nunca publicar directo a Kafka
  desde un caso de uso (excepción: DLQ).
- Todo handler corre dentro de la transacción del `MessageConsumer` (inbox + efecto atómicos). Errores de
  contrato → `NonRetryable` / `NonRetryableError` (DLQ inmediata); el resto se reintenta.
- `src/Ordering/Domain` y `apps/*/src/domain` no importan framework ni IO.
- El contrato vive en `contracts/asyncapi.yaml`; al cambiar un mensaje actualizar ambos lados
  (`Ordering\Application\Contract`, `apps/*/src/application/contract.ts`).
- Compresión Kafka **gzip** (KafkaJS no soporta LZ4/zstd sin plugins); key = orderId.
- Los kits `src/Messaging` (PHP) y `packages/messaging` (TS) deben mantenerse equivalentes (ver ADR-0004).

## Puertos locales
8181 order-api · 8182 payment · 8183 inventory · 8190 kafka-ui · 29092 kafka · 55432 postgres
