#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."

TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
SERVER_A_PID=''
SERVER_B_PID=''
cleanup() {
  for pid in "$SERVER_A_PID" "$SERVER_B_PID"; do
    if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
  done
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then
    rm -rf -- "$TROOT"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  else
    echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"
  fi
}
trap cleanup EXIT INT TERM

for command_name in php mariadb-install-db mariadbd mariadb mariadb-admin curl; do
  command -v "$command_name" >/dev/null 2>&1 || { echo "BLOCKED: missing required command $command_name"; exit 2; }
done
[[ "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ ]]
[[ "$(stat -c %u "$TROOT")" == "$(id -u)" && "$(realpath "$TROOT")" == "$TROOT" ]]

TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@pid_file')"
expected="$(printf 'NULL\t%s/data/\t%s/mysql.sock\t0\t%s/mariadb.pid' "$TROOT" "$TROOT" "$TROOT")"
[[ "$identity" == "$expected" ]]
db_pid="$(cat "$TROOT/mariadb.pid")"
cmdline="$(tr '\0' ' ' < "/proc/$db_pid/cmdline")"
[[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
echo 'ISOLATION_VERIFIED: private disposable MariaDB, Unix socket, no network, port 0'

mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_tempaccess_binding CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
for migration in \
  migraciones/bootstrap/preprod_baseline_legacy_schema.sql \
  tests/fixtures/t09_personal_no_colaborador.sql \
  migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
  migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql \
  migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql \
  migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql \
  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql; do
  mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_binding < "$migration" >/dev/null
done

# Seed pre-migration authorizations so the ALTER proves existing values are
# preserved and all prior rows default conservatively to LEGACY_REVIEW.
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_binding <<'SQL'
INSERT INTO op_rh_v2_solicitudes_acceso_temporal
  (id,request_uuid,successful_validation_uuid,id_dispositivo,id_estacion,
   referencia_externa_personal,id_personal_resuelto,reason,status,
   requested_at_utc,request_expires_at_utc,used_at_utc)
VALUES
  (9901,'LEGACY-PENDING-REQUEST',NULL,9901,9901,'legacy-pending',9901,
   'FIXTURE','PENDING','2026-11-01 00:00:00','2026-11-01 00:30:00',NULL),
  (9902,'LEGACY-AUTHORIZED-REQUEST',NULL,9902,9902,'legacy-authorized',9902,
   'FIXTURE','AUTHORIZED','2026-11-01 00:00:00','2026-11-01 00:30:00',NULL),
  (9903,'LEGACY-USED-REQUEST','LEGACY-USED-VALIDATION',9903,9903,'legacy-used',9903,
   'FIXTURE','USED','2026-11-01 00:00:00','2026-11-01 00:30:00','2026-11-01 00:01:00');
SQL
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_binding \
  < migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql >/dev/null
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_binding \
  < migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql >/dev/null

# A fresh installation is also the base table followed by the additive change.
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" \
  -e 'CREATE DATABASE checador_tempaccess_clean CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_clean \
  < migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql >/dev/null
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_tempaccess_clean \
  < migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql >/dev/null

# The legacy regression runner is intentionally destructive. Give it a second
# schema with the exact test-guard name, on this disposable server only.
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE bd_admongas_v2_test_20261002 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" bd_admongas_v2_test_20261002 < migraciones/bootstrap/preprod_baseline_legacy_schema.sql >/dev/null
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" bd_admongas_v2_test_20261002 < tests/fixtures/t09_personal_no_colaborador.sql >/dev/null

export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_tempaccess_binding
export APP_ENV=testing CHECADOR_DEPLOYMENT_PROFILE=testing
export RAW_PUNCH_INTEGRITY_MANDATORY=true RAW_PUNCH_ACTIVE_KEY_ID=temp-binding-test-key
export RAW_PUNCH_KEY_RING='{"temp-binding-test-key":"synthetic-temporary-access-binding-integrity-secret"}'
export CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID=temp-binding-attempt-key
export CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING="$(php -r 'echo json_encode(["temp-binding-attempt-key"=>base64_encode(str_repeat("A",32))], JSON_THROW_ON_ERROR);')"
export TAMB_TEST_SOCKET="$TROOT/mysql.sock"
export TAMB_TEST_URL_A='http://127.0.0.1:18095/api/v2/punch-events'
export TAMB_TEST_URL_B='http://127.0.0.1:18096/api/v2/punch-events'
export TAMB_VALIDATE_URL='http://127.0.0.1:18095/api/v2/temporary-access/validate'
export TAMB_REQUEST_URL='http://127.0.0.1:18095/api/v2/temporary-access/requests'
php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18095 -t "$PWD" "$PWD/index.php" >"$TROOT/http-a.log" 2>&1 & SERVER_A_PID=$!
php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18096 -t "$PWD" "$PWD/index.php" >"$TROOT/http-b.log" 2>&1 & SERVER_B_PID=$!
ready=false
for _ in {1..50}; do
  status="$(curl --silent --output /dev/null --write-out '%{http_code}' --request POST --header 'Content-Type: application/json' --data '{}' "$TAMB_TEST_URL_A" || true)"
  if [[ "$status" == 401 ]]; then ready=true; break; fi
  sleep .1
done
[[ "$ready" == true ]]
echo 'LOOPBACK_HTTP_VERIFIED=YES'
php tests/v2_temporary_access_punch_binding_mariadb_tests.php
export DB_NAME=bd_admongas_v2_test_20261002
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock"
php tests/run_v2_temporary_access_tests.php
php tests/run_v2_tests.php
