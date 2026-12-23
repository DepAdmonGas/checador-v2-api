#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

API_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORTAL3_ROOT="${PORTAL3_ROOT:-$(cd "$API_ROOT/../Portal3" && pwd)}"
WORK="$(mktemp -d /tmp/remote-capture-e2e-XXXXXXXX)"
chmod 700 "$WORK"
SOCKET="$WORK/mariadb.sock"
SERVER_PID=""
SUCCESS=0
DB_NAME="portal_capture_e2e"
DB_USER="portal_capture_e2e"
DB_PASS="$(openssl rand -hex 32)"
DB_PORT="$(python3 - <<'PY'
import socket
s=socket.socket(); s.bind(('127.0.0.1',0)); print(s.getsockname()[1]); s.close()
PY
)"

cleanup() {
  local status=$?
  if [[ -n "$SERVER_PID" ]]; then
    kill "$SERVER_PID" >/dev/null 2>&1 || true
    wait "$SERVER_PID" >/dev/null 2>&1 || true
  fi
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/remote-capture-e2e-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$(id -u)" ]]; then
    rm -rf -- "$WORK"
  else
    chmod 700 "$WORK" 2>/dev/null || true
    find "$WORK" -type f -exec chmod 600 {} + 2>/dev/null || true
    printf 'ISOLATED_DIAGNOSTICS=%s\n' "$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM

for cmd in mariadb-install-db mariadbd mariadb mariadb-admin php openssl python3; do
  command -v "$cmd" >/dev/null || { printf 'BLOCKED_MISSING_COMMAND=%s\n' "$cmd" >&2; exit 2; }
done
[[ -f "$PORTAL3_ROOT/vendor/autoload.php" && -f "$PORTAL3_ROOT/tests/fixtures/remote_final07_integrated_extension.sql" ]] || {
  echo 'BLOCKED_PORTAL3_FIXTURES_OR_DEPENDENCIES=missing' >&2; exit 2;
}
php -m | rg -qi '^mysqli$' || { echo 'BLOCKED_PHP_EXTENSION=mysqli' >&2; exit 2; }
php -m | rg -qi '^pdo_mysql$' || { echo 'BLOCKED_PHP_EXTENSION=pdo_mysql' >&2; exit 2; }

mariadb-install-db --no-defaults --auth-root-authentication-method=normal --skip-test-db \
  --tmpdir="$WORK" --datadir="$WORK/data" --user="$(id -un)" >"$WORK/install.log" 2>&1 || {
    echo 'ISOLATED_MARIADB_INITIALIZATION=failed' >&2; exit 3;
  }
mariadbd --no-defaults --user="$(id -un)" --tmpdir="$WORK" --datadir="$WORK/data" \
  --socket="$SOCKET" --pid-file="$WORK/server.pid" --bind-address=127.0.0.1 --port="$DB_PORT" \
  --log-error="$WORK/server.log" --innodb-buffer-pool-size=64M --max-connections=30 &
SERVER_PID=$!
ready=0
for _ in $(seq 1 120); do
  if mariadb-admin --no-defaults --protocol=socket --socket="$SOCKET" -uroot --skip-password ping >/dev/null 2>&1; then ready=1; break; fi
  sleep 0.2
done
[[ "$ready" == 1 ]] || { echo 'ISOLATED_MARIADB_READY=failed' >&2; exit 4; }

db_root() { mariadb --no-defaults --protocol=socket --socket="$SOCKET" -uroot --skip-password "$@"; }
db_root -e "CREATE DATABASE ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON ${DB_NAME}.* TO '${DB_USER}'@'127.0.0.1'; FLUSH PRIVILEGES;"
import_sql() { db_root "$DB_NAME" < "$1"; }

import_sql "$PORTAL3_ROOT/tests/fixtures/remote_simplify05_schedule_base_schema.sql"
import_sql "$PORTAL3_ROOT/tests/fixtures/remote_final07_integrated_extension.sql"
import_sql "$PORTAL3_ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
import_sql "$PORTAL3_ROOT/database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql"
import_sql "$API_ROOT/migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql"
import_sql "$API_ROOT/migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql"
import_sql "$API_ROOT/migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql"
import_sql "$API_ROOT/migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql"
import_sql "$API_ROOT/migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql"
db_root "$DB_NAME" -e "ALTER TABLE op_rh_v2_jornadas_programadas
  ADD COLUMN IF NOT EXISTS id_asignacion_origen BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS id_plantilla_origen INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS tipo_jornada ENUM('SCHEDULED','DAY_OFF','UNSCHEDULED') NOT NULL DEFAULT 'SCHEDULED',
  ADD COLUMN IF NOT EXISTS scheduled_start_utc DATETIME NULL,
  ADD COLUMN IF NOT EXISTS scheduled_end_utc DATETIME NULL,
  ADD COLUMN IF NOT EXISTS timezone_local VARCHAR(64) NOT NULL DEFAULT 'America/Mexico_City',
  ADD COLUMN IF NOT EXISTS payload_segmentos_json JSON NULL,
  ADD COLUMN IF NOT EXISTS creado_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN IF NOT EXISTS actualizado_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;"
import_sql "$API_ROOT/migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql"
import_sql "$API_ROOT/migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql"
import_sql "$API_ROOT/migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql"
import_sql "$API_ROOT/docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql"
import_sql "$API_ROOT/migraciones/v2/2026_12_05_000001_link_j1_level2_evaluation.sql"
import_sql "$API_ROOT/migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql"
import_sql "$API_ROOT/migraciones/v2/2026_12_22_000001_create_remote_source_completeness.sql"
import_sql "$API_ROOT/migraciones/v2/2026_12_22_000002_add_remote_source_policy_revocation_state.sql"

export PORTAL3_ROOT API_ROOT DB_NAME DB_USER DB_PASS DB_PORT ISOLATED_WORK="$WORK"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE="$DB_NAME" DB_USERNAME="$DB_USER" DB_PASSWORD="$DB_PASS"
export APP_ENV=testing CHECADOR_ADVANCED_DEMO_ENABLED=0
if ! php "$API_ROOT/tests/v2_remote_capture_e2e_isolated.php"; then
  echo 'PORTAL_API_E2E=FAIL' >&2
  exit 5
fi

if ! db_root "$DB_NAME" < "$API_ROOT/migraciones/v2/2026_12_22_000001_remote_source_completeness_rollback.sql"; then
  echo 'REMOTE19_ROLLBACK=FAIL' >&2
  exit 6
fi
remaining=$(db_root "$DB_NAME" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name IN ('op_rh_v2_source_completeness_evaluations','op_rh_v2_attendance_source_policy_versions')")
residual_columns=$(db_root "$DB_NAME" -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND ((table_name='op_rh_v2_pareos_jornada' AND column_name IN ('source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','applicable_sources_json')) OR (table_name='op_rh_v2_calculos_jornada' AND column_name IN ('source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','estado_finalidad'))) ")
residual_triggers=$(db_root "$DB_NAME" -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='${DB_NAME}' AND trigger_name LIKE 'trg_source_%'")
if [[ "$remaining" != 0 || "$residual_columns" != 0 || "$residual_triggers" != 0 ]]; then
  echo 'REMOTE19_ROLLBACK=FAIL residual_schema_objects' >&2
  exit 6
fi
echo 'REMOTE19_ROLLBACK=PASS isolated schema returned to pre-migration shape'

SUCCESS=1
echo 'PORTAL_API_E2E=PASS'
