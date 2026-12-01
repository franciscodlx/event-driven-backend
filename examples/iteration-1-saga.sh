#!/usr/bin/env bash
# Iteración 1 · Outbox + saga + idempotencia + reintentos/DLQ.
# Envía cada payload de examples/payloads/ y muestra cómo termina el pedido y su saga.
# Uso: ./examples/iteration-1-saga.sh            (con el stack levantado: make up)
set -euo pipefail
cd "$(dirname "$0")"

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}

# Una caída simulada (iteración 2) dejada encendida hace que todos los pagos terminen en timeout.
if [[ $(curl -fsS "$PAYMENTS/simulator/outage" | jq -r '.enabled') == true ]]; then
  echo "⚠ la pasarela estaba en caída simulada; la apago para esta demo (make outage ON=false)"
  curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d '{"enabled":false}' >/dev/null
fi

post() { # post <payload> [idempotency-key] → imprime el cuerpo de la respuesta
  curl -sS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
    -H "Idempotency-Key: ${2:-demo-$(date +%s%N)}" --data @"payloads/$1.json"
}

settle() { # settle <orderId> → espera un estado final y lo imprime con el historial de la saga
  local status
  for _ in $(seq 1 40); do
    status=$(curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status')
    [[ $status =~ ^(CONFIRMED|REJECTED|CANCELLED)$ ]] && break
    sleep 1
  done
  curl -fsS "$ORDERS/orders/$1" | jq -c '.data | {status, statusReason, saga: [.saga.history[].event]}'
}

for payload in happy-path stock-out payment-declined flaky-gateway gateway-down; do
  printf '\n\033[1m▶ %s\033[0m\n' "$payload"
  id=$(post "$payload" | jq -r '.data.id')
  echo "  pedido $id"
  settle "$id"
done

printf '\n\033[1m▶ idempotencia HTTP\033[0m\n'
key="demo-fixed-$(date +%s)"
echo "  1ª: $(post happy-path "$key" | jq -r '.data.id')"
echo "  2ª: $(post happy-path "$key" | jq -r '.data.id')   ← mismo id"
echo "  otro body con la misma key: $(post stock-out "$key" | jq -c .)"

printf '\n\033[1m▶ validación\033[0m\n'
post invalid | jq -c .
