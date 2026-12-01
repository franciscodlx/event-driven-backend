# Contratos de mensajería

Los **JSON Schema** de `schemas/` (uno por tipo y versión, más `envelope.schema.json`) son la fuente de verdad;
`asyncapi.yaml` los referencia y describe canales y operaciones. `examples/` tiene un sobre canónico por versión,
usado por los contract tests de ambos lenguajes (ADR-0008). Cada servicio tiene un *anti-corruption layer*
que traduce su dominio a este contrato y lo valida al recibirlo:

| Servicio | Traducción saliente | Validación entrante |
|---|---|---|
| order-service (PHP) | `Ordering\Application\SagaOutbox` | `Messaging\Message::fromJson` + `SagaReplyHandler` |
| payment-service (TS) | `application/payment-handlers.ts` | `application/contract.ts` (zod) |
| inventory-service (TS) | `application/stock-handlers.ts` | `application/contract.ts` (zod) |

## Envelope

```json
{
  "id": "01a21f97-80ac-7e10-a18e-2a8ebd4fc58a",
  "type": "ProcessPayment",
  "version": 1,
  "source": "order-service",
  "occurredAt": "2026-11-28T00:39:12.300Z",
  "aggregateId": "01a21f97-7f62-7fb6-955e-eb61c8b674af",
  "correlationId": "01a21f97-7f62-7fb6-955e-eb61c8b674af",
  "causationId": "01a21f97-8012-762e-9ce5-f10ccf8449fc",
  "payload": { "orderId": "…", "customerId": "cust-1", "amountCents": 30000, "currency": "MXN" }
}
```

- **Key Kafka = `aggregateId`** → todos los mensajes de un pedido caen en la misma partición y se procesan en orden.
- **`id`** (UUIDv7) es la clave de deduplicación del inbox de cada consumidor.
- **`correlationId`** identifica la saga completa; **`causationId`** encadena causa → efecto (trazabilidad sin APM).

## Cabeceras Kafka

| Cabecera | Quién la pone | Uso |
|---|---|---|
| `message-id`, `message-type` | relay del outbox | ruteo/diagnóstico sin decodificar el body |
| `traceparent`, `tracestate` | relay del outbox (W3C Trace Context) | continuar la traza distribuida (ADR-0005) |
| `dlq-original-topic`, `dlq-original-partition`, `dlq-original-offset`, `dlq-consumer`, `dlq-attempts`, `dlq-error-class`, `dlq-error-message`, `dlq-failed-at` | `ProducerDeadLetterQueue` | diagnóstico en `<topic>.dlq` |
| `replay-count`, `replayed-at` | `ops-cli dlq replay` | auditoría de reprocesamientos (ADR-0006) |

Las cabeceras son metadatos de transporte: ningún handler de negocio depende de ellas.

## Versiones vigentes

| Mensaje | Versión emitida | Versiones aceptadas | Notas |
|---|---|---|---|
| `ProcessPayment` | **v2** (`amount: {cents, currency}`) | v1, v2 | v1 → v2 por upcaster en payment-service |
| resto | v1 | v1 | — |

## Reglas de evolución

1. Cambios **compatibles** (agregar campos opcionales) no suben `version`. Los consumidores ignoran campos
   desconocidos; el esquema se actualiza en la misma versión.
2. Cambios **incompatibles** suben `version`:
   1. nuevo `schemas/<Type>.v<N+1>.schema.json` + `examples/<Type>.v<N+1>.json`; marcar el anterior `deprecated`;
   2. **consumidores primero**: zod/PHP al nuevo formato + upcaster `vN → vN+1` (`Upcasters::register`);
   3. **después el productor** emite `vN+1` (`MessageFactory::create(..., version: N+1)`);
   4. retirar el upcaster y el esquema viejo cuando no queden `vN` en tópicos, reintentos ni DLQ.
3. Un mensaje de versión mayor a la soportada va a la DLQ (`UnsupportedMessageVersion`) y se reprocesa con
   `ops-cli` cuando el consumidor ya la entiende.
4. Nunca reutilizar un `type` con otro significado. Los tipos son verbos en imperativo (comandos) o pasado (eventos).
5. Los tópicos se crean como infraestructura (`infra/kafka/create-topics.sh`); el auto-create está deshabilitado.

## Contract tests

`make contracts` (también corren en `make test` y en CI):

| Lado | PHP | Node |
|---|---|---|
| Helper | `tests/Support/Contracts.php` (opis/json-schema) | `test-support/contracts.ts` (ajv) |
| Productor + consumidor | `tests/Contract/OrderServiceContractTest.php` | `apps/*/test/contract.test.ts` |
| Catálogo (esquema ↔ ejemplo ↔ AsyncAPI) | — | `test-support/contracts.test.ts` |
