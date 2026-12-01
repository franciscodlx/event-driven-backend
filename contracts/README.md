# Contratos de mensajería

`asyncapi.yaml` es la **fuente de verdad** del contrato entre servicios. Cada servicio tiene un *anti-corruption layer*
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

## Reglas de evolución

1. Cambios **compatibles** (agregar campos opcionales) no suben `version`. Los consumidores ignoran campos desconocidos.
2. Cambios **incompatibles** suben `version` y conviven en el mismo tópico hasta que todos los consumidores migren.
3. Nunca reutilizar un `type` con otro significado. Los tipos son verbos en imperativo (comandos) o pasado (eventos).
4. Los tópicos se crean como infraestructura (`infra/kafka/create-topics.sh`); el auto-create está deshabilitado.
