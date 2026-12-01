#!/usr/bin/env bash
# End-to-end scenarios against the running stack (make up). Each one exercises a pattern:
#   saga happy path · rejection · compensation · retries · DLQ + timeout · HTTP idempotency ·
#   duplicate delivery (outbox re-publish → inbox dedupe) · distributed tracing · DLQ replay ·
#   metrics + alerting · contract versions (upcasting v1, parking unknown versions) ·
#   Kafka security (TLS + SASL + least-privilege ACLs)
set -euo pipefail

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
INVENTORY=${INVENTORY_URL:-http://localhost:8183}
PAYMENTS=${PAYMENTS_URL:-http://localhost:8182}
JAEGER=${JAEGER_URL:-http://localhost:8186}
PROMETHEUS=${PROMETHEUS_URL:-http://localhost:8188}
GRAFANA=${GRAFANA_URL:-http://localhost:8187}
TIMEOUT=${E2E_TIMEOUT:-60}

green() { printf '\033[32m%s\033[0m\n' "$*"; }
red() { printf '\033[31m%s\033[0m\n' "$*"; }
step() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
fail() { red "✗ $*"; exit 1; }
psql_orders() { docker compose exec -T postgres psql -U orders -d orders -tAc "$1"; }

new_key() { echo "e2e-$(date +%s%N)-$RANDOM"; }

# place_order <idempotency-key> <customer> <sku> <qty> <unitPriceCents>  → prints order id
place_order() {
  curl -fsS -X POST "$ORDERS/orders" \
    -H 'Content-Type: application/json' -H "Idempotency-Key: $1" \
    -d "{\"customerId\":\"$2\",\"currency\":\"MXN\",\"items\":[{\"sku\":\"$3\",\"quantity\":$4,\"unitPriceCents\":$5}]}" |
    jq -r '.data.id'
}

# wait_for <order-id> <expected-status>
wait_for() {
  local deadline=$((SECONDS + TIMEOUT)) status
  while ((SECONDS < deadline)); do
    status=$(curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status')
    [[ $status == "$2" ]] && { green "✓ order $1 → $status"; return 0; }
    sleep 1
  done
  curl -fsS "$ORDERS/orders/$1" | jq '.data | {status, statusReason, saga}'
  fail "order $1 expected $2 but is $status"
}

ops() { docker compose run --rm -T ops-cli "$@" 2>/dev/null; }
outage() { curl -fsS -X PUT "$PAYMENTS/simulator/outage" -H 'Content-Type: application/json' -d "{\"enabled\":$1}" >/dev/null; }

available() { curl -fsS "$INVENTORY/products" | jq -r ".data[] | select(.sku == \"$1\") | .available"; }

step "1. Happy path: stock reserved → payment completed → CONFIRMED"
happy=$(place_order "$(new_key)" cust-1 SKU-001 2 15000)
wait_for "$happy" CONFIRMED
curl -fsS "$PAYMENTS/payments/$happy" | jq -c '.data | {status, amountCents, transactionId}'

step "2. Stock-out: reservation fails → REJECTED (no payment attempted)"
limited=$(place_order "$(new_key)" cust-1 SKU-LIMITED 5 1000)
wait_for "$limited" REJECTED
curl -fsS "$ORDERS/orders/$limited" | jq -r '.data.statusReason'
[[ $(curl -s -o /dev/null -w '%{http_code}' "$PAYMENTS/payments/$limited") == 404 ]] && green "✓ payment-service never charged"

step "3. Payment declined: compensation releases stock → CANCELLED"
before=$(available SKU-002)
declined=$(place_order "$(new_key)" cust-1 SKU-002 1 2000000)
wait_for "$declined" CANCELLED
curl -fsS "$INVENTORY/reservations/$declined" | jq -c '.data | {status, reason}'
[[ $(available SKU-002) == "$before" ]] && green "✓ SKU-002 stock restored ($before)" || fail "stock not restored"

step "4. Transient gateway failures: consumer retries with backoff → CONFIRMED"
flaky=$(place_order "$(new_key)" cust-flaky SKU-003 1 5000)
wait_for "$flaky" CONFIRMED
docker compose logs payment-service 2>/dev/null | grep "$flaky" | grep -c 'retrying' | xargs -I{} echo "  retries logged: {}"

step "5. Gateway down: retries exhausted → DLQ → saga timeout → compensation → CANCELLED"
down=$(place_order "$(new_key)" cust-gateway-down SKU-004 1 5000)
wait_for "$down" CANCELLED
curl -fsS "$ORDERS/orders/$down" | jq -c '.data | {statusReason, history: [.saga.history[] | .event]}'
dlq=$(docker compose exec -T kafka /opt/kafka/bin/kafka-get-offsets.sh --bootstrap-server localhost:9092 --command-config /etc/kafka/secrets/admin.properties --topic payment.commands.dlq | awk -F: '{s+=$3} END {print s}')
((dlq > 0)) && green "✓ payment.commands.dlq holds $dlq message(s)" || fail "DLQ is empty"

step "6. HTTP idempotency: same key → same order; same key + other body → 422"
key=$(new_key)
first=$(place_order "$key" cust-1 SKU-001 1 100)
again=$(place_order "$key" cust-1 SKU-001 1 100)
[[ $first == "$again" ]] && green "✓ replay returned the same order ($first)" || fail "replay created a new order"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: $key" -d '{"customerId":"other","currency":"MXN","items":[{"sku":"SKU-001","quantity":1,"unitPriceCents":100}]}')
[[ $code == 422 ]] && green "✓ conflicting reuse rejected (422)" || fail "expected 422, got $code"
wait_for "$first" CONFIRMED

step "7. Duplicate delivery: re-publish an already-sent ReserveStock → inventory dedupes it"
before=$(available SKU-001)
psql_orders "UPDATE outbox_messages SET status='pending' WHERE message_key='$happy' AND type='ReserveStock'" >/dev/null
sleep 3
[[ $(psql_orders "SELECT status FROM outbox_messages WHERE message_key='$happy' AND type='ReserveStock'") == published ]] ||
  fail "relay did not re-publish"
[[ $(available SKU-001) == "$before" ]] && green "✓ stock unchanged ($before): duplicate ignored" || fail "stock was reserved twice"
docker compose logs inventory-service 2>/dev/null | grep "$happy" | grep -q 'Duplicate message skipped' &&
  green "✓ inventory-service logged the duplicate"

step "8. Distributed tracing: one trace spans HTTP → outbox → Kafka → Node → Kafka → saga"
headers=$(mktemp)
traced=$(curl -fsS -D "$headers" -X POST "$ORDERS/orders" -H 'Content-Type: application/json' -H "Idempotency-Key: $(new_key)" \
  -d '{"customerId":"cust-1","currency":"MXN","items":[{"sku":"SKU-001","quantity":1,"unitPriceCents":1000}]}' | jq -r '.data.id')
trace_id=$(awk 'tolower($1) == "x-trace-id:" {print $2}' "$headers" | tr -d '\r')
rm -f "$headers"
[[ -n $trace_id ]] || fail "order-api did not return X-Trace-Id"
wait_for "$traced" CONFIRMED
deadline=$((SECONDS + 20)) services=""
while ((SECONDS < deadline)); do
  services=$(curl -fsS "$JAEGER/api/traces/$trace_id" 2>/dev/null |
    jq -r '[.data[0].processes[].serviceName] | unique | join(",")' 2>/dev/null || true)
  [[ $services == "inventory-service,order-service,payment-service" ]] && break
  sleep 2
done
[[ $services == "inventory-service,order-service,payment-service" ]] || fail "trace $trace_id only reached: ${services:-nothing}"
spans=$(curl -fsS "$JAEGER/api/traces/$trace_id" | jq '.data[0].spans | length')
green "✓ trace $trace_id: $spans spans across $services"
echo "  $JAEGER/trace/$trace_id"

step "9. DLQ replay: gateway outage → DLQ → saga cancels → outage over → replay → late payment refunded"
trap 'outage false 2>/dev/null || true' EXIT
outage true
parked=$(place_order "$(new_key)" cust-1 SKU-003 1 4200)
wait_for "$parked" CANCELLED
outage false
listed=$(ops dlq list payment.commands | jq --arg k "$parked" '[.letters[] | select(.key == $k)] | length')
((listed == 1)) && green "✓ ops-cli lists the parked ProcessPayment" || fail "expected 1 dead letter for $parked, got $listed"
ops dlq replay payment.commands --key "$parked" | jq -c '{replayed: [.replayed[] | {type, key, replayCount}]}'
deadline=$((SECONDS + TIMEOUT)) payment=""
while ((SECONDS < deadline)); do
  payment=$(curl -fsS "$PAYMENTS/payments/$parked" 2>/dev/null | jq -r '.data.status' || true)
  [[ $payment == REFUNDED ]] && break
  sleep 1
done
[[ $payment == REFUNDED ]] && green "✓ replayed payment charged late and refunded by the saga" || fail "payment is ${payment:-missing}"
[[ $(curl -fsS "$ORDERS/orders/$parked" | jq -r '.data.status') == CANCELLED ]] && green "✓ order stays CANCELLED"
ops dlq replay payment.commands --key "$parked" >/dev/null
sleep 3
docker compose logs payment-service 2>/dev/null | grep "$parked" | grep -q 'Duplicate message skipped' &&
  green "✓ replaying twice is harmless (inbox dedupe)" || fail "second replay was not deduplicated"

step "10. Metrics & alerts: the 3 services report to Prometheus; the DLQ arrival fires an alert"
prom() { curl -fsS --data-urlencode "query=$1" "$PROMETHEUS/api/v1/query" | jq -r "$2"; }
deadline=$((SECONDS + 45)) jobs=""
while ((SECONDS < deadline)); do
  jobs=$(prom 'sum by (job) (messaging_process_duration_seconds_count{edb_processing_outcome="processed"})' \
    '[.data.result[].metric.job] | sort | join(",")')
  [[ $jobs == "inventory-service,order-service,payment-service" ]] && break
  sleep 3
done
[[ $jobs == "inventory-service,order-service,payment-service" ]] &&
  green "✓ messaging.process.duration reported by $jobs" || fail "processing metrics only from: ${jobs:-nothing}"
gauges=$(prom 'count(edb_outbox_pending) + count(edb_saga_active) + count(kafka_consumergroup_lag)' '.data.result[0].value[1] // 0')
((gauges >= 5)) && green "✓ outbox/saga gauges and consumer lag are scraped" || fail "missing gauges ($gauges series)"
rules=$(curl -fsS "$PROMETHEUS/api/v1/rules" | jq '[.data.groups[].rules[] | select(.health == "ok")] | length')
((rules >= 9)) && green "✓ $rules alert rules loaded and healthy" || fail "only $rules healthy alert rules"
deadline=$((SECONDS + 60)) alert=""
while ((SECONDS < deadline)); do
  alert=$(curl -fsS "$PROMETHEUS/api/v1/alerts" |
    jq -r '.data.alerts[] | select(.labels.alertname == "DeadLetterQueueReceivingMessages" and .labels.topic == "payment.commands.dlq") | .state' | head -1)
  [[ $alert == firing ]] && break
  sleep 3
done
[[ $alert == firing ]] && green "✓ DeadLetterQueueReceivingMessages is firing for payment.commands.dlq" || fail "DLQ alert state: ${alert:-absent}"
[[ $(curl -fsS "$GRAFANA/api/dashboards/uid/edb-overview" | jq -r '.dashboard.title') == "Event-driven backend" ]] &&
  green "✓ Grafana dashboard provisioned: $GRAFANA/d/edb-overview"

step "11. Contract versions: v2 on the wire, a legacy v1 still works end to end, an unknown v99 is parked"
version=$(psql_orders "SELECT payload::json->>'version' FROM outbox_messages WHERE type = 'ProcessPayment' ORDER BY sequence DESC LIMIT 1")
[[ $version == 2 ]] && green "✓ order-service emits ProcessPayment v2" || fail "ProcessPayment version on the wire: ${version:-none}"
# envelope_from <example> <orderId> <version> → temp file with a fresh id for that order
envelope_from() {
  local file; file=$(mktemp)
  jq --arg o "$2" --arg id "$(uuidgen | tr 'A-Z' 'a-z')" --argjson v "$3" \
    '.id = $id | .version = $v | .aggregateId = $o | .correlationId = $o | .payload.orderId = $o' \
    "contracts/examples/$1.json" >"$file"
  echo "$file"
}
outage true
legacy=$(place_order "$(new_key)" cust-1 SKU-003 1 2500)
wait_for "$legacy" CANCELLED
outage false
file=$(envelope_from ProcessPayment.v1 "$legacy" 1)
# A legacy producer still charges the real order total (the consistency audit checks it).
jq '.payload.amountCents = 2500' "$file" >"$file.tmp" && mv "$file.tmp" "$file"
make --no-print-directory inject TOPIC=payment.commands FILE="$file" >/dev/null
rm -f "$file"
deadline=$((SECONDS + TIMEOUT)) payment=""
while ((SECONDS < deadline)); do
  payment=$(curl -fsS "$PAYMENTS/payments/$legacy" 2>/dev/null | jq -r '.data.status' || true)
  [[ $payment == REFUNDED ]] && break
  sleep 1
done
[[ $payment == REFUNDED ]] && green "✓ legacy ProcessPayment v1 upcast by payment-service: charged and refunded" ||
  fail "legacy v1 payment is ${payment:-missing}"
future=$(uuidgen | tr 'A-Z' 'a-z')
file=$(envelope_from ProcessPayment.v2 "$future" 99)
make --no-print-directory inject TOPIC=payment.commands FILE="$file" >/dev/null
rm -f "$file"
deadline=$((SECONDS + 30)) parked=""
while ((SECONDS < deadline)); do
  parked=$(ops dlq list payment.commands | jq -r --arg k "$future" '.letters[] | select(.key == $k) | .error')
  [[ -n $parked ]] && break
  sleep 2
done
[[ $parked == *"newer than the latest supported v2"* ]] &&
  green "✓ ProcessPayment v99 parked in payment.commands.dlq: $parked" || fail "v99 not parked (${parked:-nothing})"

step "12. Kafka security: no plaintext, no wrong passwords, each service only touches its own topics"
# shellcheck disable=SC1091
KAFKA_PAYMENT_SERVICE_PASSWORD=$(grep '^KAFKA_PAYMENT_SERVICE_PASSWORD=' .env | cut -d= -f2-)
kbin() { docker compose exec -T kafka bash -c "$1" 2>&1 || true; }
# client_props <user> <password> → path of a SASL_SSL client config inside the broker container
client_props() {
  kbin "cat > /tmp/e2e-$1.properties <<P
security.protocol=SASL_SSL
sasl.mechanism=PLAIN
sasl.jaas.config=org.apache.kafka.common.security.plain.PlainLoginModule required username=\"$1\" password=\"$2\";
ssl.truststore.location=/etc/kafka/secrets/truststore.p12
ssl.truststore.type=PKCS12
ssl.truststore.password=\$(grep ssl.truststore.password /etc/kafka/secrets/admin.properties | cut -d= -f2)
P" >/dev/null
  echo "/tmp/e2e-$1.properties"
}
out=$(kbin "timeout 20 /opt/kafka/bin/kafka-broker-api-versions.sh --bootstrap-server localhost:9092 >/dev/null 2>&1 && echo CONNECTED")
[[ $out != *CONNECTED* ]] && green "✓ plaintext / anonymous clients are refused" || fail "a client without TLS+SASL connected"
props=$(client_props payment-service wrong-password)
out=$(kbin "timeout 30 /opt/kafka/bin/kafka-broker-api-versions.sh --bootstrap-server localhost:9092 --command-config $props")
[[ $out == *"Authentication failed"* ]] && green "✓ wrong password rejected (SASL authentication failed)" || fail "wrong password not rejected: ${out:0:200}"
props=$(client_props payment-service "$KAFKA_PAYMENT_SERVICE_PASSWORD")
out=$(kbin "echo forged | timeout 40 /opt/kafka/bin/kafka-console-producer.sh --bootstrap-server localhost:9092 --producer.config $props --topic order.events --request-timeout-ms 10000")
[[ $out == *"Not authorized"* || $out == *TOPIC_AUTHORIZATION_FAILED* ]] &&
  green "✓ payment-service cannot publish to order.events (ACL)" || fail "payment-service wrote to order.events: ${out:0:200}"
out=$(kbin "timeout 40 /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server localhost:9092 --consumer.config $props --topic inventory.commands --group payment-service --timeout-ms 10000 --max-messages 1")
[[ $out == *"Not authorized"* || $out == *TOPIC_AUTHORIZATION_FAILED* ]] &&
  green "✓ payment-service cannot read inventory.commands (ACL)" || fail "payment-service read inventory.commands: ${out:0:200}"
kbin "rm -f /tmp/e2e-*.properties" >/dev/null

printf '\n'
green "All scenarios passed."
