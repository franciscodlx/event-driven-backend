#!/usr/bin/env bash
# Iteración 5 · Alta disponibilidad: Kafka de 3 nodos, consumers redundantes, failover acotado y auditoría.
# Uso: ./examples/iteration-5-resilience.sh   (con el stack levantado: make up; ~1.5 min)
# La prueba completa bajo carga es `make chaos`.
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
project=$(docker compose ps --format '{{.Project}}' | head -1)
bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
kafka() { docker compose exec -T kafka /opt/kafka/bin/"$@" --bootstrap-server localhost:9092 --command-config /etc/kafka/secrets/admin.properties 2>/dev/null; }
post() { curl -fsS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: demo-$(date +%s%N)-$RANDOM" --data @examples/payloads/happy-path.json | jq -r '.data.id'; }
settle() { # settle <orderId> → imprime estado final y segundos
  local start=$SECONDS status=PENDING
  while [[ $status == PENDING ]] && ((SECONDS - start < 60)); do sleep 1; status=$(curl -fsS "$ORDERS/orders/$1" | jq -r '.data.status'); done
  echo "  pedido $1 → $status en $((SECONDS - start)) s"
}
assignment() {
  kafka kafka-consumer-groups.sh --describe --group order-service |
    awk 'NR > 1 && NF && $2 != "TOPIC" { split($7, id, "-"); printf "    %-17s p%s → miembro %s\n", $2, $3, id[3] }' | sort
}
trap 'docker compose start kafka-2 >/dev/null 2>&1; docker start "$project-order-consumer-2" >/dev/null 2>&1 || true' EXIT

bold "A. El clúster: 3 brokers, réplicas por partición y 2 consumers que se reparten el trabajo"
kafka kafka-topics.sh --describe --topic payment.commands | grep -E 'Partition:' | awk '{print "    " $0}'
echo "  particiones del grupo order-service:"
assignment

bold "B. Se cae el broker kafka-2: el sistema sigue escribiendo (RF=3, min ISR=2)"
docker compose stop kafka-2 >/dev/null 2>&1 && echo "  kafka-2 DETENIDO"
settle "$(post)"
echo "  réplicas en sincronía de payment.commands (falta el nodo 2):"
kafka kafka-topics.sh --describe --topic payment.commands | grep -oE 'Partition: [0-9]+.*Isr: [0-9,]+' | sed 's/^/    /'
docker compose start kafka-2 >/dev/null 2>&1 && echo "  kafka-2 LEVANTADO (se pone al día solo)"

bold "C. Muere una réplica de order-consumer (SIGKILL): la otra toma sus particiones en ~10 s"
docker kill -s KILL "$project-order-consumer-2" >/dev/null && echo "  order-consumer-2 MUERTO"
settle "$(post)"
echo "  particiones del grupo order-service (un solo miembro):"
assignment
docker start "$project-order-consumer-2" >/dev/null && echo "  order-consumer-2 LEVANTADO"

bold "D. Auditoría: ¿pedidos, pagos y stock cuadran entre los 3 servicios? (últimos 10 min)"
docker compose run --rm -T ops-cli audit --since 10m 2>/dev/null | jq '{checkedOrders, byStatus, violations}'
echo "  Prueba completa con carga y 5 fallos: make chaos"
