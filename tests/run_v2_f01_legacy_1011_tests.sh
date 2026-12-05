#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
name="checador-f01-env-$$"
cleanup() {
  local rc=$?
  if (( rc != 0 )); then podman logs --tail 30 "$name" 2>&1 || true; fi
  podman rm -f "$name" >/dev/null 2>&1 || true
  if [[ "$root" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" && "$(stat -c %u "$root")" == "$(id -u)" ]]; then
    rm -rf -- "$root"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  fi
}
trap cleanup EXIT
mkdir -m 700 "$root/data"
podman run -d --name "$name" --network none --pid host --userns keep-id:uid=999,gid=999 --user 999:999 \
  -v "$root:$root:rw,z" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes \
  docker.io/library/mariadb:10.11.19 --skip-networking --port=0 --datadir="$root/data" --socket="$root/mysql.sock" --pid-file="$root/mariadb.pid" >/dev/null
ready=false
for _ in {1..150}; do
  if [[ "$(podman logs "$name" 2>&1)" == *'MariaDB init process done'* ]] && podman exec "$name" mariadb-admin --protocol=socket --socket="$root/mysql.sock" -uroot ping >/dev/null 2>&1; then ready=true; break; fi
  sleep .2
done
[[ "$ready" == true ]]
identity=$(podman exec "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot -N -B -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@skip_networking')
IFS=$'\t' read -r version database datadir socket port skip_networking <<<"$identity"
[[ "$version" == 10.11.19-MariaDB-* && "$database" == NULL && "$datadir" == "$root/data/" && "$socket" == "$root/mysql.sock" && "$port" == 0 && "$skip_networking" == 1 ]]
[[ "$(podman inspect --format '{{.HostConfig.NetworkMode}}' "$name")" == none ]]
processes=$(podman top "$name" args)
[[ "$processes" == *'mariadbd'* && "$processes" == *'--skip-networking'* && "$processes" == *'--port=0'* && "$processes" == *"--datadir=$root/data"* && "$processes" == *"--socket=$root/mysql.sock"* ]]
[[ "$(stat -c '%a:%u' "$root")" == "700:$(id -u)" ]]
echo "ISOLATION_VERIFIED=$identity"
podman exec "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot -e 'CREATE DATABASE bd_admongas_v2_test_20261002 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
for migration in migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql; do
 podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot bd_admongas_v2_test_20261002 < "$migration"
done
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$root/mysql.sock" DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=bd_admongas_v2_test_20261002
php -d mysqli.default_socket="$root/mysql.sock" tests/v2_level2_telemetry_coverage_runtime_tests.php
