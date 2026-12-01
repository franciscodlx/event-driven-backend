#!/usr/bin/env bash
# Generates local secrets into .env (never committed). Idempotent: existing values are kept, only
# missing keys are added — so it is safe to run on every `make up` (ADR-0010).
set -euo pipefail
cd "$(dirname "$0")/.."

ENV_FILE=${ENV_FILE:-.env}
touch "$ENV_FILE"
chmod 600 "$ENV_FILE"
rand() { openssl rand -hex 24; }

ensure() { # ensure KEY VALUE — append only if KEY is not defined yet
  grep -q "^$1=" "$ENV_FILE" || { echo "$1=$2" >>"$ENV_FILE"; added+=("$1"); }
}
added=()

ensure APP_KEY "base64:$(openssl rand -base64 32)"
ensure POSTGRES_PASSWORD "$(rand)"
ensure ORDERS_DB_PASSWORD "$(rand)"
ensure PAYMENTS_DB_PASSWORD "$(rand)"
ensure INVENTORY_DB_PASSWORD "$(rand)"
ensure KAFKA_SSL_STORE_PASSWORD "$(rand)"
ensure KAFKA_ADMIN_PASSWORD "$(rand)"
ensure KAFKA_ORDER_SERVICE_PASSWORD "$(rand)"
ensure KAFKA_PAYMENT_SERVICE_PASSWORD "$(rand)"
ensure KAFKA_INVENTORY_SERVICE_PASSWORD "$(rand)"
ensure KAFKA_OPS_PASSWORD "$(rand)"
ensure KAFKA_MONITORING_PASSWORD "$(rand)"

if ((${#added[@]})); then echo "secrets: generated ${added[*]} in $ENV_FILE"; else echo "secrets: $ENV_FILE up to date"; fi
