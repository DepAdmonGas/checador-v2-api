#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."

for command_name in php gcc mariadb-install-db mariadbd mariadb mariadb-admin; do
  command -v "$command_name" >/dev/null 2>&1 || { echo "BLOCKED: missing required command $command_name"; exit 2; }
done
TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
gcc -shared -fPIC -O2 -o "$TROOT/checador_m11_test_clock.so" tests/fixtures/checador_m11_test_clock.c -ldl
SERVER_PID=''
cleanup() {
  local result=$?
  if [[ -n "$SERVER_PID" ]]; then kill "$SERVER_PID" 2>/dev/null || true; wait "$SERVER_PID" 2>/dev/null || true; fi
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if (( result != 0 )); then
    [[ ! -f "$TROOT/mariadb.log" ]] || { echo 'MARIADB_SYNTHETIC_LOG_BEGIN'; tail -80 "$TROOT/mariadb.log"; echo 'MARIADB_SYNTHETIC_LOG_END'; }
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

[[ "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
SERVER_PID=$!
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@pid_file')"
expected="$(printf 'NULL\t%s/data/\t%s/mysql.sock\t0\t%s/mariadb.pid' "$TROOT" "$TROOT" "$TROOT")"
[[ "$identity" == "$expected" ]]
db_pid="$(cat "$TROOT/mariadb.pid")"
cmdline="$(tr '\0' ' ' < "/proc/$db_pid/cmdline")"
[[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
echo 'ISOLATION_VERIFIED: private disposable MariaDB, Unix socket, network disabled, port 0'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'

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
  migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql; do
  mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$migration" >/dev/null
done

for migration in migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql; do
  mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$migration" >/dev/null
done
sed 's/`bd_admongas_v2_preprod`/`checador_batch_isolated_v1`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
export CHECADOR_TEST_CLOCK_LIB="$TROOT/checador_m11_test_clock.so"
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1 CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_m11_lateness_batch_mariadb_tests.php
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_journey_batch_future_window_mariadb_tests.php

# Test-only minimal Portal3 parent interface. This is not a release migration
# and is never installed in a shared or real database.
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 <<'SQL'
CREATE TABLE op_rh_v2_portal_worker_identity (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_usuario INT NOT NULL,
  id_personal INT NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_test_identity_user FOREIGN KEY (id_usuario) REFERENCES tb_usuarios(id),
  CONSTRAINT fk_test_identity_worker FOREIGN KEY (id_personal) REFERENCES op_rh_personal(id)
) ENGINE=InnoDB;
SQL

PRE_MIGRATION_RAW_COUNT="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -N -B -e 'SELECT COUNT(*) FROM op_rh_v2_marcaciones_crudas')"
PRE_MIGRATION_IMMUTABILITY_TRIGGER_COUNT="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -N -B -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada','op_rh_v2_marcaciones_intentos_auditoria') AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION IN ('UPDATE','DELETE')")"
export PRE_MIGRATION_RAW_COUNT PRE_MIGRATION_IMMUTABILITY_TRIGGER_COUNT

for migration in \
  migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql \
  migraciones/v2/2026_12_22_000001_create_remote_source_completeness.sql \
  migraciones/v2/2026_12_22_000002_add_remote_source_policy_revocation_state.sql; do
  mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$migration" >/dev/null
done
php -d mysqli.default_socket="$TROOT/mysql.sock" tests/v2_remote_capture_migrations_mariadb_tests.php

# Minimal M06 schema stub used only to parse the optional read-only diagnostic.
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 <<'SQL'
ALTER TABLE op_rh_v2_incidencias_revisiones
  ADD COLUMN id_m06_authorization_evidence BIGINT UNSIGNED NULL,
  ADD COLUMN id_m06_responsibility_version BIGINT UNSIGNED NULL,
  ADD COLUMN modalidad_autorizacion_m06 VARCHAR(32) NULL;
CREATE TABLE op_rh_v2_m06_authorization_evidence (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  id_localidad INT NOT NULL,
  id_politica_m11 BIGINT UNSIGNED NULL,
  accion VARCHAR(32) NOT NULL DEFAULT 'APPROVE',
  modalidad VARCHAR(32) NOT NULL DEFAULT 'DIRECT',
  permission_decision VARCHAR(32) NOT NULL DEFAULT 'ALLOW',
  created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_m06_responsibility_versions (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  id_localidad INT NOT NULL,
  version_numero INT NOT NULL,
  estado VARCHAR(32) NOT NULL,
  efectiva_desde_utc DATETIME NOT NULL,
  efectiva_hasta_utc DATETIME NULL,
  publicado_at_utc DATETIME NULL
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_m06_responsibility_workplace_control (
  id_localidad INT NOT NULL PRIMARY KEY,
  ultima_version_numero INT NOT NULL DEFAULT 0,
  ultima_version_id BIGINT UNSIGNED NULL
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_m06_authorization_evidence_revisions (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  id_evidence BIGINT UNSIGNED NOT NULL,
  relacion VARCHAR(32) NOT NULL,
  id_incidencia_revision BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;
SQL

for sql_file in \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/POLICY_PROVENANCE_READ_ONLY.sql \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/POLICY_PROVENANCE_M06_READ_ONLY.sql \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/REVOCATION_PRECHECK_READ_ONLY.sql \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_PREFLIGHT_READ_ONLY.sql \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_POSTFLIGHT_READ_ONLY.sql \
  docs/release/2026-12-29/FINAL_API_05/INCIDENCE_PROVENANCE_READ_ONLY.sql \
  docs/release/2026-12-29/FINAL_API_05/INCIDENCE_M06_ACTIVATION_READ_ONLY.sql \
  docs/release/2026-12-29/FINAL_API_05/J1_LATE_EXIT_CONFLICT_READ_ONLY.sql; do
  sed 's/bd_admongas_v2_preprod/checador_batch_isolated_v1/g' "$sql_file" | mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 >/dev/null
done
echo 'PASS package read-only SQL parses and runs against compatible synthetic schema'

# A missing Portal3 identity parent demonstrates why the official multi-DDL
# migration must not be rerun blindly after a partial application.
PARTIAL_DB='checador_capture_partial_fixture'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" <<SQL
CREATE DATABASE $PARTIAL_DB CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci;
SQL
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" "$PARTIAL_DB" <<'SQL'
CREATE TABLE tb_usuarios (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_personal (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_localidades (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_marcaciones_crudas (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_uuid VARCHAR(64) NOT NULL,
  id_dispositivo INT NOT NULL,
  referencia_externa_personal VARCHAR(64) NOT NULL,
  source_timestamp_raw VARCHAR(64) NOT NULL,
  UNIQUE KEY idx_idempotencia_dispositivo_event (id_dispositivo,event_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL
if mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" "$PARTIAL_DB" < migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql >"$TROOT/partial-migration.log" 2>&1; then
  echo 'FAIL partial migration unexpectedly succeeded without Portal3 identity table'
  exit 1
fi
partial_state="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" "$PARTIAL_DB" -N -B -e "SELECT (SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME='id_dispositivo'),(SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_portal_capture_operations')")"
[[ "$partial_state" == $'YES\t0' ]]
echo 'PASS missing Portal3 prerequisite leaves ALTER committed and capture table absent; stop/reconcile, do not rerun whole file'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e "DROP DATABASE $PARTIAL_DB"
