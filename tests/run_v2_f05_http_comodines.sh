#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
SERVER_PID=''
cleanup() {
  if [[ -n "$SERVER_PID" ]]; then kill "$SERVER_PID" 2>/dev/null || true; wait "$SERVER_PID" 2>/dev/null || true; fi
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES; else echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"; fi
}
trap cleanup EXIT
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
for i in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
files=(migraciones/bootstrap/preprod_baseline_legacy_schema.sql tests/fixtures/op_rh_personal_localidad_version.sql migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql migraciones/v2/2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql migraciones/v2/2026_11_02_000002_allow_explicit_day_off_assignments.sql docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql)
for f in "${files[@]}"; do mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$f" >/dev/null; done
# Temporary PIN HTTP regression uses the same disposable fixture, the canonical
# additive schema migrations, and the real controller/service paths.
for f in \
  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql \
  migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql \
  migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql; do
  mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$f" >/dev/null
done
# The proposed coverage DDL is used solely as an isolated test fixture.
sed -n '/^CREATE TABLE op_rh_v2_worker_workplace_coverage_versions/,/^-- ============================= POSTFLIGHT/p' docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_PROPOSAL_2026-11-09.sql | mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -e 'ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL'
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1 JWT_SECRET=synthetic-f05-http-key CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=1 CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1
export CHECADOR_TEMPORARY_DIRECT_ENABLED=1 CHECADOR_TEMPORARY_PIN_ONLY_ENABLED=1
export CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID=pin-fixture
export CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID=attempt-fixture
export CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING="$(php -r 'echo json_encode(["pin-fixture"=>base64_encode(str_repeat("L",32))], JSON_THROW_ON_ERROR);')"
export CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING="$(php -r 'echo json_encode(["attempt-fixture"=>base64_encode(str_repeat("A",32))], JSON_THROW_ON_ERROR);')"
port="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m); if(!$s)exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
export F05_HTTP_URL="http://127.0.0.1:$port/portal-api-v.1.0.1/api/v2/journeys/evaluate"
export F05_GATE_URL="http://127.0.0.1:$port/__f05_gate" F05_REPO_ROOT="$PWD"
cat > "$TROOT/router.php" <<'PHP'
<?php
if (($_SERVER['REQUEST_URI'] ?? '') === '/__f05_gate') {
    require_once getenv('F05_REPO_ROOT').'/modelo/v2/journey/JourneyPairingService.php';
    header('Content-Type: application/json');
    echo json_encode(['sapi'=>PHP_SAPI, 'enabled'=>JourneyPairingService::v11PersistenceEnabled()]);
    return;
}
require getenv('F05_REPO_ROOT').'/index.php';
PHP
php -d mysqli.default_socket="$TROOT/mysql.sock" -S "127.0.0.1:$port" -t "$PWD" "$TROOT/router.php" >"$TROOT/http.log" 2>&1 & SERVER_PID=$!
for _ in {1..50}; do curl --silent --fail "$F05_GATE_URL" >/dev/null && break; sleep .1; done
curl --silent --fail "$F05_GATE_URL" >/dev/null
php tests/v2_level2_f05_http_comodines_tests.php || { cat "$TROOT/http.log"; exit 1; }
php tests/v2_temporary_access_direct_pin_validation_http_tests.php || { cat "$TROOT/http.log"; exit 1; }
