#!/usr/bin/env bash
# Iteración 6 · Seguridad: secretos fuera del repo, Kafka con TLS + SASL y ACLs de mínimo privilegio.
# Uso: ./examples/iteration-6-security.sh   (con el stack levantado: make up; ~1 min)
set -euo pipefail
cd "$(dirname "$0")/.."

ORDERS=${ORDERS_URL:-http://localhost:8181/api}
ADMIN=/etc/kafka/secrets/admin.properties
bold() { printf '\n\033[1m▶ %s\033[0m\n' "$*"; }
kbin() { docker compose exec -T kafka bash -c "$1" 2>&1 || true; }
client_props() { # client_props <user> <password> → SASL_SSL config inside the broker container
  kbin "cat > /tmp/demo-$1.properties <<P
security.protocol=SASL_SSL
sasl.mechanism=PLAIN
sasl.jaas.config=org.apache.kafka.common.security.plain.PlainLoginModule required username=\"$1\" password=\"$2\";
ssl.truststore.location=/etc/kafka/secrets/truststore.p12
ssl.truststore.type=PKCS12
ssl.truststore.password=\$(grep ssl.truststore.password $ADMIN | cut -d= -f2)
P" >/dev/null
  echo "/tmp/demo-$1.properties"
}
trap 'kbin "rm -f /tmp/demo-*.properties" >/dev/null' EXIT

bold "A. Secretos: viven en .env (git-ignored, chmod 600), no en el compose"
printf '  %s\n' "$(stat -f '%Sp' .env 2>/dev/null || stat -c '%A' .env) .env  ($(grep -c '=' .env) variables)"
sed -E 's/=.*/=•••••••• (oculto)/' .env | head -4 | sed 's/^/    /'
echo "  referencias en docker-compose.yml: $(grep -oE '\$\{[A-Z_]+(:\?[^}]*)?\}' docker-compose.yml | sort -u | wc -l | tr -d ' ') variables, 0 valores"
git check-ignore -q .env 2>/dev/null && echo "  git: .env ignorado" || echo "  (sin repositorio git todavía: .env está en .gitignore)"

bold "B. TLS: el broker presenta un certificado firmado por la CA local (verificado con hostname)"
ca=$(mktemp); docker compose exec -T kafka cat /etc/kafka/secrets/ca.pem >"$ca"
openssl s_client -connect localhost:29092 -CAfile "$ca" -verify_hostname localhost </dev/null 2>/dev/null |
  grep -E '^(subject|issuer)=|Verification:|Verify return code' | sed 's/^/    /'
rm -f "$ca"

bold "C. Sin TLS + SASL no se entra; con la contraseña equivocada tampoco"
out=$(kbin "timeout 20 /opt/kafka/bin/kafka-broker-api-versions.sh --bootstrap-server localhost:9092 >/dev/null 2>&1 && echo CONECTADO || echo RECHAZADO")
echo "  cliente sin TLS/SASL: $(tail -1 <<<"$out")"
out=$(kbin "/opt/kafka/bin/kafka-broker-api-versions.sh --bootstrap-server localhost:9092 --command-config $(client_props payment-service mala-clave)")
echo "  payment-service con contraseña falsa: $(grep -oE 'Authentication failed: [^(]*' <<<"$out" | head -1)"

bold "D. ACLs: payment-service sólo puede lo suyo"
kbin "/opt/kafka/bin/kafka-acls.sh --bootstrap-server localhost:9092 --command-config $ADMIN --list --principal User:payment-service" |
  grep -oE 'name=[a-z.-]+|operation=[A-Z]+' | paste -sd' ' - | sed -E 's/name=/\n    /g' | sed 's/operation=//g' | grep -v '^$'
password=$(grep '^KAFKA_PAYMENT_SERVICE_PASSWORD=' .env | cut -d= -f2-)
props=$(client_props payment-service "$password")
out=$(kbin "echo '{\"type\":\"OrderConfirmed\"}' | timeout 40 /opt/kafka/bin/kafka-console-producer.sh --bootstrap-server localhost:9092 --producer.config $props --topic order.events --request-timeout-ms 10000")
echo "  payment-service intenta falsificar un OrderConfirmed en order.events → $(grep -oE 'Not authorized to access topics: \[[^]]*\]' <<<"$out" | head -1)"

bold "E. El tráfico legítimo sigue funcionando"
id=$(curl -fsS -X POST "$ORDERS/orders" -H 'Content-Type: application/json' -H "Idempotency-Key: demo-$(date +%s%N)" \
  --data @examples/payloads/happy-path.json | jq -r '.data.id')
for _ in $(seq 1 30); do status=$(curl -fsS "$ORDERS/orders/$id" | jq -r '.data.status'); [[ $status != PENDING ]] && break; sleep 1; done
echo "  pedido $id → $status (los 3 servicios hablando por TLS con sus propias credenciales)"
