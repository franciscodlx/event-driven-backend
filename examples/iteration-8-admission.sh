#!/usr/bin/env bash
# Iteración 8 · API en modo worker (Octane) y control de admisión (429 + Retry-After).
# Uso: ./examples/iteration-8-admission.sh   (con el stack levantado: make up; ~1.5 min)
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}
bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
outage() { curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d "{\"enabled\":$1}" >/dev/null; }
wait_api() { timeout 120 bash -c "until curl -fsS ${ORDERS%/api}/up >/dev/null 2>&1; do sleep 2; done"; }
restore() { outage false 2>/dev/null || true; docker compose up -d order-api >/dev/null 2>&1 || true; }
trap restore EXIT

bold "A. Modo worker: Laravel ya arrancado en cada worker de FrankenPHP"
for _ in 1 2 3; do
  curl -s -o /dev/null -w "  POST /api/orders → %{http_code} en %{time_total} s\n" -X POST "$ORDERS/orders" \
    -H 'Content-Type: application/json' -H "Idempotency-Key: demo-$(date +%s%N)" --data @examples/payloads/happy-path.json
done
echo "  (en modo clásico cada petición arrancaba Laravel: ~13 ms y ~27 ms de CPU; detalles en docs/capacity.md)"

bold "B. Control de admisión: límite bajado a 5 pedidos en vuelo y pasarela caída (las sagas no terminan)"
ADMISSION_MAX_IN_FLIGHT=5 docker compose up -d order-api >/dev/null 2>&1 && wait_api
outage true
sleep 3
keys=()
for i in $(seq 1 8); do
  key="demo-admission-$(date +%s%N)"; keys+=("$key")
  out=$(curl -s -D - -o /tmp/edb-body.json -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
    -H "Idempotency-Key: $key" --data @examples/payloads/happy-path.json)
  code=$(head -1 <<<"$out" | awk '{print $2}')
  retry=$(grep -i '^retry-after:' <<<"$out" | tr -d '\r' | awk '{print $2}' || true)
  printf '  pedido %d → %s%s\n' "$i" "$code" "${retry:+  (Retry-After: ${retry} s · $(jq -r .title /tmp/edb-body.json))}"
done
rm -f /tmp/edb-body.json

bold "C. Las sagas vencen y se compensan; el trabajo en curso baja y el reintento con la MISMA clave entra"
outage false
echo "  esperando a que las sagas retenidas venzan (~20 s)…"
for _ in $(seq 1 40); do
  inflight=$(docker compose exec -T postgres psql -U postgres -d orders -tAc "select count(*) from order_sagas where deadline_at is not null")
  ((inflight < 5)) && break
  sleep 2
done
echo "  pedidos en vuelo: $inflight"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: ${keys[7]}" --data @examples/payloads/happy-path.json)
echo "  reintento del pedido 8 con su misma Idempotency-Key → $code"

bold "D. Con carga real"
echo "  make load RATE=600 DURATION=2m    → ~13 % rechazado con 429, 100 % de los aceptados dentro del SLO"
echo "  Grafana: paneles 'aceptados vs rechazados' y 'en vuelo vs límite' en http://localhost:8187/d/edb-overview"
