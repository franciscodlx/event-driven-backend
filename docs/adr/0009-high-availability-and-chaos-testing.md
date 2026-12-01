# ADR-0009 · Alta disponibilidad, failover acotado y pruebas de caos

**Estado:** aceptado

## Contexto
Los patrones (outbox, inbox, saga, DLQ) prometen no perder ni duplicar efectos, pero hasta ahora sólo se
probaban con todo sano o con fallos simulados en la pasarela. Kafka era un único broker (RF=1): su caída
paraba todo el sistema. Y no había forma de **demostrar** después de un incidente que pedidos, pagos y stock
siguen cuadrando entre los tres servicios.

## Decisión
- **Kafka de 3 nodos KRaft** (broker + controller). Tópicos con `replication.factor=3` y
  `min.insync.replicas=2`; productores `acks=all` (PHP además idempotente). Un nodo puede caer sin perder
  escrituras ni disponibilidad; con dos caídos los productores se bloquean y el outbox acumula (no se pierde).
  Los clientes arrancan desde los tres brokers.
- **Consumidores redundantes:** `order-consumer` corre 2 réplicas del mismo grupo; Kafka reparte las
  particiones y las reasigna si una muere. Cada réplica reporta métricas como su propia `instance`.
- **Failover acotado — `session.timeout.ms` = 10 s** (`KAFKA_SESSION_TIMEOUT_MS`, antes 45 s en librdkafka y
  30 s en KafkaJS). Un miembro que muere sin avisar retiene sus particiones hasta que expira la sesión; si eso
  supera el timeout de paso de la saga (15 s), las respuestas llegan tarde y **se cancelan pedidos sanos**.
  Regla: `session.timeout.ms` + rebalanceo < `SAGA_STEP_TIMEOUT_SECONDS`.
- **Auditoría de consistencia entre servicios** (`ops-cli audit`, `make audit`): lee las tres bases en
  modo sólo lectura y verifica las invariantes de la saga:

  | Estado del pedido | Pago permitido | Reserva permitida |
  |---|---|---|
  | `CONFIRMED` | `COMPLETED` por el total exacto | `RESERVED` |
  | `REJECTED` | ninguno | `REJECTED` o ninguna |
  | `CANCELLED` | ninguno, `DECLINED` o `REFUNDED` | ninguna, `REJECTED` o `RELEASED` |

  además de `PENDING` atascados, stock negativo y `products.reserved` = suma de reservas activas. La lógica es
  una función pura (probada en unitarios); los pedidos que cambiaron hace menos de `--grace` s no se juzgan.
  Es una herramienta de operación: los servicios siguen sin leer bases ajenas.
- **Prueba de caos** (`make chaos`): 120 pedidos concurrentes durante ~70 s mientras caen, en secuencia,
  payment-service (SIGKILL), el broker `kafka-2` (25 s), una réplica de `order-consumer` (SIGKILL), Postgres
  (congelado 5 s) y `order-relay` (reinicio). Pasa sólo si todos los pedidos son aceptados (el cliente reintenta
  con la misma `Idempotency-Key`), todas las sagas terminan, la auditoría no encuentra violaciones y Kafka vuelve
  a estar completamente replicado.
- **Timeouts de saga en un worker dedicado** (`order-saga-expirer`, `saga:expire --watch`): con `schedule:work`, las
  tareas de menos de un minuto dependen del reloj de pared y se traban cuando éste salta (NTP, VM pausada; lo vimos
  al suspenderse el equipo durante las pruebas). Un bucle de intervalo fijo, como el relay, no tiene ese problema.
- **Alertas nuevas:** `KafkaBrokerDown`, `KafkaUnderReplicatedPartitions`, `ConsumerGroupShrunk`.

## Resultados (medidos con `make chaos`)
| | session timeout por defecto (45 s / 30 s) | 10 s |
|---|---|---|
| Pedidos aceptados | 120/120 | 120/120 |
| Violaciones de consistencia | 0 | 0 |
| Cancelados por timeout de la saga | 76 | 0 |

La consistencia nunca se rompió (los patrones compensan), pero con el failover lento la mayoría de los pedidos
terminaba cancelada: la disponibilidad dependía de un parámetro de Kafka, no del código.

## Consecuencias
- \+ Fallos de infraestructura habituales no pierden pedidos, no cobran dos veces y no cancelan pedidos sanos.
- \+ La auditoría convierte "eventual consistency" en algo verificable después de cada incidente o despliegue.
- − Tres brokers triplican almacenamiento y memoria (heap acotado a 384 MB por nodo en local).
- − **Hallazgo:** los reintentos bloqueantes (ordenados por partición, ADR-0003) bajo una tasa alta de fallos
  transitorios provocan *head-of-line blocking*: con 20 % de pedidos `cust-flaky`, los mensajes detrás de un
  reintento esperan y vencen sagas. Mitigaciones si el tráfico real se parece a eso: más particiones, timeout de
  saga mayor o *retry topics* no bloqueantes (perdiendo el orden estricto por clave).
- − La auditoría lee todas las reservas para la invariante de stock: en producción se acotaría por ventana o se
  calcularía sobre una réplica analítica.
