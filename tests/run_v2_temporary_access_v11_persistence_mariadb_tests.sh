#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-v11-persistence-XXXXXXXX)
name="checador-v11-persistence-$BASHPID"
cleanup() { status=$?; if (( status != 0 )); then podman logs --tail 30 "$name" 2>&1 || true; fi; podman rm -f "$name" >/dev/null 2>&1 || true; if [[ "$root" =~ ^/tmp/checador-v11-persistence-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" ]]; then rm -rf -- "$root"; echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'; fi; }
trap cleanup EXIT
mkdir -m 777 "$root/socket"
podman run -d --name "$name" --network none -v "$root/socket:/fixture:Z" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes mariadb:10.11 --skip-networking --port=0 --socket=/fixture/mysql.sock >/dev/null
ready=false
for _ in {1..150}; do logs=$(podman logs "$name" 2>&1); if [[ "$logs" == *'init process done'* ]]; then ready=true; break; fi; sleep .2; done
[[ "$ready" == true ]]
podman exec "$name" mariadb-admin --protocol=socket --socket=/fixture/mysql.sock -uroot ping >/dev/null
identity=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -N -e 'SELECT VERSION(),@@socket,@@port,@@skip_networking')
[[ "$identity" == $'10.11.19-MariaDB-ubu2204\t/fixture/mysql.sock\t0\t1' ]] || { echo "ISOLATION_IDENTITY_REJECTED=$identity"; exit 1; }
echo "ISOLATION_VERIFIED=$identity"
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e 'CREATE DATABASE fixture_v11_clean; CREATE DATABASE fixture_v11_upgrade;'
for db in fixture_v11_clean fixture_v11_upgrade; do
 for migration in migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql; do
  podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot "$db" < "$migration"
 done
 if [[ "$db" == fixture_v11_upgrade ]]; then
  podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot "$db" -e "INSERT INTO op_rh_v2_solicitudes_acceso_temporal(request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,punch_binding_state,linked_punch_event_uuid) VALUES ('historic_pending',1,1,'r1',1,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP(),'PENDING',NULL),('historic_linked',1,1,'r1',1,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP(),'LINKED','event-original');"
 fi
 podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot "$db" < migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql
 index_count=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot "$db" -N -e "SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME IN ('uq_ta_alert_uuid_device','uq_ta_alert_attempt_group','uq_ta_alert_request','uq_ta_device_pin_lookup','uq_ta_pin_attempt','ix_rate_window')")
 [[ "$index_count" == 6 ]] || { echo "FAIL $db contract indexes: $index_count"; exit 1; }
 echo "PASS $db migration and six indexes"
 podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot "$db" -e 'CREATE TABLE op_rh_v2_dispositivos (id INT PRIMARY KEY,id_estacion INT NOT NULL,estado INT NOT NULL) ENGINE=InnoDB; INSERT INTO op_rh_v2_dispositivos VALUES (1,1,1),(2,1,1);'
done
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e "CREATE USER 'fixture_runtime'@'localhost' IDENTIFIED BY 'fixture-only'; GRANT SELECT, UPDATE ON fixture_v11_upgrade.op_rh_v2_dispositivos TO 'fixture_runtime'@'localhost'; GRANT SELECT, INSERT, UPDATE ON fixture_v11_upgrade.op_rh_v2_temporary_access_biometric_alerts TO 'fixture_runtime'@'localhost'; GRANT SELECT ON fixture_v11_upgrade.op_rh_v2_solicitudes_acceso_temporal TO 'fixture_runtime'@'localhost';"
V11_FIXTURE_SOCKET="$root/socket/mysql.sock" php tests/v2_temporary_access_v11_persistence_mariadb_tests.php
