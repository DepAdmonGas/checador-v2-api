#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
name="checador-f01-env-$$"
HTTP_PID=''
HTTP_PID_B=''
cleanup() {
  local rc=$?
  for pid in "$HTTP_PID" "$HTTP_PID_B"; do if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; done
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
TROOT="$root"
gcc -shared -fPIC -O2 -o "$TROOT/checador_m11_test_clock.so" tests/fixtures/checador_m11_test_clock.c -ldl
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'

for migration in \
  migraciones/bootstrap/preprod_baseline_legacy_schema.sql \
  tests/fixtures/t09_personal_no_colaborador.sql \
  tests/fixtures/op_rh_personal_localidad_version.sql \
  migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
  migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql \
  migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql \
  migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql \
  migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql \
  migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql \
  migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql \
  migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql \
  migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql \
  migraciones/v2/2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql \
  migraciones/v2/2026_11_02_000002_allow_explicit_day_off_assignments.sql \
  docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql \
  migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql \
  migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql \
  migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql \
  migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql \
  migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql \
  migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql \
  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql \
  migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql \
  migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql; do
  mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$migration" >/dev/null
done
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -e 'ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL'

HTTP_PORT="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
HTTP_PORT_B="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1
export JWT_SECRET=synthetic-m11-policy-http-jwt-key APP_ENV="${M11_TEST_APP_ENV:-dev}" CHECADOR_TEST_HTTP_BASE="http://127.0.0.1:$HTTP_PORT" CHECADOR_TEST_HTTP_BASE_B="http://127.0.0.1:$HTTP_PORT_B"
export CHECADOR_TEST_CLOCK_LIB="$TROOT/checador_m11_test_clock.so"
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1
export CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0
export CHECADOR_TEMPORARY_DIRECT_ENABLED=1 CHECADOR_TEMPORARY_PIN_ONLY_ENABLED=1
export CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID=pin-fixture
export CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID=attempt-fixture
export CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING="$(php -r 'echo json_encode(["pin-fixture"=>base64_encode(str_repeat("L",32))], JSON_THROW_ON_ERROR);')"
export CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING="$(php -r 'echo json_encode(["attempt-fixture"=>base64_encode(str_repeat("A",32))], JSON_THROW_ON_ERROR);')"
php -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$HTTP_PORT" -t "$PWD" "$PWD/index.php" >"$TROOT/http.log" 2>&1 &
HTTP_PID=$!
php -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$HTTP_PORT_B" -t "$PWD" "$PWD/index.php" >"$TROOT/http-b.log" 2>&1 &
HTTP_PID_B=$!
for _ in {1..100}; do
  if python3 -c "import socket;s=socket.create_connection(('127.0.0.1',$HTTP_PORT),timeout=.2);s.close()" >/dev/null 2>&1; then break; fi
  if ! kill -0 "$HTTP_PID" 2>/dev/null; then echo 'BLOCKED: loopback API server did not start'; exit 2; fi
  sleep .1
done
for _ in {1..100}; do
  if python3 -c "import socket;s=socket.create_connection(('127.0.0.1',$HTTP_PORT_B),timeout=.2);s.close()" >/dev/null 2>&1; then break; fi
  if ! kill -0 "$HTTP_PID_B" 2>/dev/null; then echo 'BLOCKED: second loopback API server did not start'; exit 2; fi
  sleep .1
done
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_m11_policy_http_tests.php
