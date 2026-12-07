#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
name="checador-f01-env-$$"
HTTP_PID=''
HTTP_PID_B=''
HTTP_PID_C=''
HTTP_PID_D=''
cleanup() {
  local rc=$?
  for pid in "$HTTP_PID" "$HTTP_PID_B" "$HTTP_PID_C" "$HTTP_PID_D"; do if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; done
  if (( rc != 0 )); then for log in "$root/http.log" "$root/http-b.log" "$root/http-c.log" "$root/http-d.log"; do if [[ -f "$log" ]]; then echo "--- $(basename "$log") ---"; tail -n 40 "$log"; fi; done; fi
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
  migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql \
  migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql \
  migraciones/v2/2026_12_07_000002_grant_m11_incidence_authorization_rules_direction.sql \
  migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql \
  migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql \
  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql \
  migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql \
  migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql; do
  mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$migration" >/dev/null
done
# The canonical batch can inspect immutable rejected-attempt evidence while
# reevaluating a completed window. Mirror the existing audit schema in this
# disposable fixture; no operational DDL is executed.
sed 's/`bd_admongas_v2_preprod`/`checador_batch_isolated_v1`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql \
  | mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -e 'ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL'
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < migraciones/v2/2026_12_07_000003_grant_rest_day_exception_direction.sql

# Ephemeral least-privilege account for the persisted daily/weekly read API.
# The fixture can select canonical authorization, schedule, calculation,
# punch, policy, incidence and timezone sources, but has no write privileges.
readonly_user='prompt05_api_reader'
readonly_pass='synthetic-prompt05-readonly'
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 <<SQL
CREATE USER '$readonly_user'@'localhost' IDENTIFIED BY '$readonly_pass';
GRANT SELECT ON checador_batch_isolated_v1.tb_usuarios TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_permission_grants TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.tb_modulos_config TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.tb_estaciones TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_localidades TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_personal TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.tb_multiestacion_usuario TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.tb_multiestacion_puesto TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_localidades_zonas_horarias TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_calculos_jornada TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_jornadas_programadas TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_turnos_plantillas TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_pareos_segmentos TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_marcaciones_crudas TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_calculos_segmentos TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_pareos_marcaciones_asociadas TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_incidencias_aplicaciones TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_incidencias_revisiones TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_incidencias_maestro TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_attendance_policy_versions TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_evaluaciones_administrativas TO '$readonly_user'@'localhost';
GRANT SELECT ON checador_batch_isolated_v1.op_rh_v2_evaluaciones_incidencias TO '$readonly_user'@'localhost';
SQL

HTTP_PORT="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
HTTP_PORT_B="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
HTTP_PORT_C="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
HTTP_PORT_D="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1
export JWT_SECRET=synthetic-m11-policy-http-jwt-key APP_ENV="${M11_TEST_APP_ENV:-dev}" CHECADOR_TEST_HTTP_BASE="http://127.0.0.1:$HTTP_PORT" CHECADOR_TEST_HTTP_BASE_B="http://127.0.0.1:$HTTP_PORT_B" CHECADOR_TEST_HTTP_BASE_C="http://127.0.0.1:$HTTP_PORT_C" CHECADOR_TEST_HTTP_BASE_D="http://127.0.0.1:$HTTP_PORT_D" CHECADOR_P07_DB_USER="$readonly_user" CHECADOR_P07_DB_PASS="$readonly_pass" CHECADOR_M11_API_WRITER_CUT_CONFIRMED=0
export CHECADOR_TEST_CLOCK_LIB="$TROOT/checador_m11_test_clock.so"
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1 CHECADOR_M03_API_ASSIGNMENT_WRITES_ENABLED=1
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
env DB_HOST=localhost DB_PORT=3306 DB_USER="$readonly_user" DB_PASS="$readonly_pass" DB_NAME=checador_batch_isolated_v1 JWT_SECRET="$JWT_SECRET" APP_ENV="$APP_ENV" CHECADOR_TEST_HTTP_BASE_C="http://127.0.0.1:$HTTP_PORT_C" CHECADOR_M03_API_ASSIGNMENT_WRITES_ENABLED=0 \
  php -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$HTTP_PORT_C" -t "$PWD" "$PWD/index.php" >"$TROOT/http-c.log" 2>&1 &
HTTP_PID_C=$!
env DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1 JWT_SECRET="$JWT_SECRET" APP_ENV="$APP_ENV" CHECADOR_TEST_HTTP_BASE_D="http://127.0.0.1:$HTTP_PORT_D" CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1 \
  php -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$HTTP_PORT_D" -t "$PWD" "$PWD/index.php" >"$TROOT/http-d.log" 2>&1 &
HTTP_PID_D=$!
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
for _ in {1..100}; do
  if python3 -c "import socket;s=socket.create_connection(('127.0.0.1',$HTTP_PORT_C),timeout=.2);s.close()" >/dev/null 2>&1; then break; fi
  if ! kill -0 "$HTTP_PID_C" 2>/dev/null; then echo 'BLOCKED: read-only loopback API server did not start'; exit 2; fi
  sleep .1
done
for _ in {1..100}; do
  if python3 -c "import socket;s=socket.create_connection(('127.0.0.1',$HTTP_PORT_D),timeout=.2);s.close()" >/dev/null 2>&1; then break; fi
  if ! kill -0 "$HTTP_PID_D" 2>/dev/null; then echo 'BLOCKED: cut-enabled loopback API server did not start'; exit 2; fi
  sleep .1
done
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_m11_policy_http_tests.php
if [[ -n "${CHECADOR_PORTAL3_M11_SQL_TEST:-}" ]]; then
  [[ -f "$CHECADOR_PORTAL3_M11_SQL_TEST" ]] || { echo 'BLOCKED: Portal3 M11 SQL integration test path is invalid'; exit 2; }
  env CHECADOR_API_TEST_GUARD="$PWD/tests/test_mariadb_isolation_guard.php" \
    php -d mysqli.default_socket="$TROOT/mysql.sock" "$CHECADOR_PORTAL3_M11_SQL_TEST"
fi
if [[ -n "${CHECADOR_PORTAL3_B01_REPAIR_TEST:-}" ]]; then
  [[ -f "$CHECADOR_PORTAL3_B01_REPAIR_TEST" ]] || { echo 'BLOCKED: Portal3 B01 repair test path is invalid'; exit 2; }
  env CHECADOR_API_TEST_GUARD="$PWD/tests/test_mariadb_isolation_guard.php" \
    php -d mysqli.default_socket="$TROOT/mysql.sock" "$CHECADOR_PORTAL3_B01_REPAIR_TEST"
fi
