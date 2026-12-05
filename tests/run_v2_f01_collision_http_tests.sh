#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-f01-env-XXXXXXXX)
name="checador-f01-env-$$"
http_pid=''
cleanup() {
  local rc=$?
  if [[ -n "$http_pid" ]]; then kill "$http_pid" 2>/dev/null || true; wait "$http_pid" 2>/dev/null || true; fi
  if (( rc != 0 )); then
    podman inspect --format 'CONTAINER_STATUS={{.State.Status}} EXIT={{.State.ExitCode}} OOM={{.State.OOMKilled}} ERROR={{.State.Error}}' "$name" 2>&1 || true
    podman logs --tail 60 "$name" 2>&1 || true
    stat -c 'SOCKET=%F owner=%u:%g mode=%a' "$root/socket/mysql.sock" 2>&1 || true
  fi
  podman rm -f "$name" >/dev/null 2>&1 || true
  if [[ "$root" =~ ^/tmp/checador-f01-env-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" && "$(stat -c %u "$root")" == "$(id -u)" ]]; then
    rm -rf -- "$root"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  fi
}
trap cleanup EXIT
mkdir -m 700 "$root/socket"
podman run -d --name "$name" --network none --userns keep-id:uid=999,gid=999 --user 999:999 \
  -v "$root/socket:/fixture:rw,z" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes \
  docker.io/library/mariadb:10.11.19 --skip-networking --port=0 --socket=/fixture/mysql.sock --innodb-buffer-pool-size=32M --performance-schema=OFF >/dev/null
ready=false
for _ in {1..150}; do
  if [[ "$(podman logs "$name" 2>&1)" == *'MariaDB init process done'* ]] && podman exec "$name" mariadb-admin --protocol=socket --socket=/fixture/mysql.sock -uroot ping >/dev/null 2>&1; then ready=true; break; fi
  sleep .2
done
[[ "$ready" == true ]]
identity=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -N -B -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@skip_networking')
IFS=$'\t' read -r version database datadir socket port skip_networking <<<"$identity"
[[ "$version" == 10.11.19-MariaDB-* && "$database" == NULL && "$datadir" == /var/lib/mysql/ && "$socket" == /fixture/mysql.sock && "$port" == 0 && "$skip_networking" == 1 ]]
[[ "$(podman inspect --format '{{.HostConfig.NetworkMode}}' "$name")" == none ]]
processes=$(podman top "$name" args)
[[ "$processes" == *'mariadbd'* && "$processes" == *'--skip-networking'* && "$processes" == *'--port=0'* && "$processes" == *'--socket=/fixture/mysql.sock'* ]]
[[ "$(stat -c '%a:%u' "$root/socket")" == "700:$(id -u)" ]]
echo "ISOLATION_VERIFIED=$identity"
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e 'CREATE DATABASE f01_environment_fixture'
for migration in migraciones/bootstrap/preprod_baseline_legacy_schema.sql tests/fixtures/t09_personal_no_colaborador.sql migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql; do
  podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f01_environment_fixture < "$migration"
done
sed 's/`bd_admongas_v2_preprod`/`f01_environment_fixture`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f01_environment_fixture
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=f01_environment_fixture
export APP_ENV=testing CHECADOR_DEPLOYMENT_PROFILE=testing RAW_PUNCH_INTEGRITY_MANDATORY=true RAW_PUNCH_ACTIVE_KEY_ID=test-key-v1
export RAW_PUNCH_KEY_RING='{"test-key-v1":"synthetic-local-hmac-secret-for-integration-only"}'
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')
php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port" -t "$PWD" "$PWD/index.php" >"$root/http.log" 2>&1 & http_pid=$!
for _ in {1..80}; do if curl -s -o /dev/null "http://127.0.0.1:$port/api/v2/punch-events"; then break; fi; sleep .1; done
F01_SOCKET="$root/socket/mysql.sock" F01_HTTP_PORT="$port" php tests/v2_f01_collision_http_tests.php || { cat "$root/http.log"; exit 1; }
