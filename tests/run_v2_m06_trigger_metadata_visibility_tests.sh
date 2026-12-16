#!/usr/bin/env bash
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
cd "$ROOT_DIR"

for binary in mariadb-install-db mariadbd mariadb-admin php; do
  command -v "$binary" >/dev/null || { printf 'Required local test binary unavailable: %s\n' "$binary" >&2; exit 2; }
done

TEST_ROOT="$(mktemp -d /tmp/checador-m06-trigger-visibility-XXXXXXXX)"
chmod 700 "$TEST_ROOT"
mkdir -m 700 "$TEST_ROOT/data" "$TEST_ROOT/data/tmp"
SERVER_PID=''

cleanup() {
  local rc=$?
  if [[ -S "$TEST_ROOT/mysql.sock" ]]; then
    mariadb-admin --no-defaults --protocol=socket --socket="$TEST_ROOT/mysql.sock" -uroot shutdown >/dev/null 2>&1 || true
  fi
  if [[ -n "$SERVER_PID" ]]; then wait "$SERVER_PID" >/dev/null 2>&1 || true; fi
  if (( rc != 0 )) && [[ -f "$TEST_ROOT/server.log" ]]; then tail -n 30 "$TEST_ROOT/server.log" >&2 || true; fi
  if [[ "$TEST_ROOT" =~ ^/tmp/checador-m06-trigger-visibility-[A-Za-z0-9]+$ \
    && "$(realpath "$TEST_ROOT")" == "$TEST_ROOT" \
    && "$(stat -c %u "$TEST_ROOT")" == "$(id -u)" ]]; then
    rm -rf -- "$TEST_ROOT"
    printf 'ISOLATED_TEST_INSTANCE_REMOVED=YES\n'
  else
    printf 'ISOLATED_TEST_INSTANCE_REMOVED=NO\n' >&2
  fi
  exit "$rc"
}
trap cleanup EXIT

mariadb-install-db --no-defaults --datadir="$TEST_ROOT/data" --tmpdir="$TEST_ROOT/data/tmp" \
  --auth-root-authentication-method=normal --user="$(id -un)" >"$TEST_ROOT/install.log" 2>&1

mariadbd --no-defaults --datadir="$TEST_ROOT/data" --tmpdir="$TEST_ROOT/data/tmp" \
  --socket="$TEST_ROOT/mysql.sock" --pid-file="$TEST_ROOT/mariadb.pid" \
  --log-error="$TEST_ROOT/server.log" --skip-networking --port=0 \
  --user="$(id -un)" >"$TEST_ROOT/stdout.log" 2>&1 &
SERVER_PID=$!

ready=false
for _ in {1..150}; do
  if mariadb-admin --no-defaults --protocol=socket --socket="$TEST_ROOT/mysql.sock" -uroot ping >/dev/null 2>&1; then
    ready=true
    break
  fi
  sleep 0.2
done
[[ "$ready" == true ]] || { printf 'Isolated MariaDB did not become ready.\n' >&2; exit 3; }

identity="$(mariadb --no-defaults --protocol=socket --socket="$TEST_ROOT/mysql.sock" -uroot -N -B \
  -e 'SELECT VERSION(),@@skip_networking,@@datadir,@@socket')"
IFS=$'\t' read -r version no_network datadir socket <<<"$identity"
[[ "$no_network" == 1 && "${datadir%/}" == "$TEST_ROOT/data" && "$socket" == "$TEST_ROOT/mysql.sock" ]] \
  || { printf 'Isolated database identity check failed.\n' >&2; exit 4; }
printf 'ISOLATED_MARIADB=%s; SKIP_NETWORKING=%s; DATADIR=%s\n' "$version" "$no_network" "$datadir"

export JL01B2_ALLOW_DB_RESET=1
export JL01B2_M06_TEST_ROOT="$TEST_ROOT"
export JL01B2_M06_TEST_SOCKET="$TEST_ROOT/mysql.sock"
php -d "mysqli.default_socket=$TEST_ROOT/mysql.sock" tests/v2_m06_trigger_metadata_visibility_tests.php
