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
**Qué significa:** hay sagas con el plazo vencido durante más de 1 min. `order-saga-expirer` (`saga:expire --watch`)
revisa cada 2 s, así que el
expirador no está corriendo y esos pedidos siguen en `PENDING`.
**Diagnóstico:** `docker compose ps order-saga-expirer`, `docker compose logs order-saga-expirer`.
**Mitigación:** levantar el expirador; expira las sagas pendientes en la siguiente pasada (compensaciones incluidas).

## ServiceMetricsMissing
**Qué significa:** `job` no reporta `edb_outbox_pending`: su proceso de relay está caído o no llega al collector.
Mientras dure, las alertas de outbox de ese servicio no pueden dispararse.
**Diagnóstico:** `docker compose ps`; logs del servicio; `docker compose logs otel-collector`.
**Mitigación:** levantar el proceso o el collector.

## ScrapeTargetDown
**Qué significa:** Prometheus no puede leer un *target* (collector, kafka-exporter).
**Diagnóstico:** http://localhost:8188/targets.
**Mitigación:** reiniciar el contenedor afectado; sin collector no hay métricas ni trazas de ningún servicio.

## KafkaBrokerDown
**Qué significa:** el clúster tiene menos de 3 brokers vivos. Con 2 se sigue escribiendo (`min.insync.replicas=2`);
con 1, los productores `acks=all` fallan y los outbox acumulan (los relays reintentan, no se pierde nada).
**Diagnóstico:** `docker compose ps kafka kafka-2 kafka-3` · logs del nodo caído · panel "Clúster Kafka".
**Mitigación:** levantar el nodo (`docker compose start kafka-2`); se pone al día solo. Si falta disco, ampliar
antes de arrancar.

## KafkaUnderReplicatedPartitions
**Qué significa:** hay particiones con menos réplicas en sincronía de las configuradas (normalmente porque un
broker está caído o recuperándose). Un fallo más en esas particiones las dejaría sin escritura.
**Diagnóstico:** `docker compose exec kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server localhost:9092 --describe --under-replicated-partitions`
**Mitigación:** recuperar el broker afectado; si persiste con todos vivos, revisar red/disco del nodo rezagado.

## ConsumerGroupShrunk
**Qué significa:** el grupo `order-service` tiene menos de 2 miembros: una réplica de `order-consumer` no está
corriendo. El sistema funciona (la otra tomó sus particiones) pero sin redundancia.
**Diagnóstico:** `docker compose ps order-consumer` · logs de la réplica.
**Mitigación:** `docker compose up -d order-consumer`. Tras una caída, ejecutar `make audit` para confirmar que
no quedaron sagas inconsistentes.

## Operación · rotar secretos
No es una alerta, pero es el procedimiento que pide ADR-0010.
- **Contraseña de un servicio en Kafka** (JAAS estático): editar el valor en `.env` y `docker compose up -d` (recrea los
  brokers uno a uno con la nueva lista de usuarios y el servicio con su nueva contraseña). Con 3 brokers y min ISR 2
  no hay pérdida de escritura si se reinician de a uno.
- **Contraseñas de Postgres**: se fijan al inicializar el volumen. En local, `make reset`; en un entorno con datos,
  `ALTER USER … PASSWORD …` y luego actualizar `.env` y reiniciar el servicio.
- **CA / certificado de brokers**: borrar el volumen `kafka-secrets` (y `kafka-ca`) y `docker compose up -d`; todos los
  clientes reciben la nueva CA al recrearse.
- Tras cualquier rotación: `make e2e` (el escenario 12 verifica que las credenciales viejas o ajenas no entran).
