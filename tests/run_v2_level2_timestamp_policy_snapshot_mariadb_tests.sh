#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."

for command_name in php mariadb-install-db mariadbd mariadb mariadb-admin; do
  command -v "$command_name" >/dev/null 2>&1 || { echo "BLOCKED: missing required command $command_name"; exit 2; }
done

TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
SERVER_PID=''
cleanup() {
  local result=$?
  if [[ -S "$TROOT/mysql.sock" ]]; then
    mariadb-admin --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true
  fi
  if [[ -n "$SERVER_PID" ]]; then
    wait "$SERVER_PID" >/dev/null 2>&1 || true
  fi
  if (( result != 0 )) && [[ -f "$TROOT/mariadb.log" ]]; then
    echo 'MARIADB_SYNTHETIC_LOG_BEGIN'
    tail -60 "$TROOT/mariadb.log"
    echo 'MARIADB_SYNTHETIC_LOG_END'
  fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then
    rm -rf -- "$TROOT"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  else
    echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"
  fi
  return "$result"
}
trap cleanup EXIT INT TERM

[[ "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" \
  --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" \
  --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" \
  --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
SERVER_PID=$!
for _ in {1..120}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]

identity="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B \
  -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@skip_networking,@@pid_file')"
IFS=$'\t' read -r version database datadir socket port skip_networking pid_file <<<"$identity"
[[ "$database" == 'NULL' && "$datadir" == "$TROOT/data/" && "$socket" == "$TROOT/mysql.sock" \
  && "$port" == '0' && "$skip_networking" == '1' && "$pid_file" == "$TROOT/mariadb.pid" ]]
db_pid="$(cat "$TROOT/mariadb.pid")"
cmdline="$(tr '\0' ' ' < "/proc/$db_pid/cmdline")"
[[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* \
  && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
echo "ISOLATION_VERIFIED: version=$version socket=$socket port=$port skip_networking=$skip_networking"

database_name='bd_admongas_v2_test_20261002'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" \
  -e "CREATE DATABASE $database_name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
for migration in \
  migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
  migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql; do
  mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" "$database_name" < "$migration"
done

export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME="$database_name"
echo "MARIADB_VERSION=$version"
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_level2_telemetry_coverage_runtime_tests.php
