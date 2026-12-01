#!/usr/bin/env bash
# Iteración 3 · Métricas y alertas (OpenTelemetry → Collector → Prometheus → Grafana).
# Uso: ./examples/iteration-3-metrics.sh [pedidos]   (con el stack levantado: make up; ~3 min)
#   A. genera tráfico mixto y lee las métricas clave con PromQL
#   B. provoca una alerta real: expirador de sagas parado → sagas vencidas → SagaExpiryStalled → se recupera
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PROMETHEUS=${PROMETHEUS_URL:-http://localhost:8188}
GRAFANA=${GRAFANA_URL:-http://localhost:8187}
N=${1:-20}

bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
post() { curl -fsS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: demo-$(date +%s%N)-$RANDOM" --data @"examples/payloads/$1.json" | jq -r '.data.id'; }
status() { curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status'; }
# promql <query> → "labels  valor" por serie
promql() {
  curl -fsS --data-urlencode "query=$1" "$PROMETHEUS/api/v1/query" | jq -r '.data.result[]
    | "    \(.metric | del(.__name__) | to_entries | map(.value) | join(" · ") | if . == "" then "total" else . end)\t\(.value[1] | tonumber | . * 1000 | round / 1000)"' |
    column -t -s $'\t'
}
alert_state() { # alert_state <alertname> → firing | pending | inactive
  curl -fsS "$PROMETHEUS/api/v1/alerts" | jq -r --arg a "$1" '[.data.alerts[] | select(.labels.alertname == $a) | .state] | first // "inactive"'
}
trap 'docker compose start order-saga-expirer >/dev/null 2>&1 || true' EXIT

bold "A. $N pedidos de tráfico mixto (feliz, reintentos, rechazo, compensación)"
payloads=(happy-path happy-path flaky-gateway stock-out payment-declined)
for i in $(seq 1 "$N"); do post "${payloads[$((i % ${#payloads[@]}))]}" >/dev/null; done
echo "  enviados; esperando exportación (cada 10 s) + scrape (cada 10 s)…"
sleep 25

echo "  Mensajes procesados por servicio y resultado:"
promql 'sum by (job, edb_processing_outcome) (messaging_process_duration_seconds_count)'
echo "  Latencia p95 de procesamiento (s, últimos 5 min):"
promql 'histogram_quantile(0.95, sum by (job, le) (rate(messaging_process_duration_seconds_bucket[5m])))'
echo "  Reintentos en sitio (pasarela intermitente):"
promql 'sum by (job, edb_message_type) (edb_consumer_retries_total)'
echo "  Mensajes publicados por el relay:"
promql 'sum by (job, edb_relay_outcome) (edb_outbox_relayed_total)'
echo "  Pedidos por estado (gauge desde la base):"
promql 'sum by (status) (edb_orders)'
echo "  Lag por consumer group (kafka-exporter):"
promql 'sum by (consumergroup) (kafka_consumergroup_lag)'

bold "B. Alerta real: el expirador de sagas se cae y las sagas vencidas no expiran"
docker compose stop order-saga-expirer >/dev/null 2>&1 && echo "  order-saga-expirer DETENIDO"
id=$(post gateway-down)
echo "  pedido $id: la pasarela no responde → el mensaje va a la DLQ y nadie expira la saga"
for _ in $(seq 1 24); do
  state=$(alert_state SagaExpiryStalled)
  printf '\r  edb_saga_overdue=%s · SagaExpiryStalled=%-8s' \
    "$(curl -fsS --data-urlencode 'query=sum(edb_saga_overdue)' "$PROMETHEUS/api/v1/query" | jq -r '.data.result[0].value[1] // 0')" "$state"
  [[ $state == firing ]] && break
  sleep 5
done
echo
echo "  pedido sigue en $(status "$id") (sin el expirador nadie lo cancela)"
make --no-print-directory alerts

docker compose start order-saga-expirer >/dev/null 2>&1 && echo "  order-saga-expirer LEVANTADO"
for _ in $(seq 1 30); do [[ $(status "$id") == CANCELLED ]] && break; sleep 1; done
echo "  pedido $id → $(status "$id") (timeout + compensación)"
for _ in $(seq 1 12); do [[ $(alert_state SagaExpiryStalled) == inactive ]] && break; sleep 5; done
echo "  SagaExpiryStalled=$(alert_state SagaExpiryStalled)"

bold "Dónde mirarlo"
echo "  Dashboard: $GRAFANA/d/edb-overview"
echo "  Alertas:   $PROMETHEUS/alerts   (runbooks: docs/runbooks.md)"
