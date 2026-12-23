#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
server=''
cleanup() {
  local rc=$?
  if (( rc != 0 )) && [[ -f "$root/mariadb.log" ]]; then tail -40 "$root/mariadb.log"; fi
  if [[ -S "$root/mysql.sock" ]]; then mariadb-admin --no-defaults --protocol=socket --socket="$root/mysql.sock" -uroot shutdown >/dev/null 2>&1 || true; fi
  if [[ -n "$server" ]]; then wait "$server" 2>/dev/null || true; fi
  if [[ "$root" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" && "$(stat -c %u "$root")" == "$(id -u)" ]]; then
    rm -rf -- "$root"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  fi
  return "$rc"
}
trap cleanup EXIT
mkdir -m 700 "$root/data" "$root/tmp"
export TMPDIR="$root/tmp"
mariadb-install-db --no-defaults --datadir="$root/data" --user="$(id -un)" --auth-root-authentication-method=normal --skip-test-db >/dev/null
mariadbd --no-defaults --user="$(id -un)" --datadir="$root/data" --tmpdir="$root/tmp" --socket="$root/mysql.sock" --pid-file="$root/mariadb.pid" --skip-networking --port=0 --log-error="$root/mariadb.log" &
server=$!
ready=false
for _ in {1..100}; do
  if mariadb-admin --no-defaults --protocol=socket --socket="$root/mysql.sock" -uroot ping >/dev/null 2>&1; then ready=true; break; fi
  sleep 0.2
done
[[ "$ready" == true ]]
identity=$(mariadb --no-defaults --protocol=socket --socket="$root/mysql.sock" -uroot -N -B -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@skip_networking')
IFS=$'\t' read -r version database datadir socket port skip_networking <<<"$identity"
[[ "$database" == NULL && "$datadir" == "$root/data/" && "$socket" == "$root/mysql.sock" && "$port" == 0 && "$skip_networking" == 1 ]]
echo "ISOLATION_VERIFIED=$identity"
mariadb --no-defaults --protocol=socket --socket="$root/mysql.sock" -uroot -e 'CREATE DATABASE bd_admongas_v2_test_20261002 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
for migration in \
  migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
  migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql \
  migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql \
  migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql; do
  mariadb --no-defaults --protocol=socket --socket="$root/mysql.sock" -uroot bd_admongas_v2_test_20261002 < "$migration" >/dev/null
done
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$root/mysql.sock"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=bd_admongas_v2_test_20261002
php -d mysqli.default_socket="$root/mysql.sock" tests/v2_journey_calculation_break_focused_tests.php
