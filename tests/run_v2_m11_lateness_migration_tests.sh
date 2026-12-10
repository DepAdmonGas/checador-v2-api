#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
TROOT=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
server=''
cleanup() { local rc=$?; if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; fi; if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi; if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES; fi; return "$rc"; }
trap cleanup EXIT
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" & server=$!
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT @@datadir,@@socket,@@port,@@skip_networking,@@pid_file')
expected=$(printf '%s/data/\t%s/mysql.sock\t0\t1\t%s/mariadb.pid' "$TROOT" "$TROOT" "$TROOT")
[[ "$identity" == "$expected" ]]
pid=$(cat "$TROOT/mariadb.pid"); cmdline=$(tr '\0' ' ' < "/proc/$pid/cmdline")
[[ "$cmdline" == *"--datadir=$TROOT/data"* && "$cmdline" == *"--socket=$TROOT/mysql.sock"* && "$cmdline" == *'--skip-networking'* && "$cmdline" == *'--port=0'* ]]
echo 'ISOLATION=PASS network=disabled port=0'
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE m11_synthetic'
for migration in migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql; do mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" m11_synthetic < "$migration"; done
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" m11_synthetic <<'SQL'
INSERT INTO op_rh_v2_jornadas_programadas (id,id_personal,id_estacion,fecha_jornada_local,scheduled_start_utc) VALUES (1,1,1,'2026-11-01','2026-11-01 06:00:00');
INSERT INTO op_rh_v2_pareos_jornada (id,id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo) VALUES (1,1,1,1,'2026-11-01','EXACT_PAIR');
INSERT INTO op_rh_v2_calculos_jornada (id,id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_calculo,fingerprint_ejecucion) VALUES (1,1,1,1,1,'2026-11-01','CALCULATED',REPEAT('a',64));
INSERT INTO op_rh_v2_evaluaciones_administrativas (id,id_jornada_programada,id_calculo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_evaluacion,fingerprint_ejecucion) VALUES (1,1,1,1,1,'2026-11-01','NORMAL_COMPLETED',REPEAT('b',64));
SQL
before=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e 'SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id=1')
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" m11_synthetic < migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" m11_synthetic < migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" m11_synthetic < migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql
after=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e 'SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id=1')
[[ "$after" == "$(printf '%s\tNULL\tNULL\tNULL\tNULL\tNULL\tNULL\tNULL' "$before")" ]]
echo HISTORICAL_ROW_AND_NULL_COLUMNS=PASS
columns=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_evaluaciones_administrativas' AND COLUMN_NAME IN ('estado_retardo_automatico','id_politica_m11','tolerancia_retardo_segundos','id_calculo_segmento_entrada','id_marcacion_entrada','estado_entrada_temporal','umbral_posible_falta_segundos') AND IS_NULLABLE='YES'")
fks=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_eval_retardo_politica','fk_eval_retardo_segmento','fk_eval_retardo_marcacion')")
policy_column=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_attendance_policy_versions' AND COLUMN_NAME='possible_absence_threshold_minutes' AND IS_NULLABLE='YES'")
check_constraint=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B m11_synthetic -e "SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='chk_m11_possible_absence_after_tolerance'")
[[ "$columns" == 7 && "$fks" == 3 && "$policy_column" == 1 && "$check_constraint" == 1 ]]
echo "MIGRATION_COLUMNS=$columns FOREIGN_KEYS=$fks VERSION=$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -e 'SELECT VERSION()')"
M11_TEST_SOCKET="$TROOT/mysql.sock" php tests/v2_m11_lateness_classifier_mariadb_tests.php
