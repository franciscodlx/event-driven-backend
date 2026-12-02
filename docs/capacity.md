# Capacidad medida (iteraciones 7 y 8)

`make load RATE=<pedidos/s> DURATION=2m`: k6 con tasa de llegada constante contra `POST /api/orders`, mezcla 80 %
pedidos sanos / 10 % pago rechazado / 10 % sin stock. Después de la carga el script espera a que todas las sagas
terminen, ejecuta `ops-cli audit` y lee los SLIs de Prometheus. **Todas las corridas terminaron con 0 violaciones de
consistencia**, incluidas las de sobrecarga.

**Entorno:** un MacBook con Docker Desktop (14 vCPU, 8 GB para la VM), todo en la misma máquina: 3 brokers Kafka con
TLS + SASL, Postgres único para los 3 servicios, 3 `order-consumer`, collector, Prometheus, Grafana, Jaeger y
contenedores de otros proyectos. Los números describen **este** equipo: sirven para comparar cambios, no como
promesa de producción.

## Iteración 8: API en modo worker + control de admisión (ADR-0012)

| Pedidos/s | API p95 | Aceptados | Saga p50 / p99 | Lag máx. | Aceptados < 10 s | Resultado |
|---|---|---|---|---|---|---|
| 400 | 10,9 ms | 400/s | 0,70 s / 1,94 s | 509 | 99,99 % | ✓ **capacidad sostenida** (antes ✗) |
| 600 con admisión | 14,0 ms | ~520/s (13 % → 429) | 2,6 s / 8,8 s | 1 539 | 100 % | ✓ degrada con elegancia |
| 600 sin admisión | 18,8 ms | 600/s | 9,7 s / 53 s | 12 569 | 51,6 % | ✗ ~3 000 cancelados por timeout |

Con el API en modo worker, el límite deja de ser la CPU del API; a 600/s el que se atrasa primero es el inventario
(fila caliente `SKU-001`). El control de admisión mantiene los pedidos en vuelo en ~1 500 y todos los aceptados
dentro del SLO. Sin él, la misma carga vuelve a la falla metaestable.

## Iteración 7: resultado con modo clásico (referencia)

| Pedidos/s | API p95 / p99 | Saga p50 / p99 | Lag máx. | Sagas < 10 s | Resultado |
|---|---|---|---|---|---|
| 20 | 13 ms / 16 ms | 0,39 s / 0,98 s | 9 | 100 % | ✓ |
| 200 | 20 ms / 30 ms | 0,37 s / 0,98 s | 30 | 100 % | ✓ |
| **300** | 49 ms / 86 ms | 0,74 s / 1,92 s | 262 | 100 % | ✓ **capacidad sostenida** |
| 400 | 17,5 s / 17,6 s (sólo aceptó 275/s) | 52 s / 250 s | 21 477 | 10,7 % | ✗ sobrecarga |

**Qué se satura primero, en orden** (a 400/s):
1. **CPU del API.** FrankenPHP en modo clásico arranca Laravel y el SDK de OpenTelemetry en cada petición (~27 ms de
   CPU por pedido; `order-api` llegó a 550 % de CPU a 200/s). Las peticiones hacen cola y k6 descarta iteraciones.
2. **Inventario con una fila caliente.** Todos los pedidos sanos reservan `SKU-001`: con 3 particiones en paralelo
   las transacciones esperan el mismo lock (`Lock:tuple` / `Lock:transactionid` en `pg_stat_activity`).
3. Postgres compartido por los tres servicios (330 % de CPU a 200/s).

## Ajustes y su efecto medido

| Cambio | Antes | Después |
|---|---|---|
| Consumidor Node: 3 particiones en paralelo + commit de offsets en segundo plano (antes 1 partición y un commit síncrono por mensaje) | a 400/s, `inventory.commands` con 94 354 de lag | el inventario deja de ser el primer cuello de botella |
| Relay PHP: lote de 100 → 500 | ~300 mensajes/s publicados; outbox con 195 763 pendientes | 1 229 mensajes/s; outbox ≤ 519 a 400/s |
| `order-consumer` 2 → 3 réplicas + commit asíncrono en PHP | a 200/s: saga p99 1,96 s, lag 136 | a 200/s: saga p99 0,98 s, lag 30 |
| API: timeout OTLP 10 s → 500 ms | reiniciar el collector con 100/s: API p95 **1 383 ms**, máx. 3,2 s, iteraciones descartadas | mismo reinicio: API p95 **15,6 ms**, máx. 53 ms |
| Jaeger con memoria acotada (`max_traces` 20 000) | murió por OOM a 400/s (~10 000 spans/s) | estable |

## Comportamiento en sobrecarga (falla metaestable)
Cuando el lag supera el timeout de paso de la saga (15 s), los pedidos se cancelan aunque estén sanos; cada
cancelación envía compensaciones (`ReleaseStock`, `RefundPayment`) **al mismo backlog**, y las compensaciones que
también vencen se reenvían. La carga de trabajo crece justo cuando el sistema está saturado: tras una corrida de
2 min a 400/s hubo sagas resolviéndose durante varios minutos. La consistencia se conserva (stock liberado, cobros
reembolsados, `make audit` sin violaciones), pero el SLO de latencia se pierde por completo.

Mitigaciones:
1. ✓ **Control de admisión** por pedidos en vuelo (iteración 8, ADR-0012).
2. ✓ **FrankenPHP en modo worker** con Laravel Octane (iteración 8).
3. Pendiente: **más particiones** y repartir el stock caliente; timeout de saga adaptado a la latencia observada.

## Cómo repetir
```bash
make load RATE=200 DURATION=2m     # verde
make load RATE=400 DURATION=2m     # sobrecarga: falla el SLO de latencia, la auditoría sigue limpia
```
Entre corridas en sobrecarga conviene esperar a que el lag vuelva a 0 (`make alerts` / dashboard).
