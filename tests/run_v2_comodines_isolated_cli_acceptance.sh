#!/usr/bin/env bash
set -Eeuo pipefail
if [[ "${1:-}" != '--child' ]]; then
  cd "$(dirname "$0")/.."
  root="$(mktemp -d /tmp/checador-namespace-XXXXXXXX)"
  trap 'rm -rf -- "$root"' EXIT
  mkdir -m 700 "$root/code"
  tar --exclude=.git --exclude=.codex --exclude=.agents -cf - . | tar -xf - -C "$root/code"
  gcc -shared -fPIC -O2 -o "$root/code/tests/fixtures/checador_m11_test_clock.so" "$root/code/tests/fixtures/checador_m11_test_clock.c" -ldl
  bwrap --unshare-user --unshare-pid --unshare-net --unshare-uts --hostname checador-fixture --die-with-parent --clearenv --setenv PATH /usr/bin:/usr/sbin --setenv TMPDIR /tmp --ro-bind /usr /usr --ro-bind "$root/code" /app --symlink usr/bin /bin --symlink usr/lib64 /lib64 --symlink usr/lib /lib --proc /proc --dev /dev --tmpfs /tmp --tmpfs /etc --chdir /app -- /bin/bash /app/tests/run_v2_comodines_isolated_cli_acceptance.sh --child
  echo ISOLATED_ENVIRONMENT_REMOVED=YES
  exit 0
fi
[[ "$(hostname)" == checador-fixture && ! -e /home && ! -e /run/mysqld/mysqld.sock && -z "$(ls -A /tmp)" ]]
printf '127.0.0.1 localhost checador-fixture\n' > /etc/hosts
mkdir -m 700 /tmp/db /tmp/work
mariadb-install-db --no-defaults --datadir=/tmp/db --auth-root-authentication-method=normal --skip-test-db >/tmp/work/install.log 2>&1
mariadbd --no-defaults --datadir=/tmp/db --tmpdir=/tmp/work --socket=/tmp/mysql.sock --pid-file=/tmp/server.pid --skip-networking --port=0 --log-error=/tmp/work/server.log &
server_pid=$!
trap 'mariadb-admin --no-defaults -uroot --socket=/tmp/mysql.sock shutdown >/dev/null 2>&1 || true; wait "$server_pid" 2>/dev/null || true' EXIT
for i in {1..100}; do [[ -S /tmp/mysql.sock ]] && break; sleep .1; done
[[ -S /tmp/mysql.sock && "$(cat /tmp/server.pid)" == "$server_pid" && "$(stat -c %u /tmp/mysql.sock)" == "$(id -u)" && "$(stat -c %a /tmp/db)" == 700 ]]
cmdline="$(tr '\0' ' ' < "/proc/$server_pid/cmdline")"
case "$cmdline" in *--datadir=/tmp/db*--socket=/tmp/mysql.sock*--skip-networking*--port=0*) ;; *) exit 40;; esac
[[ -z "$(find /tmp -type s ! -path /tmp/mysql.sock -print)" ]]
identity="$(mariadb --no-defaults -uroot --socket=/tmp/mysql.sock -N -e 'SELECT @@hostname,@@datadir,@@socket,@@port,@@skip_networking')"
[[ "$identity" == $'checador-fixture\t/tmp/db/\t/tmp/mysql.sock\t0\t1' ]]
printf 'ISOLATION_PREFLIGHT=PASS host=checador-fixture pid=%s socket=/tmp/mysql.sock datadir=/tmp/db network=disabled port=0 home=absent host_socket=absent\n' "$server_pid"
mariadb --no-defaults -uroot --socket=/tmp/mysql.sock -e 'CREATE DATABASE bd_admongas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
files=(migraciones/bootstrap/preprod_baseline_legacy_schema.sql tests/fixtures/op_rh_personal_localidad_version.sql migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql migraciones/v2/2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql migraciones/v2/2026_11_02_000002_allow_explicit_day_off_assignments.sql docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql)
for f in "${files[@]}"; do mariadb --no-defaults -uroot --socket=/tmp/mysql.sock bd_admongas < "$f" >/dev/null; done
for f in migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql; do mariadb --no-defaults -uroot --socket=/tmp/mysql.sock bd_admongas < "$f" >/dev/null; done
sed 's/`bd_admongas_v2_preprod`/`bd_admongas`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | mariadb --no-defaults -uroot --socket=/tmp/mysql.sock bd_admongas
sed -n '/^CREATE TABLE op_rh_v2_worker_workplace_coverage_versions/,/^-- ============================= POSTFLIGHT/p' docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_PROPOSAL_2026-11-09.sql | mariadb --no-defaults -uroot --socket=/tmp/mysql.sock bd_admongas
mariadb --no-defaults -uroot --socket=/tmp/mysql.sock bd_admongas -e "ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL; ALTER TABLE op_rh_v2_permission_grants MODIFY principal_type ENUM('POSITION','USER','SERVICE') NOT NULL, ADD valid_from_utc DATETIME(6) NULL, ADD valid_until_utc DATETIME(6) NULL"
password="$(openssl rand -hex 24)"
mariadb --no-defaults -uroot --socket=/tmp/mysql.sock -e "CREATE USER f05_cli@localhost IDENTIFIED BY '$password'; GRANT SELECT,INSERT,UPDATE ON bd_admongas.* TO f05_cli@localhost"
export DB_HOST=localhost DB_PORT=3306 DB_USER=f05_cli DB_PASS="$password" DB_NAME=bd_admongas CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=1 CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1
PHP=(php -n -d extension=mysqlnd -d extension=mysqli -d extension=posix -d mysqli.default_socket=/tmp/mysql.sock)
"${PHP[@]}" tests/v2_comodines_isolated_cli_acceptance.php
