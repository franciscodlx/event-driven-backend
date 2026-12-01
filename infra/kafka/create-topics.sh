#!/usr/bin/env bash
# Topics and ACLs are infrastructure, not a side effect of the first producer (auto-create is disabled).
# Runs as the `admin` super user over SASL_SSL (ADR-0010). Idempotent.
set -euo pipefail

BOOTSTRAP="${BOOTSTRAP:-kafka:9092}"
ADMIN_CONFIG="${ADMIN_CONFIG:?admin client config}"
PARTITIONS="${PARTITIONS:-3}"
REPLICAS="${REPLICAS:-3}"        # with min.insync.replicas=2: survives one broker down
BIN=/opt/kafka/bin

create() {
  "$BIN/kafka-topics.sh" --bootstrap-server "$BOOTSTRAP" --command-config "$ADMIN_CONFIG" --create --if-not-exists \
    --topic "$1" --partitions "$2" --replication-factor "$REPLICAS" --config min.insync.replicas=2 "${@:3}"
}

# Business topics (key = orderId → per-order ordering within a partition)
for topic in inventory.commands inventory.events payment.commands payment.events order.events; do
  create "$topic" "$PARTITIONS" --config retention.ms=604800000      # 7 days
done

# Dead-letter topics for every consumed topic (long retention for inspection / replay)
for topic in inventory.commands inventory.events payment.commands payment.events; do
  create "$topic.dlq" 1 --config retention.ms=2419200000             # 28 days
done

# ---- ACLs: least privilege per principal. Everything not listed is denied
# (allow.everyone.if.no.acl.found=false); only User:admin is a super user.
acl() { "$BIN/kafka-acls.sh" --bootstrap-server "$BOOTSTRAP" --command-config "$ADMIN_CONFIG" --add --force "$@" >/dev/null; }
# One JVM per call is slow, so every topic of a principal goes in a single invocation.
topics_args() { for t in "$@"; do printf -- '--topic\n%s\n' "$t"; done; }
read_topics() { local p=$1; shift; mapfile -t args < <(topics_args "$@"); acl --allow-principal "User:$p" --operation Read --operation Describe "${args[@]}"; }
write_topics() { local p=$1; shift; mapfile -t args < <(topics_args "$@"); acl --allow-principal "User:$p" --operation Write --operation Describe "${args[@]}"; }
group() { acl --allow-principal "User:$1" --operation Read --operation Describe --group "$2"; }

# order-service: orchestrates the saga — sends commands, publishes its events, consumes the replies.
write_topics order-service inventory.commands payment.commands order.events inventory.events.dlq payment.events.dlq
read_topics order-service inventory.events payment.events
group order-service order-service

# inventory-service / payment-service: consume their commands, reply on their events topic.
write_topics inventory-service inventory.events inventory.commands.dlq
read_topics inventory-service inventory.commands
group inventory-service inventory-service

write_topics payment-service payment.events payment.commands.dlq
read_topics payment-service payment.commands
group payment-service payment-service

# ops-cli: reads the DLQs and re-publishes to the original topics; throwaway reader groups it deletes.
read_topics ops-cli inventory.commands.dlq inventory.events.dlq payment.commands.dlq payment.events.dlq
write_topics ops-cli inventory.commands inventory.events payment.commands payment.events
acl --allow-principal User:ops-cli --operation Read --operation Describe --operation Delete \
  --resource-pattern-type prefixed --group ops-dlq-reader-

# monitoring (kafka-exporter, read-only Kafka UI): offsets, lag, browsing; never writes.
acl --allow-principal User:monitoring --operation Read --operation Describe --operation DescribeConfigs --topic '*'
acl --allow-principal User:monitoring --operation Describe --group '*'
acl --allow-principal User:monitoring --operation Describe --operation DescribeConfigs --cluster

"$BIN/kafka-topics.sh" --bootstrap-server "$BOOTSTRAP" --command-config "$ADMIN_CONFIG" --describe --topics-with-overrides |
  grep -E "^Topic:" | cut -f1-4
echo "ACLs:"
"$BIN/kafka-acls.sh" --bootstrap-server "$BOOTSTRAP" --command-config "$ADMIN_CONFIG" --list |
  grep -oE 'principal=User:[a-z-]+' | sort | uniq -c | awk '{printf "  %-26s %s entries\n", $2, $1}'
