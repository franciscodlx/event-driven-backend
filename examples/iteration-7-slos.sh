#!/usr/bin/env bash
# Iteración 7 · SLOs, alertas por presupuesto de error, notificaciones y capacidad.
# Uso: ./examples/iteration-7-slos.sh   (con el stack levantado: make up; ~4 min)
set -euo pipefail
cd "$(dirname "$0")/.."

PROMETHEUS=${PROMETHEUS_URL:-http://localhost:8188}
bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
q() { curl -fsS --data-urlencode "query=$1" "$PROMETHEUS/api/v1/query" | jq -r '.data.result[0].value[1] // "sin datos"'; }
pct() { awk -v v="$1" 'BEGIN { if (v + 0 == v) printf "%.3f %%", v * 100; else print v }'; }

bold "A. Los dos SLOs y su estado (ventana de 1 h)"
echo "  Disponibilidad — 99,9 % de POST /api/orders sin 5xx:  $(pct "$(q '1 - (slo:order_api_availability:error_ratio_rate1h or vector(0))')")"
echo "  Latencia       — 99 % de pedidos resueltos en < 10 s: $(pct "$(q '1 - (slo:saga_latency:error_ratio_rate1h or vector(0))')")"
echo "  (recording rules en infra/prometheus/slos.yml; alertas critical = 14,4× en 1 h, warning = 6× en 6 h)"

bold "B. Un minuto de carga a 100 pedidos/s: k6 + SLIs + auditoría"
make --no-print-directory load RATE=100 DURATION=1m 2>&1 |
  grep -E "requests|latency|byStatus|saga \(|SLO|lag|passed|✗" | sed 's/^/  /'

bold "C. La telemetría no puede tumbar el API: se reinicia el collector en plena carga"
network=$(docker compose ps --format '{{.Networks}}' order-api | cut -d, -f1)
(sleep 10; docker compose restart otel-collector >/dev/null 2>&1; echo "  [collector reiniciado]") &
docker run --rm --network "$network" -v "$PWD/load:/scripts:ro" -v /tmp:/results -e RATE=50 -e DURATION=30s \
  grafana/k6:0.57.0 run --quiet /scripts/orders.js 2>&1 | grep -E "latency|dropped" | sed 's/^/  /'
wait
echo "  (con el timeout OTLP por defecto de 10 s, el mismo reinicio subía el p95 a ~1,4 s: docs/capacity.md)"

bold "D. Cadena de notificación: Alertmanager → receptor 'pager' (critical) o 'ticket' (warning)"
make --no-print-directory notify-test | sed 's/^/  /'
sleep 12
make --no-print-directory notifications | tail -5 | sed 's/^/  /'
echo "  Alertmanager: http://localhost:8189 · dashboard (fila SLOs): http://localhost:8187/d/edb-overview"
