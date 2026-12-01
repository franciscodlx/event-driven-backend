#!/usr/bin/env bash
# Dev/test fixture: tops up available stock so load and chaos tests measure the system, not an empty
# warehouse (reservations of confirmed orders are held forever: there is no shipping step in this
# template). Writes directly to the inventory database as its owner — never do this from a service.
#   ./scripts/restock.sh [units]      (default 5000 per SKU, SKU-LIMITED excluded on purpose)
set -euo pipefail
cd "$(dirname "$0")/.."
units=${1:-5000}
docker compose exec -T postgres psql -U inventory -d inventory -v ON_ERROR_STOP=1 -qtA -c \
  "UPDATE products SET available = available + ${units}, updated_at = now() WHERE sku <> 'SKU-LIMITED'
   RETURNING sku || ': ' || available || ' disponibles'" | sed 's/^/  /'
