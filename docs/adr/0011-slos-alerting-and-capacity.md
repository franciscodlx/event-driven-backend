# ADR-0011 · SLOs, alertas por presupuesto de error, notificaciones y capacidad medida

**Estado:** aceptado

## Contexto
Las alertas de la iteración 3 avisan de **causas** (relay atascado, lag, DLQ) pero no responden la pregunta del
negocio: ¿los clientes reciben el servicio prometido? Además sólo se veían en Prometheus (nadie era notificado) y
no sabíamos cuánta carga soporta el sistema ni qué se rompe primero.

## Decisión
- **Dos SLOs**, elegidos desde el punto de vista del cliente:

  | SLO | SLI | Fuente |
  |---|---|---|
  | Disponibilidad: **99,9 %** de los `POST /api/orders` sin 5xx | errores 5xx / total de POST | métricas HTTP de Caddy (FrankenPHP), puerto interno `:9180` |
  | Latencia de negocio: **99 %** de los pedidos llegan a su estado final en **< 10 s** | pedidos > 10 s / total | `edb.saga.duration` (pedido recibido → CONFIRMED/REJECTED/CANCELLED) |

  `edb.saga.duration` se registra con un puerto de aplicación (`SagaOutcomes`) **después del commit**: un intento
  que se revierte y se reintenta no cuenta dos veces.
- **Alertas multi-ventana y multi-burn-rate** (SRE Workbook): `critical` si en 1 h **y** 5 min se quema 14,4× el
  presupuesto (2 % del mes en una hora → guardia); `warning` si en 6 h **y** 30 min se quema 6× (ticket). La ventana
  corta evita seguir avisando cuando el problema ya pasó; la larga evita avisar por picos. Recording rules por
  ventana en `infra/prometheus/slos.yml`, probadas con promtool (quema rápida, lenta, tráfico sano y pico breve).
- **Alertmanager**: `critical → pager`, resto `→ ticket`; inhibiciones para notificar la causa y no sus síntomas
  (broker caído ⇒ no avisar de particiones sub-replicadas; SLO en `critical` ⇒ no duplicar el `warning`). En local
  ambos receptores son un webhook que registra lo recibido (`make notifications`, `make notify-test`).
- **Prueba de carga** (`make load`, k6 con tasa de llegada constante — un sistema lento se ve como latencia, no
  como menos carga), que después espera a que todas las sagas terminen, ejecuta `ops-cli audit` y lee los SLIs de
  Prometheus. Falla si se incumple cualquiera de los dos SLOs o hay violaciones de consistencia.
- **Ajustes guiados por la medición** (detalle y números en `docs/capacity.md`): consumidor de Node con particiones
  en paralelo y commit de offsets en segundo plano; commit asíncrono en PHP; 3 réplicas de `order-consumer` (una por
  partición); lote del relay a 500; timeout OTLP de 500 ms en el API; Jaeger acotado y muestreo configurable.

## Consecuencias
- \+ Se alerta sobre lo que el cliente nota, con urgencia proporcional al presupuesto consumido.
- \+ Capacidad conocida: **~300 pedidos/s** sostenidos con ambos SLOs en este equipo; se sabe qué se satura primero.
- \+ Hallazgo: **la telemetría estaba en el camino crítico**. Con el collector reiniciándose, el export de spans
  (10 s de timeout × reintentos) agotaba los hilos de FrankenPHP: p95 del API de 15 ms → 1,4 s a sólo 100 pedidos/s.
  Con el timeout acotado a 500 ms, el mismo reinicio no se nota.
- − Bajo sobrecarga sostenida el sistema entra en una **falla metaestable**: el lag supera el timeout de la saga, los
  pedidos se cancelan y sus compensaciones agregan más carga al mismo backlog. La consistencia se mantiene (0
  violaciones en todas las corridas) pero el SLO de latencia se pierde por completo. Mitigaciones pendientes:
  control de admisión en el API (429 cuando el lag supera un umbral) y FrankenPHP en modo worker.
- − Los SLOs necesitan tráfico: con muy pocas peticiones un solo error dispara la tasa. En producción se añade un
  umbral mínimo de eventos o se alerta sobre el presupuesto restante de 30 días.
