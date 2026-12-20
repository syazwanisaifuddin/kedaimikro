#!/usr/bin/env bash
# Start the whole KedaiMikro system locally WITHOUT Docker:
#   dev broker (RabbitMQ stand-in) + product/order services (php -S) + their workers
#   + notification-service + api-gateway. Logs: var/log/*.log   PIDs: var/run/*.pid
#
# Usage: scripts/dev.sh [--fresh]     --fresh wipes the local SQLite databases first
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUN_DIR="$ROOT/var/run"
LOG_DIR="$ROOT/var/log"
DATA_DIR="$ROOT/var/data"
mkdir -p "$RUN_DIR" "$LOG_DIR" "$DATA_DIR"

GATEWAY_PORT="${GATEWAY_PORT:-8080}"
PRODUCT_PORT="${PRODUCT_PORT:-8081}"
ORDER_PORT="${ORDER_PORT:-8082}"
NOTIFICATION_PORT="${NOTIFICATION_PORT:-8083}"
BROKER_PORT="${BROKER_PORT:-8090}"

if [[ "${1:-}" == "--fresh" ]]; then
  rm -f "$DATA_DIR"/*.sqlite*
fi

if ls "$RUN_DIR"/*.pid >/dev/null 2>&1; then
  echo "KedaiMikro already seems to be running (found var/run/*.pid). Run scripts/stop.sh first." >&2
  exit 1
fi

command -v php >/dev/null || { echo "php (>= 8.2) is required" >&2; exit 1; }
command -v node >/dev/null || { echo "node (>= 20) is required" >&2; exit 1; }

# ---- dependencies (first run only) -------------------------------------------------------
for svc in product-service order-service; do
  if [[ ! -d "$ROOT/services/$svc/vendor" ]]; then
    echo "Installing composer dependencies for $svc..."
    (cd "$ROOT/services/$svc" && composer install --no-interaction --quiet)
  fi
done
if [[ ! -d "$ROOT/services/notification-service/node_modules" ]]; then
  (cd "$ROOT/services/notification-service" && npm install --no-audit --no-fund --silent)
fi

# ---- shared environment ------------------------------------------------------------------
# EVENT_BUS=amqp (with AMQP_URL) uses a real RabbitMQ instead of the dev broker.
export EVENT_BUS="${EVENT_BUS:-http}"
export DEV_BROKER_URL="http://127.0.0.1:$BROKER_PORT"
export LOG_LEVEL="${LOG_LEVEL:-info}"
# Override to run against PostgreSQL/MySQL, e.g. PRODUCT_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/products
PRODUCT_DB="${PRODUCT_DATABASE_URL:-sqlite:$DATA_DIR/products.sqlite}"
ORDER_DB="${ORDER_DATABASE_URL:-sqlite:$DATA_DIR/orders.sqlite}"

# start <name> <working dir> <command...>   (runs in background, records pid, appends to log)
start() {
  local name="$1" dir="$2"; shift 2
  ( cd "$dir" && exec "$@" ) >>"$LOG_DIR/$name.log" 2>&1 &
  echo $! >"$RUN_DIR/$name.pid"
  printf '  %-22s pid %-7s log var/log/%s.log\n' "$name" "$!" "$name"
}

wait_for() {
  local name="$1" url="$2"
  for _ in $(seq 1 100); do
    if curl -fsS -o /dev/null "$url" 2>/dev/null; then return 0; fi
    sleep 0.1
  done
  echo "✗ $name did not become healthy at $url (see var/log/$name.log)" >&2
  "$ROOT/scripts/stop.sh" >/dev/null
  exit 1
}

echo "Starting KedaiMikro (local mode, no Docker)..."

if [[ "$EVENT_BUS" == "http" ]]; then
  start dev-broker "$ROOT/tools/dev-broker" env PORT="$BROKER_PORT" node server.js
  wait_for dev-broker "http://127.0.0.1:$BROKER_PORT/health"
fi

(cd "$ROOT/services/product-service" && DATABASE_URL="$PRODUCT_DB" php bin/migrate.php --seed 2>>"$LOG_DIR/product-service.log")
(cd "$ROOT/services/order-service" && DATABASE_URL="$ORDER_DB" php bin/migrate.php 2>>"$LOG_DIR/order-service.log")

start product-service "$ROOT/services/product-service" env DATABASE_URL="$PRODUCT_DB" PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$PRODUCT_PORT" -t public
start product-worker  "$ROOT/services/product-service" env DATABASE_URL="$PRODUCT_DB" php bin/worker.php
start order-service   "$ROOT/services/order-service"   env DATABASE_URL="$ORDER_DB" PRODUCT_SERVICE_URL="http://127.0.0.1:$PRODUCT_PORT" PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$ORDER_PORT" -t public
start order-worker    "$ROOT/services/order-service"   env DATABASE_URL="$ORDER_DB" php bin/worker.php
start notification-service "$ROOT/services/notification-service" env PORT="$NOTIFICATION_PORT" node src/server.js
start api-gateway "$ROOT/services/api-gateway" env PORT="$GATEWAY_PORT" \
  PRODUCT_SERVICE_URL="http://127.0.0.1:$PRODUCT_PORT" ORDER_SERVICE_URL="http://127.0.0.1:$ORDER_PORT" \
  NOTIFICATION_SERVICE_URL="http://127.0.0.1:$NOTIFICATION_PORT" node src/server.js

wait_for product-service "http://127.0.0.1:$PRODUCT_PORT/health"
wait_for order-service "http://127.0.0.1:$ORDER_PORT/health"
wait_for notification-service "http://127.0.0.1:$NOTIFICATION_PORT/health"
wait_for api-gateway "http://127.0.0.1:$GATEWAY_PORT/health"

# Workers are ready once their queues are declared on the broker.
[[ "$EVENT_BUS" == "http" ]] || sleep 2
for _ in $(seq 1 100); do
  [[ "$EVENT_BUS" == "http" ]] || break
  queues="$(curl -fsS "http://127.0.0.1:$BROKER_PORT/queues" || true)"
  if [[ "$queues" == *product-service* && "$queues" == *order-service* && "$queues" == *notification-service* ]]; then break; fi
  sleep 0.1
done

cat <<MSG

✓ KedaiMikro is up
  Web UI        http://127.0.0.1:$GATEWAY_PORT
  API gateway   http://127.0.0.1:$GATEWAY_PORT/api/products
  Health        http://127.0.0.1:$GATEWAY_PORT/health
  Dev broker    http://127.0.0.1:$BROKER_PORT/queues   (recent events: /events)

Stop everything with: scripts/stop.sh
MSG
