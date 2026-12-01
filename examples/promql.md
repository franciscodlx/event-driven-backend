# Consultas PromQL (iteración 3)

Pégalas en http://localhost:8188/graph o en *Explore* de Grafana (http://localhost:8187/explore).
`job` = servicio (`order-service`, `payment-service`, `inventory-service`); `instance` = proceso
(`order-relay`, `order-consumer`, …).

| Pregunta | Consulta |
|---|---|
| ¿Cuántos mensajes/s procesa cada servicio y con qué resultado? | `sum by (job, edb_processing_outcome) (rate(messaging_process_duration_seconds_count[1m]))` |
| ¿Cuál es la latencia p95 por servicio? | `histogram_quantile(0.95, sum by (job, le) (rate(messaging_process_duration_seconds_bucket[5m])))` |
| ¿Qué porcentaje termina en DLQ? | `sum by (job) (rate(messaging_process_duration_seconds_count{edb_processing_outcome="dead_lettered"}[5m])) / sum by (job) (rate(messaging_process_duration_seconds_count[5m]))` |
| ¿Cuántos duplicados descartó el inbox? | `sum by (job) (messaging_process_duration_seconds_count{edb_processing_outcome="duplicate"})` |
| ¿Qué tipo de mensaje se reintenta? | `sum by (job, edb_message_type) (rate(edb_consumer_retries_total[5m]))` |
| ¿El relay publica o reprograma? | `sum by (job, edb_relay_outcome) (rate(edb_outbox_relayed_total[1m]))` |
| ¿Hay backlog en el outbox? ¿de qué antigüedad? | `edb_outbox_pending` · `edb_outbox_oldest_pending_age_seconds` |
| ¿Mensajes del outbox que necesitan intervención? | `edb_outbox_failed > 0` |
| ¿Cuántos pedidos hay por estado? | `sum by (status) (edb_orders)` |
| ¿Cuántos pedidos se confirmaron en la última hora? | `delta(edb_orders{status="CONFIRMED"}[1h])` |
| ¿Hay sagas en curso o vencidas? | `edb_saga_active` · `edb_saga_overdue` |
| ¿Lag por consumer group y tópico? | `sum by (consumergroup, topic) (kafka_consumergroup_lag)` |
| ¿Cuántos mensajes hay en cada DLQ? | `sum by (topic) (kafka_topic_partition_current_offset{topic=~".+\\.dlq"} - kafka_topic_partition_oldest_offset{topic=~".+\\.dlq"})` |
| ¿Latencia HTTP de los servicios Node? | `histogram_quantile(0.95, sum by (job, le) (rate(http_server_request_duration_seconds_bucket[5m])))` |
| ¿Qué alertas están activas? | `ALERTS{alertstate="firing"}` |
| ¿El collector está descartando telemetría? | `rate(otelcol_receiver_refused_metric_points_total[5m])` |
