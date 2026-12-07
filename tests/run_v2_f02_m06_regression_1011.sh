#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)
name="checador-f01-env-$$"
cleanup() {
  local rc=$?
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
podman exec "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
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
  podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < "$migration" >/dev/null
done

for migration in migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql; do
  podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < "$migration" >/dev/null
done
for migration in migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql migraciones/v2/2026_12_07_000002_grant_m11_incidence_authorization_rules_direction.sql; do
  podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < "$migration" >/dev/null
done
podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < migraciones/v2/2026_12_05_000001_link_j1_level2_evaluation.sql
podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql
sed 's/`bd_admongas_v2_preprod`/`checador_batch_isolated_v1`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1
podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < migraciones/v2/2026_12_07_000003_grant_rest_day_exception_direction.sql
podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < migraciones/v2/2026_12_07_000003_grant_rest_day_exception_direction.sql
acl_result=$(podman exec "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 -N -B -e "SELECT COUNT(*),MAX(granted),MAX(active),MAX(source_task) FROM op_rh_v2_permission_grants WHERE permission_key='checador.programacion.excepcion_descanso.editar' AND principal_type='POSITION' AND principal_id=13; SELECT COUNT(*) FROM op_rh_v2_permission_grants WHERE permission_key='checador.programacion.excepcion_descanso.editar' AND NOT (principal_type='POSITION' AND principal_id=13)")
[[ "$acl_result" == $'1\t1\t1\tCHECADOR_V2_REST_DAY_EXCEPTION_AUTHORITY_V1\n0' ]]
podman exec -i "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 < migraciones/v2/2026_12_07_000003_rollback_rest_day_exception_direction.sql
[[ "$(podman exec "$name" mariadb --protocol=socket --socket="$root/mysql.sock" -uroot checador_batch_isolated_v1 -N -B -e "SELECT COUNT(*) FROM op_rh_v2_permission_grants WHERE permission_key='checador.programacion.excepcion_descanso.editar'")" == 0 ]]
echo 'P09_REST_EXCEPTION_ACL_MIGRATION: idempotent seed, Direction-only scope, scoped rollback PASS'
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$root/mysql.sock" DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1 CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0
gcc -shared -fPIC -O2 -o "$root/checador_m11_test_clock.so" tests/fixtures/checador_m11_test_clock.c -ldl
export CHECADOR_TEST_CLOCK_LIB="$root/checador_m11_test_clock.so"
php -d mysqli.default_socket="$root/mysql.sock" tests/v2_m11_lateness_batch_mariadb_tests.php
php -d mysqli.default_socket="$root/mysql.sock" tests/v2_journey_batch_day_off_mariadb_tests.php
