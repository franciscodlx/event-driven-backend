# Ejemplos

Con el stack levantado (`make up`). Cada iteración deja sus ejemplos aquí.

| Archivo | Para qué |
|---|---|
| `payloads/*.json` | cuerpos de `POST /api/orders`, uno por escenario (el `customerId`/monto dispara el escenario) |
| `orders.http` | todas las peticiones listas para VS Code (REST Client) o IntelliJ/PhpStorm (HTTP Client) |
| `iteration-1-saga.sh` | **Iteración 1** — envía cada payload y muestra estado final + historial de la saga, idempotencia y validación |
| `iteration-2-observability.sh` | **Iteración 2** — traza en Jaeger a través de los 3 servicios; caída de pasarela → DLQ → `ops-cli` replay → reembolso |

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
