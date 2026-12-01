#!/usr/bin/env bash
# Iteración 4 · Contratos verificables y evolución de esquemas (JSON Schema + contract tests + upcasters).
# Uso: ./examples/iteration-4-contracts.sh   (con el stack levantado: make up; ~1 min)
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}
JAEGER=${JAEGER_URL:-http://localhost:8186}

bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
post() { curl -fsS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: demo-$(date +%s%N)-$RANDOM" --data @"examples/payloads/$1.json" | jq -r '.data.id'; }
wait_status() { for _ in $(seq 1 60); do [[ $(curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status') == "$2" ]] && return 0; sleep 1; done; return 1; }
outage() { curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d "{\"enabled\":$1}" >/dev/null; }
# inject <examples/messages/file> <orderId> → publica el sobre con ese pedido y un id nuevo
inject() {
  local file; file=$(mktemp)
  # El importe es el total real del pedido (si existe): un cobro distinto lo detectaría `make audit`.
  local cents; cents=$(curl -fsS "$ORDERS/orders/$2" 2>/dev/null | jq '.data.total.cents // 30000' || echo 30000)
  jq --arg o "$2" --arg id "$(uuidgen | tr 'A-Z' 'a-z')" --argjson c "$cents" \
    '.id = $id | .aggregateId = $o | .correlationId = $o | .payload.orderId = $o
     | if .payload.amount then .payload.amount.cents = $c else .payload.amountCents = $c end' "$1" >"$file"
  make --no-print-directory inject TOPIC=payment.commands FILE="$file" | sed 's/^/  /'
  rm -f "$file"
}
trap 'outage false 2>/dev/null || true' EXIT

bold "A. Lo que viaja hoy: ProcessPayment v2 (importe como objeto)"
id=$(post happy-path)
wait_status "$id" CONFIRMED
docker compose exec -T postgres psql -U orders -d orders -tAc \
  "SELECT payload FROM outbox_messages WHERE type = 'ProcessPayment' AND message_key = '$id'" |
  jq '{type, version, payload}'

bold "B. Contract tests: productor y consumidor contra contracts/schemas (sin broker)"
make --no-print-directory contracts 2>&1 | grep -E '"tool"|Tests' | sed 's/^/  /'

bold "C. Un productor viejo todavía manda ProcessPayment v1 → payment-service lo convierte (upcaster)"
outage true
legacy=$(post happy-path)
echo "  pedido $legacy: pasarela caída → la saga lo cancela (~20 s)…"
wait_status "$legacy" CANCELLED && outage false
inject examples/messages/process-payment-v1.json "$legacy"
for _ in $(seq 1 30); do
  status=$(curl -fsS "$PAYMENTS/payments/$legacy" 2>/dev/null | jq -r '.data.status' || true)
  [[ $status == REFUNDED ]] && break
  sleep 1
done
echo "  pago: ${status:-?}  ← el v1 se cobró y, como el pedido ya estaba cancelado, la saga lo reembolsó"
sleep 6 # exportación de spans
trace=$(curl -fsS -G "$JAEGER/api/traces" --data-urlencode service=payment-service --data-urlencode limit=1 \
  --data-urlencode 'tags={"edb.message.upcasted_from":"1"}' | jq -r '.data[0].traceID // empty')
[[ -n $trace ]] && echo "  span con edb.message.upcasted_from=1 → $JAEGER/trace/$trace"

bold "D. Un productor del futuro manda v99 → no se adivina: va a la DLQ"
future=$(uuidgen | tr 'A-Z' 'a-z')
inject examples/messages/process-payment-v99.json "$future"
for _ in $(seq 1 15); do
  error=$(docker compose run --rm -T ops-cli dlq list payment.commands 2>/dev/null |
    jq -r --arg k "$future" '.letters[] | select(.key == $k) | .error')
  [[ -n $error ]] && break
  sleep 2
done
echo "  payment.commands.dlq: ${error:-?}"
echo "  → cuando payment-service entienda v99: make dlq-replay TOPIC=payment.commands ARGS=\"--key $future\""
