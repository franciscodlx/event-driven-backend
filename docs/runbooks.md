# Runbooks de alertas

Cada alerta de `infra/prometheus/alerts.yml` enlaza aquí. Estado en vivo: `make alerts` o
http://localhost:8188/alerts · dashboard: http://localhost:8187/d/edb-overview.

## OutboxRelayStalled
**Qué significa:** el mensaje pendiente más antiguo del outbox de `job` tiene más de 60 s. Los eventos no se
pierden (están en la base), pero la saga no avanza.
**Diagnóstico:**
- `make outbox`: ¿crece `pending`?
- Logs del relay: `docker compose logs order-relay` (o el servicio Node) → `Outbox publish failed; retry scheduled`.
- ¿Kafka acepta escrituras? `docker compose ps kafka`, Kafka UI.
**Mitigación:** restablecer Kafka/red; el relay drena solo con backoff. Si el relay está colgado, reiniciarlo
(otro relay en espera toma el *advisory lock*).

## OutboxMessagesFailed
**Qué significa:** mensajes con `status='failed'`: agotaron `OUTBOX_MAX_ATTEMPTS`.
**Diagnóstico:** `SELECT id, type, attempts, last_error FROM outbox_messages WHERE status = 'failed';`
**Mitigación:** corregir la causa y devolverlos a la cola:
`UPDATE outbox_messages SET status = 'pending', attempts = 0, available_at = now() WHERE status = 'failed';`
Es seguro: los consumidores son idempotentes (inbox).

## DeadLetterQueueReceivingMessages
**Qué significa:** llegaron mensajes a `<topic>.dlq` en los últimos 5 min (contrato inválido o reintentos agotados).
**Diagnóstico:** `make dlq-list TOPIC=<topic sin .dlq>` → `dlq-error-class`, `dlq-error-message`, intentos.
Abrir la traza en Jaeger: las cabeceras conservan el `traceparent` original.
**Mitigación:** corregir la causa (dependencia, despliegue, contrato) y
`make dlq-replay TOPIC=<topic> ARGS="--key <orderId>"` (o `--all`). Ver ADR-0006.

## DeadLetterRateHigh
**Qué significa:** más del 5 % de los mensajes de `job` terminan en DLQ durante 5 min: no es un caso aislado.
**Diagnóstico:** panel "Mensajes procesados / s por resultado"; logs `Message sent to dead-letter topic` agrupados
por `errorClass`. ¿Despliegue reciente que cambió un contrato?
**Mitigación:** revertir el despliegue o restaurar la dependencia; después reprocesar la DLQ.

## ConsumerLagHigh
**Qué significa:** el consumer group va más de 100 mensajes atrás durante 2 min.
**Diagnóstico:** ¿el proceso está vivo? (`docker compose ps`) · panel "Reintentos / s" (un mensaje reintentándose
bloquea su partición) · latencia p95.
**Mitigación:** si es carga, escalar consumidores (hasta el número de particiones); si es un mensaje bloqueado,
esperar a que agote reintentos (va a DLQ) o arreglar la dependencia.

## MessageProcessingSlow
**Qué significa:** p95 de procesamiento > 2 s durante 5 min (incluye reintentos con backoff).
**Diagnóstico:** trazas lentas en Jaeger (`process <topic>` con eventos `retry`), consultas SQL en los spans de Node.
**Mitigación:** según la dependencia lenta; revisar `CONSUMER_MAX_ATTEMPTS` / backoff si los reintentos dominan.

## SagaExpiryStalled
**Qué significa:** hay sagas con el plazo vencido durante más de 1 min. `saga:expire` corre cada 5 s, así que el
scheduler no está corriendo y esos pedidos siguen en `PENDING`.
**Diagnóstico:** `docker compose ps order-scheduler`, `docker compose logs order-scheduler`.
**Mitigación:** levantar el scheduler; expira las sagas pendientes en la siguiente pasada (compensaciones incluidas).

## ServiceMetricsMissing
**Qué significa:** `job` no reporta `edb_outbox_pending`: su proceso de relay está caído o no llega al collector.
Mientras dure, las alertas de outbox de ese servicio no pueden dispararse.
**Diagnóstico:** `docker compose ps`; logs del servicio; `docker compose logs otel-collector`.
**Mitigación:** levantar el proceso o el collector.

## ScrapeTargetDown
**Qué significa:** Prometheus no puede leer un *target* (collector, kafka-exporter).
**Diagnóstico:** http://localhost:8188/targets.
**Mitigación:** reiniciar el contenedor afectado; sin collector no hay métricas ni trazas de ningún servicio.
