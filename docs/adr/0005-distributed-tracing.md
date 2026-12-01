# ADR-0005 · Trazas distribuidas con OpenTelemetry a través del outbox

**Estado:** aceptado

## Contexto
Un pedido atraviesa 3 servicios, 2 lenguajes y 4 saltos asíncronos. Con logs + `correlationId` se puede
reconstruir la historia con `grep`, pero no se ve **dónde se fue el tiempo** ni el árbol causa → efecto.
Las librerías de auto-instrumentación de Kafka no sirven aquí: el mensaje no se publica en la petición que lo
originó, sino **después y en otro proceso** (el relay del outbox).

## Decisión
- Contexto **W3C Trace Context** (`traceparent`/`tracestate`), propagadores estándar de OpenTelemetry.
- El contexto se **persiste con la fila del outbox** (`outbox_messages.trace_context`) en la misma transacción.
  El relay lo restaura y publica bajo un span `PRODUCER` (`send <topic>`) hijo de ese contexto; el contexto del
  span viaja en las **cabeceras Kafka**.
- El `MessageConsumer` abre un span `CONSUMER` (`process <topic>`) hijo de las cabeceras y lo deja **activo** mientras
  corre el handler: lo que el handler escribe en el outbox hereda la traza. Resultado: una traza continua
  `POST /api/orders → send → process (inventory) → send → process (saga) → send → process (payment) → …`.
- Reintentos = eventos `retry` en el span; DLQ = span con estado `ERROR` y la excepción registrada. Las cabeceras se
  copian a la DLQ, así que un *replay* (ADR-0006) continúa la traza original.
- Los kits dependen **sólo de la API** de OpenTelemetry (`MessageTracing` en PHP y TS, equivalentes). Sin SDK
  configurado todo es no-op (tests, scripts). El SDK lo activa el proceso:
  - PHP: `OTEL_PHP_AUTOLOAD_ENABLED=true` + variables `OTEL_*`; middleware `TraceRequests` (span `SERVER`,
    devuelve `X-Trace-Id`). Los workers hacen `flush` al quedar ociosos: se conserva el batching bajo carga sin
    retrasar trazas cuando no hay tráfico.
  - Node: `node --import @edb/telemetry/register` (paquete aparte) carga el SDK + instrumentación de `http` y `pg`
    (`requireParentSpan`, para que el polling del relay no genere ruido).
- Logs: `traceId`/`spanId` en cada línea en ambos stacks (procesador Monolog / mixin de pino).
- Backend local: Jaeger v2, detrás de un OpenTelemetry Collector desde ADR-0007 (los servicios sólo conocen el collector).

## Consecuencias
- \+ Una sola vista de extremo a extremo, latencias por salto y errores visibles sin cambiar código de negocio.
- \+ Estándar abierto: Jaeger, Tempo, Honeycomb, Datadog… sin tocar las aplicaciones.
- − Una columna más en el outbox (~100 bytes por mensaje).
- − Los timeouts de la saga (`saga:expire`) abren trazas nuevas: el contexto del pedido no se guarda en la saga.
  Si se necesita, el siguiente paso es persistir `trace_context` también en `order_sagas` y usar *span links*.
