#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OWNER_UID="$(id -u)"
DB_OS_USER="$(id -un)"
WORK="$(mktemp -d /tmp/portal-capture-schema-XXXXXXXX)"
chmod 700 "$WORK"
SOCKET="$WORK/mariadb.sock"
SERVER_PID=""
SUCCESS=0
cleanup() {
  local status=$?
  if [[ -n "$SERVER_PID" ]]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/portal-capture-schema-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    printf 'ISOLATED_DIAGNOSTICS=%s\n' "$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM

for command in mariadb-install-db mariadbd mariadb mariadb-admin; do
  command -v "$command" >/dev/null || { echo "MISSING_COMMAND=$command" >&2; exit 2; }
done
version="$(mariadbd --version)"
[[ "$version" == *MariaDB* ]] || { echo 'NOT_MARIADB=1' >&2; exit 3; }
printf 'ISOLATED_SERVER_VERSION=%s\n' "$version"

mariadb-install-db --no-defaults --auth-root-authentication-method=normal --skip-test-db \
  --tmpdir="$WORK" --datadir="$WORK/data" --user="$DB_OS_USER" >"$WORK/install.log" 2>&1 || {
  cat "$WORK/install.log" >&2; exit 4;
}
mariadbd --no-defaults --user="$DB_OS_USER" --tmpdir="$WORK" --datadir="$WORK/data" \
  --socket="$SOCKET" --pid-file="$WORK/server.pid" --skip-networking \
  --log-error="$WORK/server.log" --innodb-buffer-pool-size=64M --max-connections=20 &
SERVER_PID=$!
ready=0
for _ in $(seq 1 150); do
  if mariadb-admin --no-defaults --protocol=socket --socket="$SOCKET" -uroot --skip-password ping >/dev/null 2>&1; then
    ready=1; break
  fi
  sleep 0.1
done
if [[ "$ready" != 1 ]]; then cat "$WORK/server.log" >&2; exit 5; fi

db() { mariadb --no-defaults --protocol=socket --socket="$SOCKET" -uroot --skip-password -D portal_capture_test "$@"; }

mariadb --no-defaults --protocol=socket --socket="$SOCKET" -uroot --skip-password <<'SQL'
CREATE DATABASE portal_capture_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE portal_capture_test;
CREATE TABLE tb_usuarios (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_personal (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_localidades (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_portal_worker_identity (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO tb_usuarios VALUES (1),(2);
INSERT INTO op_rh_personal VALUES (10);
INSERT INTO op_rh_localidades VALUES (3);
INSERT INTO op_rh_v2_portal_worker_identity VALUES (20);
SQL

db < "$ROOT/migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql"
db < "$ROOT/migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql"
db -e "INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal) VALUES ('fixture-biometric',7,3,'EMP-X',10,'raw-ts','America/Mexico_City','America/Mexico_City',0,'2026-12-18 10:00:00','2026-12-18 10:00:01','BIOMETRIC',NULL,1,'RECEIVED',NULL,NULL,'v1','fixture-key','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')"

if ! db < "$ROOT/migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql" >"$WORK/migration.log" 2>&1; then
  cat "$WORK/migration.log" >&2
  cat "$WORK/server.log" >&2
  exit 6
fi
[[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_portal_capture_%'")" == 5 ]]
[[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_portal_capture_%'")" == 8 ]]
[[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='FOREIGN KEY'")" == 10 ]]
[[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='CHECK'")" == 9 ]]
[[ "$(db -N -B -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME IN ('id_dispositivo','referencia_externa_personal','source_timestamp_raw') AND IS_NULLABLE='YES'")" == 3 ]]
[[ "$(db -N -B -e "SELECT CONCAT(event_uuid,'|',id_dispositivo,'|',referencia_externa_personal,'|',source_timestamp_raw,'|',integrity_seal) FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='fixture-biometric'")" == 'fixture-biometric|7|EMP-X|raw-ts|aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ]]

db -e "INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES ('550e8400-e29b-41d4-a716-446655440000',1,10,20,30,3,'CHALLENGE_REQUIRED',REPEAT('a',64),REPEAT('b',64),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))"
operation_id="$(db -N -B -e "SELECT id FROM op_rh_v2_portal_capture_operations WHERE operation_uuid='550e8400-e29b-41d4-a716-446655440000'")"
if db -e "UPDATE op_rh_v2_portal_capture_operations SET id_usuario=2 WHERE id=$operation_id" >"$WORK/immutable.log" 2>&1; then
  echo 'IMMUTABLE_OPERATION_UPDATE_WAS_ACCEPTED=1' >&2; exit 7
fi
if db -e "DELETE FROM op_rh_v2_portal_capture_operations WHERE id=$operation_id" >"$WORK/delete.log" 2>&1; then
  echo 'IMMUTABLE_OPERATION_DELETE_WAS_ACCEPTED=1' >&2; exit 8
fi

printf 'CAPTURE_TABLES=5 PASS\nCAPTURE_TRIGGERS=8 PASS\nFOREIGN_KEYS=10 PASS\nCHECKS=9 PASS\nRAW_NULLABLE_SOURCE_FIELDS=3 PASS\nBIOMETRIC_FIXTURE_PRESERVED=PASS\nCAPTURE_OPERATION_IMMUTABILITY=PASS\nSCHEMA_MIGRATION_ISOLATED=PASS\n'
SUCCESS=1
