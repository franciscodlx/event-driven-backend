# Ejemplos

Con el stack levantado (`make up`). Cada iteración deja sus ejemplos aquí.

| Archivo | Para qué |
|---|---|
| `payloads/*.json` | cuerpos de `POST /api/orders`, uno por escenario (el `customerId`/monto dispara el escenario) |
| `orders.http` | todas las peticiones listas para VS Code (REST Client) o IntelliJ/PhpStorm (HTTP Client) |
| `iteration-1-saga.sh` | **Iteración 1** — envía cada payload y muestra estado final + historial de la saga, idempotencia y validación |
| `iteration-2-observability.sh` | **Iteración 2** — traza en Jaeger a través de los 3 servicios; caída de pasarela → DLQ → `ops-cli` replay → reembolso |
| `iteration-3-metrics.sh` | **Iteración 3** — tráfico mixto + lectura de métricas con PromQL; alerta real `SagaExpiryStalled` (scheduler caído) y su recuperación |
| `iteration-4-contracts.sh` | **Iteración 4** — `ProcessPayment` v2 en el outbox; contract tests; un v1 legado se acepta (upcaster) y un v99 va a la DLQ |
| `messages/process-payment-v1.json`, `messages/process-payment-v99.json` | **Iteración 4** — sobres crudos para `make inject` (reemplaza los `REEMPLAZA-CON-*`) |
| `../contracts/examples/*.json` | **Iteración 4** — sobre canónico de cada mensaje y versión (los usan los contract tests) |
| `iteration-5-resilience.sh` | **Iteración 5** — Kafka de 3 nodos y 2 consumers; caída de un broker y de un consumer en vivo; auditoría de consistencia |
| `iteration-6-security.sh` | **Iteración 6** — secretos en `.env`; certificado TLS del broker; rechazo de clientes anónimos, contraseñas falsas y accesos fuera de ACL |
| `iteration-7-slos.sh` | **Iteración 7** — estado de los SLOs; carga con SLIs y auditoría; reinicio del collector sin impacto; notificación de Alertmanager |
| `iteration-8-admission.sh` | **Iteración 8** — API en modo worker; control de admisión: 429 + Retry-After con límite bajo y reintento con la misma clave |
| `promql.md` | **Iteración 3** — catálogo de consultas PromQL (throughput, p95, DLQ, outbox, lag, negocio) |

Con `curl`:

```bash
curl -si -X POST localhost:8181/api/orders -H 'Content-Type: application/json' \
  -H "Idempotency-Key: $(uuidgen)" --data @examples/payloads/happy-path.json
```

| Payload | Resultado esperado |
|---|---|
| `happy-path` | `CONFIRMED` |
| `stock-out` | `REJECTED` (sin cobro) |
| `payment-declined` | `CANCELLED`, reserva `RELEASED` |
| `flaky-gateway` | `CONFIRMED` tras 2 reintentos |
| `gateway-down` | `CANCELLED` (~15 s), mensaje en `payment.commands.dlq` |
| `invalid` | `422` con errores por campo |
