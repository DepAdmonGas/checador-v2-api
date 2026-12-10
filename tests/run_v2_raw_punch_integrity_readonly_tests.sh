#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
test_root="$(mktemp -d /tmp/aud-a01-verify.XXXXXX)"
socket_path="$test_root/mysql.sock"
mkdir -p "$test_root/tmp"
os_user="$(id -un)"
test_db_password="$(openssl rand -hex 24)"
server_pid=""

cleanup() {
  if [[ -n "$server_pid" ]]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  rm -rf -- "$test_root"
}
trap cleanup EXIT INT TERM

mariadb-install-db --no-defaults --auth-root-authentication-method=normal --skip-test-db --tmpdir="$test_root/tmp" --datadir="$test_root/data" --user="$os_user" >"$test_root/install.log" 2>&1 || { cat "$test_root/install.log" >&2; exit 1; }
mariadbd --no-defaults --user="$os_user" --tmpdir="$test_root/tmp" --datadir="$test_root/data" --socket="$socket_path" --pid-file="$test_root/mariadb.pid" --skip-networking --log-error="$test_root/mariadb.log" --innodb-buffer-pool-size=64M --max-connections=30 &
server_pid=$!

ready=0
for _ in $(seq 1 100); do
  if mariadb-admin --no-defaults --protocol=socket --socket="$socket_path" -uroot --skip-password ping >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 0.1
done
if [[ "$ready" != 1 ]]; then
  cat "$test_root/mariadb.log" >&2
  exit 1
fi

mariadb --no-defaults --protocol=socket --socket="$socket_path" -uroot --skip-password <<SQL
CREATE DATABASE aud_a01_verify_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE aud_a01_verify_wrong CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'jlverify_test'@'localhost' IDENTIFIED BY '${test_db_password}';
CREATE USER 'jlverify_other'@'localhost' IDENTIFIED BY '${test_db_password}';
GRANT ALL PRIVILEGES ON aud_a01_verify_fixture.* TO 'jlverify_test'@'localhost';
GRANT ALL PRIVILEGES ON aud_a01_verify_wrong.* TO 'jlverify_test'@'localhost';
GRANT ALL PRIVILEGES ON aud_a01_verify_fixture.* TO 'jlverify_other'@'localhost';
SQL

export DB_HOST=localhost
export DB_SOCKET="$socket_path"
export DB_USER=jlverify_test
export DB_PASS="$test_db_password"
export DB_NAME=aud_a01_verify_fixture
export DB_PORT=3306
export RAW_PUNCH_INTEGRITY_MANDATORY=true

php "$repo_root/tests/v2_raw_punch_integrity_readonly_tests.php"
