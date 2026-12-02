# ADR-0012 · API en modo worker (Octane) y control de admisión por trabajo en curso

**Estado:** aceptado

## Contexto
La iteración 7 midió dos problemas (`docs/capacity.md`):
1. **El primer límite era la CPU del API.** FrankenPHP en modo clásico arranca Laravel y el SDK de OpenTelemetry en
   cada petición (~27 ms de CPU por pedido): a 400 pedidos/s el API sólo aceptaba 275/s con p50 de 7,7 s.
2. **La sobrecarga se volvía metaestable.** El API aceptaba todo; cuando el backlog superaba el timeout de la saga, los
   pedidos se cancelaban y sus compensaciones añadían más trabajo al mismo backlog. La consistencia se mantenía, pero
   el SLO de latencia caía al 10 %.

## Decisión
- **Laravel Octane con FrankenPHP en modo worker**: la aplicación arranca una vez por worker y se recicla cada
  `OCTANE_MAX_REQUESTS` peticiones (protege de fugas de memoria). Caddyfile propio (`docker/octane.caddyfile`, el de
  Octane más las métricas de ADR-0011). Los spans se exportan en lotes al menos cada segundo
  (`OTEL_BSP_SCHEDULE_DELAY`), ya no al terminar cada petición. Los procesos de fondo no cambian.
- **Control de admisión por trabajo en curso** en `POST /api/orders`: si hay `ADMISSION_MAX_IN_FLIGHT` sagas sin
  terminar o más, el API responde **429** (`application/problem+json`) con `Retry-After` = tiempo estimado para drenar
  el exceso. El límite sale de la ley de Little: en vuelo = throughput × tiempo de resolución; 1 500 ≈ 300 pedidos/s
  × 5 s, holgado frente al SLO de 10 s.
  - La política es una función pura de aplicación (`AdmissionPolicy`); el conteo es un puerto (`InFlightOrders`)
    sobre `order_sagas.deadline_at`, cacheado 250 ms por worker (un `COUNT` por worker y cuarto de segundo).
  - Un pedido rechazado no crea nada: el cliente reintenta con la **misma** `Idempotency-Key`.
  - El 429 no consume el SLO de disponibilidad (sólo cuentan los 5xx): es el sistema protegiéndose. Se vigila con su
    propia alerta (`OrderAdmissionShedding`, > 1 % durante 5 min ⇒ falta capacidad) y con paneles en Grafana.

## Resultados (`make load`, mismo equipo)
| | Iteración 7 | Octane | Octane, 600/s sin admisión | Octane, 600/s con admisión |
|---|---|---|---|---|
| Carga | 400/s | 400/s | 600/s | 600/s |
| API p95 | 17,5 s | 10,9 ms | 18,8 ms | 14,0 ms |
| Aceptados | 275/s | 400/s | 600/s | ~520/s (13 % → 429) |
| Saga p99 | 250 s | 1,94 s | 53 s | 8,8 s |
| Aceptados dentro del SLO (< 10 s) | 10,7 % | 99,99 % | **51,6 %** | **100 %** |
| Cancelados por timeout | 12 545 | 0 | ~3 000 | **0** |
| Violaciones de consistencia | 0 | 0 | 0 | 0 |

## Consecuencias
- \+ La capacidad sostenida pasa de ~300 a **≥ 400 pedidos/s**, y por encima de lo que el backend drena el sistema
  **degrada con elegancia**: responde rápido "reintenta en N s" en lugar de aceptar pedidos que acabará cancelando.
- \+ La sobrecarga deja de ser metaestable: los pedidos en vuelo quedan acotados, así que el backlog no crece sin
  límite y el sistema se recupera en cuanto baja la carga.
- − Modo worker = estado compartido entre peticiones. Regla: nada de estado de petición en singletons; lo que se
  cachea por worker debe tolerar estar desactualizado (como `CachedInFlightOrders`). Los workers se reciclan.
- − El límite es un número de este equipo: tras escalar hay que volver a medir y ajustarlo. Un límite demasiado
  alto deja volver la falla metaestable; uno demasiado bajo rechaza tráfico que se podría atender.
- − La señal es global: una sola dependencia lenta frena todos los pedidos. Con más tipos de saga convendría un
  límite por tipo o admisión adaptativa (AIMD sobre la latencia observada).
