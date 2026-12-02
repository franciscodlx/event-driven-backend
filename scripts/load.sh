#!/usr/bin/env bash
# Load test + business SLIs (ADR-0011): k6 drives the API at a constant rate, then we wait for every saga
# to settle, audit cross-service consistency and read the saga-duration SLI from Prometheus.
#   make load RATE=20 DURATION=2m
set -euo pipefail
cd "$(dirname "$0")/.."

RATE=${RATE:-20}
DURATION=${DURATION:-2m}
PROMETHEUS=${PROMETHEUS_URL:-http://localhost:8188}
results=$(mktemp -d)
chmod 777 "$results"
network=$(docker compose ps --format '{{.Networks}}' order-api | cut -d, -f1)

echo "▶ Reponiendo stock (fixture)"
./scripts/restock.sh "$((RATE * 600))"

since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
t0=$(date +%s)
printf '\033[1m▶ k6: %s pedidos/s durante %s\033[0m\n' "$RATE" "$DURATION"
set +e
docker run --rm --network "$network" -v "$PWD/load:/scripts:ro" -v "$results:/results" \
  -e RATE="$RATE" -e DURATION="$DURATION" grafana/k6:0.57.0 run --quiet /scripts/orders.js
k6_status=$?
set -e

printf '\n\033[1m▶ Esperando que todas las sagas terminen\033[0m\n'
deadline=$((SECONDS + 300)) report=""
while ((SECONDS < deadline)); do
  report=$(docker compose run --rm -T ops-cli audit --since "$since" --grace 15 --stuck-after 3600 2>/dev/null || true)
  [[ $(jq '.skippedInFlight == 0' <<<"$report" 2>/dev/null) == true ]] && break
  sleep 5
done
settled=$(($(date +%s) - t0))
jq -c '{checkedOrders, byStatus, violations: (.violations | length)}' <<<"$report"

# Prometheus scrapes every 10 s and apps export every 10 s: give the last samples time to land.
sleep 25
window="$((settled + 30))s"
q() { curl -fsS --data-urlencode "query=$1" "$PROMETHEUS/api/v1/query" | jq -r '.data.result[0].value[1] // "n/a"'; }
pct() { awk -v v="$1" 'BEGIN { if (v == "n/a") print v; else printf "%.3f %%", v * 100 }'; }
secs() { awk -v v="$1" 'BEGIN { if (v == "n/a" || v == "NaN") print v; else printf "%.2f s", v }'; }
p50=$(q "histogram_quantile(0.50, sum by (le) (increase(edb_saga_duration_seconds_bucket[$window])))")
p95=$(q "histogram_quantile(0.95, sum by (le) (increase(edb_saga_duration_seconds_bucket[$window])))")
p99=$(q "histogram_quantile(0.99, sum by (le) (increase(edb_saga_duration_seconds_bucket[$window])))")
within=$(q "sum(increase(edb_saga_duration_seconds_bucket{le=\"10.0\"}[$window])) / sum(increase(edb_saga_duration_seconds_count[$window]))")
api_ok=$(q "1 - (sum(increase(caddy_http_request_duration_seconds_count{job=\"order-api\",method=\"POST\",code=~\"5..\"}[$window])) or vector(0)) / sum(increase(caddy_http_request_duration_seconds_count{job=\"order-api\",method=\"POST\"}[$window]))")
lag=$(q "max_over_time(sum(kafka_consumergroup_lag)[$window:10s])")
shed=$(q "sum(increase(caddy_http_request_duration_seconds_count{job=\"order-api\",method=\"POST\",code=\"429\"}[$window])) or vector(0)")

printf '\n\033[1m▶ SLIs del run (%s)\033[0m\n' "$window"
echo "  saga (pedido → estado final): p50 $(secs "$p50") · p95 $(secs "$p95") · p99 $(secs "$p99")"
echo "  SLO latencia (99 % < 10 s):   $(pct "$within") dentro"
echo "  SLO disponibilidad (99,9 %):  $(pct "$api_ok") de POST sin 5xx"
echo "  lag máximo de consumo:        ${lag} mensajes"
echo "  rechazados por admisión (429): $(awk -v v="$shed" 'BEGIN { printf "%d", v }')"
echo "  todas las sagas terminaron en ${settled} s desde el inicio de la carga"
cp "$results/k6-summary.json" "load/last-summary.json" 2>/dev/null || true
rm -rf "$results"

violations=$(jq '.violations | length' <<<"$report")
((violations == 0)) || { jq '.violations' <<<"$report"; echo "✗ consistency violations"; exit 1; }
((k6_status == 0)) || { echo "✗ k6 thresholds failed (API side of the SLOs)"; exit "$k6_status"; }
awk -v v="$within" 'BEGIN { exit !(v != "n/a" && v + 0 >= 0.99) }' ||
  { echo "✗ saga latency SLO missed: $(pct "$within") of orders settled within 10 s (objective 99 %)"; exit 1; }
echo "✓ load test passed"
