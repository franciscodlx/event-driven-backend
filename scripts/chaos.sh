#!/usr/bin/env bash
# Chaos test (ADR-0009): concurrent orders while infrastructure fails underneath, then prove that
# nothing was lost, duplicated or left inconsistent with the cross-service audit.
#
#   make chaos            (stack up; ~3 min)      CHAOS_ORDERS=120 CHAOS_CONCURRENCY=4 CHAOS_DURATION=70
#
# Faults, in order, while the load runs:
#   1. payment-service crashes (SIGKILL) and comes back
#   2. Kafka broker kafka-2 goes down for 25 s (RF=3, min ISR=2 → writes keep working)
#   3. one order-consumer replica crashes (its partitions move to the other one)
#   4. Postgres freezes for 5 s (every service stalls; clients retry with the same Idempotency-Key)
#   5. order-relay is restarted (graceful SIGTERM)
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}
N=${CHAOS_ORDERS:-120}
CONCURRENCY=${CHAOS_CONCURRENCY:-4}
SETTLE_TIMEOUT=${CHAOS_SETTLE_TIMEOUT:-240}
DURATION=${CHAOS_DURATION:-70}   # the load spans the whole fault window

green() { printf '\033[32m%s\033[0m\n' "$*"; }
red() { printf '\033[31m%s\033[0m\n' "$*"; }
fail() { red "✗ $*"; exit 1; }
t0=$SECONDS
log() { printf '\033[2m[t+%3ss]\033[0m %s\n' "$((SECONDS - t0))" "$*"; }
project=$(docker compose ps --format '{{.Project}}' | head -1)

curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d '{"enabled":false}' >/dev/null
./scripts/restock.sh 2000 >/dev/null   # fixture: the test measures faults, not an empty warehouse
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
results=$(mktemp)

# ---- load: N orders, mixed scenarios; the client retries with the SAME key, so retries are safe
place() {
  # Mostly healthy traffic: the faults, not the payload mix, should be what the test stresses.
  # (A high share of flaky-gateway orders stalls partitions on blocking retries — see ADR-0009.)
  local i=$1 payloads=(happy-path happy-path happy-path happy-path happy-path happy-path happy-path happy-path payment-declined stock-out)
  local key="chaos-$RUN-$i"
  curl -sS -o /dev/null -w '%{http_code}\n' --retry 15 --retry-all-errors --retry-delay 1 --max-time 10 \
    -X POST "$ORDERS/orders" -H 'Content-Type: application/json' -H "Idempotency-Key: $key" \
    --data @"examples/payloads/${payloads[$((i % ${#payloads[@]}))]}.json" || echo "000"
}
export -f place
PACE=$(awk -v d="$DURATION" -v c="$CONCURRENCY" -v n="$N" 'BEGIN { printf "%.2f", d * c / n }')
export ORDERS PACE RUN="$(date +%s)"
log "load: $N orders over ~${DURATION}s, concurrency $CONCURRENCY"
( seq 1 "$N" | xargs -P "$CONCURRENCY" -I{} bash -c 'place {}; sleep $PACE' >"$results" ) &
load=$!

# ---- faults
sleep 5
log "fault 1: payment-service crashes (SIGKILL)"; docker compose kill -s SIGKILL payment-service >/dev/null 2>&1
# Restart like a supervisor would (`docker start`): `docker compose start` would first re-run the one-shot
# init containers it depends on (kafka-init) and stretch the outage far beyond a real crash-restart.
sleep 5; docker start "$project-payment-service-1" >/dev/null; log "         payment-service restarted"
sleep 5
log "fault 2: broker kafka-2 down"; docker compose stop kafka-2 >/dev/null 2>&1
sleep 10
log "fault 3: order-consumer replica 2 crashes (SIGKILL)"; docker kill -s KILL "$project-order-consumer-2" >/dev/null
sleep 5; docker start "$project-order-consumer-2" >/dev/null; log "         order-consumer-2 restarted"
sleep 10; docker compose start kafka-2 >/dev/null 2>&1; log "         kafka-2 back (catching up its replicas)"
sleep 5
log "fault 4: Postgres frozen 5 s"; docker compose pause postgres >/dev/null 2>&1
sleep 5; docker compose unpause postgres >/dev/null 2>&1; log "         Postgres resumed"
sleep 5
log "fault 5: order-relay restarted (SIGTERM)"; docker compose restart order-relay >/dev/null 2>&1

wait "$load"
accepted=$(grep -c '^202$' "$results" || true)
codes=$(sort "$results" | uniq -c | awk '{printf "%s×%s ", $1, $2}')
log "load finished: $codes"
((accepted == N)) && green "✓ all $N orders accepted (client retries reused the Idempotency-Key)" ||
  fail "only $accepted/$N orders accepted ($codes)"

# ---- settle: every saga must reach a final state and every invariant must hold
log "waiting for every saga to settle (≤ ${SETTLE_TIMEOUT}s)…"
deadline=$((SECONDS + SETTLE_TIMEOUT)) report=""
while ((SECONDS < deadline)); do
  report=$(docker compose run --rm -T ops-cli audit --since "$since" --grace 20 --stuck-after 3600 2>/dev/null || true)
  [[ $(jq '.skippedInFlight == 0 and (.violations | length) == 0' <<<"$report" 2>/dev/null) == true ]] && break
  sleep 5
done
jq -c '{checkedOrders, byStatus, violations: (.violations | length)}' <<<"$report"
docker compose exec -T postgres psql -U orders -d orders -tAc \
  "SELECT '  ' || status || ' · ' || coalesce(status_reason, 'ok') || ' · ' || count(*) FROM orders
    WHERE placed_at >= '$since' GROUP BY status, status_reason ORDER BY count(*) DESC"
[[ $(jq '.skippedInFlight' <<<"$report") == 0 ]] || fail "orders still in flight: $(jq -c '.skippedInFlight' <<<"$report")"
[[ $(jq '.violations | length' <<<"$report") == 0 ]] || { jq '.violations' <<<"$report"; fail "consistency violations"; }
[[ $(jq '.checkedOrders' <<<"$report") -ge $N ]] || fail "expected ≥ $N audited orders"
green "✓ every order settled; payments, refunds and stock agree across the 3 services"

under=$(docker compose exec -T kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server localhost:9092 --command-config /etc/kafka/secrets/admin.properties --describe \
  --under-replicated-partitions 2>/dev/null | grep -c 'Topic:' || true)
((under == 0)) && green "✓ Kafka fully replicated again (0 under-replicated partitions)" || fail "$under under-replicated partitions"
rm -f "$results"
green "Chaos test passed in $((SECONDS - t0)) s."
