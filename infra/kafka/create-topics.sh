#!/usr/bin/env bash
# Topics are infrastructure, not a side effect of the first producer (auto-create is disabled).
set -euo pipefail

BOOTSTRAP="${BOOTSTRAP:-kafka:9092}"
PARTITIONS="${PARTITIONS:-3}"
REPLICAS="${REPLICAS:-3}"        # with min.insync.replicas=2: survives one broker down
KAFKA_TOPICS=/opt/kafka/bin/kafka-topics.sh

create() {
  "$KAFKA_TOPICS" --bootstrap-server "$BOOTSTRAP" --create --if-not-exists --topic "$1" \
    --partitions "$2" --replication-factor "$REPLICAS" --config min.insync.replicas=2 "${@:3}"
}

# Business topics (key = orderId → per-order ordering within a partition)
for topic in inventory.commands inventory.events payment.commands payment.events order.events; do
  create "$topic" "$PARTITIONS" --config retention.ms=604800000      # 7 days
done

# Dead-letter topics for every consumed topic (long retention for inspection / replay)
for topic in inventory.commands inventory.events payment.commands payment.events; do
  create "$topic.dlq" 1 --config retention.ms=2419200000             # 28 days
done

"$KAFKA_TOPICS" --bootstrap-server "$BOOTSTRAP" --describe --topics-with-overrides | grep -E "^Topic:" | cut -f1-4
