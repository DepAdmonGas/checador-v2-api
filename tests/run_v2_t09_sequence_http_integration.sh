#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
TROOT="$(mktemp -d /tmp/checador-sequence-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
SERVER_PID=''
SERVER2_PID=''
cleanup() {
  if [[ -n "$SERVER2_PID" ]]; then kill "$SERVER2_PID" 2>/dev/null || true; wait "$SERVER2_PID" 2>/dev/null || true; fi
  if [[ -n "$SERVER_PID" ]]; then kill "$SERVER_PID" 2>/dev/null || true; wait "$SERVER_PID" 2>/dev/null || true; fi
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-sequence-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES; else echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"; fi
}
trap cleanup EXIT
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
for i in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT COALESCE(DATABASE(),"NULL"), @@datadir, @@socket, @@port, @@pid_file')"
printf 'ISOLATION_IDENTITY=%s\n' "$identity"
expected="$(printf 'NULL\t%s/data/\t%s/mysql.sock\t0\t%s/mariadb.pid' "$TROOT" "$TROOT" "$TROOT")"
[[ "$identity" == "$expected" ]]
pid="$(cat "$TROOT/mariadb.pid")"
cmdline="$(tr '\0' ' ' < "/proc/$pid/cmdline")"
[[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
[[ "$(stat -c %u "$TROOT")" == "$(id -u)" && "$(realpath "$TROOT")" == "$TROOT" ]]
echo INSTANCE_VERIFIED_BEFORE_SCHEMA_WRITE
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_t09_isolated CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
files=(migraciones/bootstrap/preprod_baseline_legacy_schema.sql tests/fixtures/t09_personal_no_colaborador.sql migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql)
for f in "${files[@]}"; do mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_t09_isolated < "$f" >/dev/null; done
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_t09_isolated
export APP_ENV=testing CHECADOR_DEPLOYMENT_PROFILE=testing RAW_PUNCH_INTEGRITY_MANDATORY=true RAW_PUNCH_ACTIVE_KEY_ID=test-key-v1
export RAW_PUNCH_KEY_RING='{"test-key-v1":"synthetic-local-hmac-secret-for-integration-only"}'
export T09_TEST_SOCKET="$TROOT/mysql.sock" T09_TEST_URL='http://127.0.0.1:18091/api/v2/punch-events'
if ss -ltn | grep -Eq ':(18091|18092)[[:space:]]'; then echo 'BLOCKED: HTTP test port already occupied'; exit 2; fi
php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18091 -t "$PWD" "$PWD/index.php" >"$TROOT/http.log" 2>&1 & SERVER_PID=$!
php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18092 -t "$PWD" "$PWD/index.php" >"$TROOT/http2.log" 2>&1 & SERVER2_PID=$!
for i in {1..50}; do status=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$T09_TEST_URL" || true); [[ "$status" == 401 ]] && break; sleep .1; done
[[ "$status" == 401 ]]
for i in {1..50}; do status=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' 'http://127.0.0.1:18092/api/v2/punch-events' || true); [[ "$status" == 401 ]] && break; sleep .1; done
[[ "$status" == 401 ]]
php tests/v2_t09_sequence_http_fixture.php || { cat "$TROOT/http.log"; exit 1; }
