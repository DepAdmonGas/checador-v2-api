#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."

for cmd in php mariadb-install-db mariadbd mariadb mariadb-admin python3 curl; do
  command -v "$cmd" >/dev/null 2>&1 || { echo "BLOCKED: missing $cmd"; exit 2; }
done
B01_MARIADB_IMAGE="${B01_MARIADB_IMAGE:-}"
if [[ -n "$B01_MARIADB_IMAGE" ]]; then command -v podman >/dev/null 2>&1 || { echo 'BLOCKED: B01_MARIADB_IMAGE requires podman'; exit 2; }; fi

TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
DB_PID='' HTTP_PID='' HTTP_PID_B='' DB_CONTAINER=''
cleanup() {
  local rc=$?
  [[ -z "$HTTP_PID" ]] || { kill "$HTTP_PID" 2>/dev/null || true; wait "$HTTP_PID" 2>/dev/null || true; }
  [[ -z "$HTTP_PID_B" ]] || { kill "$HTTP_PID_B" 2>/dev/null || true; wait "$HTTP_PID_B" 2>/dev/null || true; }
  if [[ -n "$DB_CONTAINER" ]]; then podman stop "$DB_CONTAINER" >/dev/null 2>&1 || true; fi
  [[ ! -S "$TROOT/mysql.sock" || -n "$DB_CONTAINER" ]] || mariadb-admin --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true
  [[ -z "$DB_PID" ]] || wait "$DB_PID" 2>/dev/null || true
  if (( rc != 0 )); then
    [[ ! -f "$TROOT/install.log" ]] || { echo INSTALL_LOG_BEGIN; tail -40 "$TROOT/install.log"; echo INSTALL_LOG_END; }
    [[ ! -f "$TROOT/mariadb.log" ]] || { echo MARIADB_LOG_BEGIN; tail -60 "$TROOT/mariadb.log"; echo MARIADB_LOG_END; }
    [[ ! -f "$TROOT/http.log" ]] || { echo HTTP_LOG_BEGIN; tail -60 "$TROOT/http.log"; echo HTTP_LOG_END; }
  fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then
    rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES
  else echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"; fi
  return "$rc"
}
trap cleanup EXIT INT TERM
[[ "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]
if [[ -n "$B01_MARIADB_IMAGE" ]]; then
  imageId="$(podman image inspect --format '{{.Id}}' "$B01_MARIADB_IMAGE")"
  [[ -n "$imageId" ]] || { echo "BLOCKED: MariaDB image not found locally: $B01_MARIADB_IMAGE"; exit 2; }
  containerTag="b01-mariadb-$(basename "$TROOT" | tr '[:upper:]' '[:lower:]')"
  [[ "$containerTag" =~ ^b01-mariadb-[a-z0-9-]+$ ]]
  DB_CONTAINER="$containerTag"
  podman run --rm --network=none --userns=keep-id --user="$(id -u):$(id -g)" -v "$TROOT:$TROOT:Z" --entrypoint mariadb-install-db "$B01_MARIADB_IMAGE" --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
  podman run --detach --name "$DB_CONTAINER" --network=none --userns=keep-id --user="$(id -u):$(id -g)" -v "$TROOT:$TROOT:Z" --entrypoint mariadbd "$B01_MARIADB_IMAGE" --no-defaults --user="$(id -u)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" >/dev/null
else
  TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
  mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
  DB_PID=$!
fi
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@pid_file')"
expected="$(printf 'NULL\t%s/data/\t%s/mysql.sock\t0\t%s/mariadb.pid' "$TROOT" "$TROOT" "$TROOT")"
[[ "$identity" == "$expected" ]]
dbpid="$(cat "$TROOT/mariadb.pid")"; cmdline="$(tr '\0' ' ' <"/proc/$dbpid/cmdline")"
if [[ -n "$DB_CONTAINER" ]]; then
  containerState="$(podman inspect --format '{{.State.Running}}|{{.HostConfig.NetworkMode}}' "$DB_CONTAINER")"
  [[ "$containerState" == 'true|none' ]]
  portBindings="$(podman inspect --format '{{json .NetworkSettings.Ports}}' "$DB_CONTAINER")"
  python3 -c 'import json,sys; p=json.loads(sys.argv[1]); assert not any(v for v in (p or {}).values())' "$portBindings"
  podman top "$DB_CONTAINER" args | rg -q 'mariadbd.*--datadir=.*--socket=.*--skip-networking.*--port=0'
  echo "MARIADB_IMAGE_ID=$imageId"
  echo 'MARIADB_CONTAINER_ISOLATION=network none; no published ports'
else
  dbpid="$(cat "$TROOT/mariadb.pid")"; cmdline="$(tr '\0' ' ' <"/proc/$dbpid/cmdline")"
  [[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
fi
version="$(mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT VERSION()')"
echo "MARIADB_VERSION=$version"
echo 'ISOLATION_VERIFIED=private datadir, private Unix socket, no network, port 0'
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
  mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 <"$migration" >/dev/null
done
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -e 'ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL'

PORT="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
PORT_B="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1 JWT_SECRET=synthetic-b01-jwt-secret APP_ENV=test
export CHECADOR_TEST_HTTP_BASE="http://127.0.0.1:$PORT" CHECADOR_TEST_HTTP_BASE_B="http://127.0.0.1:$PORT_B"
export B01_MARIADB_CONTAINER="$DB_CONTAINER"
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=0 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=0
php -d date.timezone=America/Mexico_City -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$PORT" -t "$PWD" "$PWD/index.php" >"$TROOT/http.log" 2>&1 & HTTP_PID=$!
php -d date.timezone=America/Mexico_City -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$PORT_B" -t "$PWD" "$PWD/index.php" >"$TROOT/http-b.log" 2>&1 & HTTP_PID_B=$!
for port in "$PORT" "$PORT_B"; do
  for _ in {1..100}; do
    if python3 -c "import socket;s=socket.create_connection(('127.0.0.1',$port),timeout=.2);s.close()" >/dev/null 2>&1; then break; fi
    sleep .1
  done
done
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_b01_durable_falta_http_tests.php setup
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_b01_durable_falta_http_tests.php pre

# The pre-migration requests above prove the human decision remains closed;
# install the additive schema only into this disposable instance.
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_b01_durable_falta_http_tests.php post
echo 'B01_HTTP_SQL_RESULT=PASS'
