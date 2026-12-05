#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-f01-env-XXXXXXXX)
name="checador-f01-env-$$"
cleanup() {
  local rc=$?
  if (( rc != 0 )); then podman logs --tail 30 "$name" 2>&1 || true; fi
  podman rm -f "$name" >/dev/null 2>&1 || true
  if [[ "$root" =~ ^/tmp/checador-f01-env-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" && "$(stat -c %u "$root")" == "$(id -u)" ]]; then
    rm -rf -- "$root"
    echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'
  fi
}
trap cleanup EXIT
mkdir -m 700 "$root/socket"
podman run -d --name "$name" --network none --userns keep-id:uid=999,gid=999 --user 999:999 \
  -v "$root/socket:/fixture:rw,z" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes \
  docker.io/library/mariadb:10.11.19 --skip-networking --port=0 --socket=/fixture/mysql.sock >/dev/null
ready=false
for _ in {1..150}; do
  if [[ "$(podman logs "$name" 2>&1)" == *'MariaDB init process done'* ]] && podman exec "$name" mariadb-admin --protocol=socket --socket=/fixture/mysql.sock -uroot ping >/dev/null 2>&1; then ready=true; break; fi
  sleep .2
done
[[ "$ready" == true ]]
identity=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -N -B -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@skip_networking')
IFS=$'\t' read -r version database datadir socket port skip_networking <<<"$identity"
[[ "$version" == 10.11.19-MariaDB-* && "$database" == NULL && "$datadir" == /var/lib/mysql/ && "$socket" == /fixture/mysql.sock && "$port" == 0 && "$skip_networking" == 1 ]]
[[ "$(podman inspect --format '{{.HostConfig.NetworkMode}}' "$name")" == none ]]
processes=$(podman top "$name" args)
[[ "$processes" == *'mariadbd'* && "$processes" == *'--skip-networking'* && "$processes" == *'--port=0'* && "$processes" == *'--socket=/fixture/mysql.sock'* ]]
[[ "$(stat -c '%a:%u' "$root/socket")" == "700:$(id -u)" ]]
echo "ISOLATION_VERIFIED=$identity"
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e 'CREATE DATABASE f02_schema_fixture'
for migration in migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql; do
 podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture < "$migration"
done
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture -e 'CREATE TABLE op_rh_v2_jornadas_programadas (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB; INSERT INTO op_rh_v2_jornadas_programadas VALUES (1);'
podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture < migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture -e "INSERT INTO op_rh_v2_pareos_jornada (id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo) VALUES (1,1,1,'2026-01-01','EXACT_PAIR')"
podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture < migraciones/v2/2026_12_05_000001_link_j1_level2_evaluation.sql
result=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture -N -B -e "SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_level2_window_evaluation IS NULL), (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_pareo_level2_evaluation'), (SELECT COUNT(*) FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_pareos_jornada' AND COLUMN_NAME='id_level2_window_evaluation')")
[[ "$result" == $'1\t1\t1' ]]
if podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f02_schema_fixture -e "INSERT INTO op_rh_v2_pareos_jornada (id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,estado_pareo,id_level2_window_evaluation) VALUES (1,1,1,'2026-01-01',2,'EXACT_PAIR',99999)" >/dev/null 2>&1; then
  echo 'FAIL invalid foreign key accepted'; exit 1
fi
echo 'SCHEMA_MIGRATION_TESTS: historical NULL, index, foreign key rejection PASS'
