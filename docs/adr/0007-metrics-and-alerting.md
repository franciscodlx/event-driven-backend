# ADR-0007 · Métricas y alertas: OpenTelemetry → Collector → Prometheus

**Estado:** aceptado

## Contexto
Las trazas (ADR-0005) explican *un* pedido; no dicen si el sistema está sano. Las preguntas de operación son
agregadas: ¿se está publicando el outbox?, ¿cuánto lag tiene cada consumer group?, ¿llegan mensajes a la DLQ?,
¿hay sagas colgadas? Y deben responderse **antes** de que un cliente pregunte por su pedido.

## Decisión
- **Un solo pipeline de telemetría.** Todos los procesos exportan trazas y métricas por OTLP a un
  **OpenTelemetry Collector**; éste reenvía trazas a Jaeger y expone las métricas para que **Prometheus** las
  lea. Cambiar de backend (Tempo, Mimir, un SaaS) es editar `infra/otel-collector/config.yaml`, no los servicios.
- **Mismas métricas en los dos kits** (`MessagingMetrics` en PHP y TS, sólo API de OpenTelemetry):

  | Instrumento | Tipo | Para qué |
  |---|---|---|
  | `messaging.process.duration` (s) | histograma · destino, grupo, tipo, **resultado** | throughput, latencia, ratio a DLQ |
  | `edb.consumer.retries` | contador | reintentos en sitio (dependencia intermitente) |
  | `edb.outbox.relayed` | contador · `published`/`retry_scheduled`/`failed` | salud del relay |
  | `edb.outbox.pending` / `failed` / `oldest_pending_age` (s) | gauges observables | backlog y relay atascado |
  | `edb.orders{status}`, `edb.saga.active`, `edb.saga.overdue` | gauges observables (order-service) | negocio y scheduler |

  Los gauges se **muestrean de la base** en cada exportación, sólo en el proceso que corre el relay (uno por base).
- **Lag de Kafka y tamaño de DLQ** no se instrumentan en las apps: los da `kafka-exporter` leyendo el broker
  (`kafka_consumergroup_lag`, offsets de `*.dlq`), así siguen visibles aunque el consumidor esté caído.
- **PHP sin hilos:** el SDK sólo exporta cuando se le pide. `TelemetryFlusher` exporta métricas cada
  `OTEL_METRIC_EXPORT_INTERVAL` desde el bucle del relay/consumer (`tick()`), y trazas al quedar ocioso.
  Sólo los procesos largos (relay, consumer) exportan métricas: una petición HTTP o un comando programado
  reiniciaría los contadores acumulativos en cada ejecución.
- **Etiquetas:** `job` = `service.name`, `instance` = `service.instance.id` (fijado por proceso en compose). El
  collector descarta atributos de recurso de alta cardinalidad (pid, argumentos).
- **Alertas como código** (`infra/prometheus/alerts.yml`), cada una con runbook (`docs/runbooks.md`) y **tests
  unitarios con `promtool`** (`alerts.test.yml`, `make alerts-test`, en CI). Se alerta sobre síntomas:
  relay atascado, mensajes fallidos, llegadas a DLQ, ratio de DLQ, lag, latencia p95, sagas vencidas, servicio
  sin métricas, *scrape* caído.
- **Grafana** con datasources (Prometheus, Jaeger) y dashboard provisionados desde el repo, sin edición manual.

## Consecuencias
- \+ Las alertas detectan los modos de fallo propios del patrón (outbox, DLQ, saga) y no sólo CPU/memoria.
- \+ Métricas, trazas y logs comparten nombres (`messaging.destination.name`, `edb.message.type`…).
- − Los gauges los produce el mismo proceso que vigilan: si el relay muere, `OutboxRelayStalled` no puede
  dispararse. Lo cubre `ServiceMetricsMissing` (las series expiran en el collector a 1 min).
- − `edb.orders` es un conteo total por estado; las tasas se derivan con `delta()`. Con retención de pedidos
  habría que pasar a contadores emitidos por la saga.
- − Sin Alertmanager: las alertas se ven en Prometheus/Grafana. Producción: Alertmanager (o Grafana Alerting)
  con rutas por `severity`.
