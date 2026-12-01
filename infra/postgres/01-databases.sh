#!/usr/bin/env bash
# Database-per-service on a shared dev server: each service owns its database and credentials; no
# service can read another's tables. Integration happens only through Kafka. Passwords come from .env.
set -euo pipefail
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" <<SQL
REVOKE ALL ON DATABASE postgres FROM PUBLIC;
CREATE USER orders WITH PASSWORD '${ORDERS_DB_PASSWORD}';
CREATE DATABASE orders OWNER orders;
REVOKE ALL ON DATABASE orders FROM PUBLIC;

CREATE USER payments WITH PASSWORD '${PAYMENTS_DB_PASSWORD}';
CREATE DATABASE payments OWNER payments;
REVOKE ALL ON DATABASE payments FROM PUBLIC;

CREATE USER inventory WITH PASSWORD '${INVENTORY_DB_PASSWORD}';
CREATE DATABASE inventory OWNER inventory;
REVOKE ALL ON DATABASE inventory FROM PUBLIC;
SQL
