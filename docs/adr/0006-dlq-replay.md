# ADR-0006 · Reprocesamiento de DLQ (`ops-cli`)

**Estado:** aceptado

## Contexto
Los mensajes que agotan reintentos o violan el contrato se aparcan en `<topic>.dlq` (ADR-0003). Sin una forma
segura de devolverlos, la DLQ es un callejón sin salida: tras una caída de un proveedor hay que reprocesar a mano.

## Decisión
CLI `ops-cli` (`services/node/apps/ops-cli`) sobre `DeadLetterReplayer` del kit:

```bash
make dlq-list   TOPIC=payment.commands
make dlq-replay TOPIC=payment.commands ARGS="--key <orderId>"     # o --id, --type, --all; --dry-run
```

- **Lectura sin efectos**: grupo de consumo desechable que no hace commit, lee hasta el *high watermark* y se borra.
  La DLQ no se modifica nunca (es un registro de auditoría; la limpia la retención de 28 días).
- **Selección explícita** (`--id`/`--key`/`--type`/`--all`, combinables con OR); sin selector no hace nada.
- **Re-publicación fiel**: mismo tópico original, misma key (misma partición, orden por pedido) y **los mismos
  bytes**, por lo tanto el mismo `id` de mensaje. Se quitan las cabeceras `dlq-*`, se conservan `message-id`,
  `message-type` y `traceparent`, y se agregan `replay-count` y `replayed-at`.
- **Repetible sin riesgo**: el inbox deduplica por `id`; reinyectar algo ya procesado es un no-op y lo que vuelve a
  fallar regresa a la DLQ con `replay-count` incrementado.
- La saga absorbe respuestas tardías: si el pedido ya fue cancelado, un `PaymentCompleted` reprocesado dispara
  `RefundPayment` (escenario e2e 9).

## Alternativas descartadas
- *Consumer group* propio con commits para "marcar como reprocesado": añade estado y no aporta nada, porque la
  idempotencia ya la garantiza el inbox.
- Reintento automático desde la DLQ: convierte un fallo permanente en un bucle; el replay debe ser una decisión humana
  después de corregir la causa.
