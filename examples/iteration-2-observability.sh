#!/usr/bin/env bash
# Iteración 2 · Trazas distribuidas (OpenTelemetry → Jaeger) + replay de DLQ con ops-cli.
# Uso: ./examples/iteration-2-observability.sh   (con el stack levantado: make up)
set -euo pipefail
cd "$(dirname "$0")"

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}
JAEGER=${JAEGER_URL:-http://localhost:8186}

wait_status() { # wait_status <orderId> <status>
  for _ in $(seq 1 60); do
    [[ $(curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status') == "$2" ]] && return 0
    sleep 1
  done
  return 1
}
outage() { curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d "{\"enabled\":$1}" >/dev/null; }
trap 'outage false 2>/dev/null || true' EXIT

printf '\033[1m▶ A. Una traza a través de los 3 servicios\033[0m\n'
headers=$(mktemp)
id=$(curl -fsS -D "$headers" -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: demo-$(date +%s%N)" --data @payloads/happy-path.json | jq -r '.data.id')
trace=$(awk 'tolower($1) == "x-trace-id:" {print $2}' "$headers" | tr -d '\r'); rm -f "$headers"
wait_status "$id" CONFIRMED && echo "  pedido $id → CONFIRMED"
# Los spans se exportan en lotes (Node cada ~5 s, PHP al quedar ocioso): espera a ver los 3 servicios.
for _ in $(seq 1 20); do
  services=$(curl -fsS "$JAEGER/api/traces/$trace" 2>/dev/null | jq -r '[.data[0].processes[].serviceName] | unique | length' 2>/dev/null || echo 0)
  [[ $services == 3 ]] && break
  sleep 1
done
curl -fsS "$JAEGER/api/traces/$trace" | jq -r '.data[0] as $t | $t.spans | sort_by(.startTime)[]
  | select(.operationName | test("^(POST|send|process)"))
  | "  \($t.processes[.processID].serviceName | .[0:17] | . + " " * (18 - length))\(.operationName)"'
echo "  → abre $JAEGER/trace/$trace"

printf '\n\033[1m▶ B. Caída de la pasarela → DLQ → la saga cancela\033[0m\n'
outage true && echo "  pasarela CAÍDA"
id=$(curl -fsS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: demo-$(date +%s%N)" --data @payloads/happy-path.json | jq -r '.data.id')
echo "  pedido $id (esperando timeout de la saga, ~20 s)…"
wait_status "$id" CANCELLED && echo "  → CANCELLED, stock liberado"
outage false && echo "  pasarela RESTABLECIDA"

printf '\n\033[1m▶ C. ops-cli: listar y reprocesar la DLQ\033[0m\n'
docker compose run --rm -T ops-cli dlq list payment.commands 2>/dev/null |
  jq --arg k "$id" '.letters[] | select(.key == $k)'
docker compose run --rm -T ops-cli dlq replay payment.commands --key "$id" 2>/dev/null | jq -c '.replayed'

for _ in $(seq 1 30); do
  status=$(curl -fsS "$PAYMENTS/payments/$id" 2>/dev/null | jq -r '.data.status' || true)
  [[ $status == REFUNDED ]] && break
  sleep 1
done
echo "  pago: ${status:-?}  ← se cobró tarde y la saga lo reembolsó (el pedido sigue CANCELLED)"
