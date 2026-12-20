#!/usr/bin/env bash
# Stop every process started by scripts/dev.sh (uses the pid files in var/run).
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUN_DIR="$ROOT/var/run"

shopt -s nullglob
pids=()
for file in "$RUN_DIR"/*.pid; do
  pid="$(cat "$file")"
  name="$(basename "$file" .pid)"
  if kill -0 "$pid" 2>/dev/null; then
    pkill -TERM -P "$pid" 2>/dev/null   # php -S worker processes
    kill -TERM "$pid" 2>/dev/null && echo "  stopped $name (pid $pid)"
    pids+=("$pid")
  fi
  rm -f "$file"
done

# Give processes up to 5s to exit gracefully, then force.
for _ in $(seq 1 50); do
  alive=0
  for pid in "${pids[@]}"; do kill -0 "$pid" 2>/dev/null && alive=1; done
  [[ $alive -eq 0 ]] && break
  sleep 0.1
done
for pid in "${pids[@]}"; do
  if kill -0 "$pid" 2>/dev/null; then pkill -KILL -P "$pid" 2>/dev/null; kill -KILL "$pid" 2>/dev/null; fi
done

echo "KedaiMikro stopped."
