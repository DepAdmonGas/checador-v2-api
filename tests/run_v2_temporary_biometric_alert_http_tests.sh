#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
root=$(mktemp -d /tmp/checador-v11-persistence-XXXXXXXX)
name="checador-v11-persistence-$BASHPID"
cleanup() { status=$?; for p in ${HTTP_PIDS:-}; do kill "$p" 2>/dev/null || true; wait "$p" 2>/dev/null || true; done; if (( status != 0 )); then podman logs --tail 30 "$name" 2>&1 || true; fi; podman rm -f "$name" >/dev/null 2>&1 || true; if [[ "$root" =~ ^/tmp/checador-v11-persistence-[A-Za-z0-9]+$ && "$(realpath "$root")" == "$root" ]]; then rm -rf -- "$root"; echo 'ISOLATED_ENVIRONMENT_REMOVED=YES'; fi; }
trap cleanup EXIT
mkdir -m 777 "$root/socket"
podman run -d --name "$name" --network none -v "$root/socket:/fixture:Z" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes mariadb:10.11 --skip-networking --port=0 --socket=/fixture/mysql.sock >/dev/null
ready=false
for _ in {1..150}; do logs=$(podman logs "$name" 2>&1); if [[ "$logs" == *'init process done'* ]]; then ready=true; break; fi; sleep .2; done
[[ "$ready" == true ]]
ready=false
for _ in {1..100}; do if podman exec "$name" mariadb-admin --protocol=socket --socket=/fixture/mysql.sock -uroot ping >/dev/null 2>&1; then ready=true; break; fi; sleep .1; done
[[ "$ready" == true ]]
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
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e "CREATE USER 'fixture_runtime'@'localhost' IDENTIFIED BY 'fixture-only'; GRANT SELECT ON fixture_v11_upgrade.op_rh_v2_dispositivos TO 'fixture_runtime'@'localhost'; GRANT SELECT, INSERT, UPDATE ON fixture_v11_upgrade.op_rh_v2_temporary_access_biometric_alerts TO 'fixture_runtime'@'localhost'; "

podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade -e "ALTER TABLE op_rh_v2_dispositivos ADD uuid_dispositivo VARCHAR(64), ADD nombre VARCHAR(100), ADD timezone VARCHAR(50); UPDATE op_rh_v2_dispositivos SET uuid_dispositivo=CONCAT('fixture-',id), nombre='fixture', timezone='UTC'; UPDATE op_rh_v2_dispositivos SET id_estacion=2 WHERE id=2; CREATE TABLE op_rh_v2_dispositivo_credenciales (id INT PRIMARY KEY,id_dispositivo INT NOT NULL,credential_key VARCHAR(64) NOT NULL,secret_hash VARCHAR(255) NOT NULL,valido_desde DATETIME NOT NULL,valido_hasta DATETIME NULL,estado VARCHAR(20) NOT NULL,revocado_at DATETIME NULL) ENGINE=InnoDB; GRANT SELECT ON fixture_v11_upgrade.op_rh_v2_dispositivo_credenciales TO 'fixture_runtime'@'localhost'; GRANT SELECT, INSERT ON fixture_v11_upgrade.op_rh_v2_temporary_access_device_rate_events TO 'fixture_runtime'@'localhost';"
hash=$(php -r 'echo password_hash("synthetic-device-secret", PASSWORD_BCRYPT);')
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade -e "INSERT INTO op_rh_v2_dispositivo_credenciales VALUES (1,1,'fixture-key','$hash','2020-01-01',NULL,'ACTIVE',NULL);"
podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade <<'SQL'
CREATE TABLE tb_usuarios(id INT PRIMARY KEY,usuario VARCHAR(64),id_gas INT,id_puesto INT,estatus INT);
CREATE TABLE tb_estaciones(id INT PRIMARY KEY,numlista INT,estatus INT);
CREATE TABLE op_rh_localidades(id INT PRIMARY KEY,numlista INT);
CREATE TABLE modulos_dpto_operativo(id INT PRIMARY KEY,clave VARCHAR(64),activo INT);
CREATE TABLE modulos_usuarios_do(id INT PRIMARY KEY AUTO_INCREMENT,id_modulo INT,id_usuario INT,leer INT,editar INT);
CREATE TABLE modulos_puestos_do(id INT PRIMARY KEY AUTO_INCREMENT,id_modulo INT,id_puesto INT,leer INT,editar INT);
CREATE TABLE modulos_sub_dpto_operativo(id INT PRIMARY KEY,id_modulo INT,clave VARCHAR(64),activo INT);
CREATE TABLE modulos_sub_usuarios_do(id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT,id_usuario INT);
CREATE TABLE modulos_sub_puestos_do(id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT,id_puesto INT);
CREATE TABLE tb_modulos_config(id INT PRIMARY KEY AUTO_INCREMENT,modulo_key VARCHAR(64),tipo VARCHAR(64),tipo_departamento VARCHAR(64),allow_all INT,estaciones_soportadas TEXT,activo INT);
INSERT INTO tb_usuarios VALUES (101,'manager-one',1,6,0),(102,'manager-two',2,6,0),(103,'no-permission',1,13,0);
INSERT INTO tb_estaciones VALUES(1,101,0),(2,102,0);
INSERT INTO op_rh_localidades VALUES(11,101),(12,102);
INSERT INTO modulos_dpto_operativo VALUES(1,'recursos-humanos',1);
INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,editar) VALUES(1,6,1,1),(1,13,1,0);
INSERT INTO modulos_sub_dpto_operativo VALUES(1,1,'checador',1);
INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES(1,6),(1,13);
INSERT INTO tb_modulos_config(modulo_key,tipo,tipo_departamento,allow_all,estaciones_soportadas,activo) VALUES('checador','stations_only','puestos',0,'[1,2]',1);
SQL
for table in tb_usuarios tb_estaciones op_rh_localidades modulos_dpto_operativo modulos_usuarios_do modulos_puestos_do modulos_sub_dpto_operativo modulos_sub_usuarios_do modulos_sub_puestos_do tb_modulos_config; do podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e "GRANT SELECT ON fixture_v11_upgrade.$table TO 'fixture_runtime'@'localhost'"; done
export JWT_SECRET=synthetic-admin-jwt-fixture-key
export DB_HOST=localhost DB_PORT=3306 DB_USER=fixture_runtime DB_PASS=fixture-only DB_NAME=fixture_v11_upgrade
export CHECADOR_TEMPORARY_ALERTS_ENABLED=1 CHECADOR_TEMPORARY_ALERT_ACTIVE_KEY_ID=fixture
export CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING='{"fixture":"YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE="}'
export CHECADOR_TEMPORARY_ALERT_PAYLOAD_ACTIVE_KEY_ID=fixture_payload
export CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING='{"fixture_payload":"YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmI="}'
export CHECADOR_TEMPORARY_CHALLENGE_RATE_LIMIT=3
export CHECADOR_TEMPORARY_ALERT_RATE_LIMIT=2
port_a=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
port_b=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_a" -t "$PWD" "$PWD/index.php" >"$root/http-a.log" 2>&1 & a=$!
php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_b" -t "$PWD" "$PWD/index.php" >"$root/http-b.log" 2>&1 & b=$!
port_c=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
port_d=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
CHECADOR_TEMPORARY_ALERTS_ENABLED=0 php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_c" -t "$PWD" "$PWD/index.php" >"$root/http-c.log" 2>&1 & c=$!
CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING=invalid php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_d" -t "$PWD" "$PWD/index.php" >"$root/http-d.log" 2>&1 & d=$!
port_e=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
JWT_SECRET=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_e" -t "$PWD" "$PWD/index.php" >"$root/http-e.log" 2>&1 & e=$!
export V11_CHALLENGE_URL_E="http://127.0.0.1:$port_e/api/v2/temporary-access/biometric-alerts/challenge"
port_f=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
CHECADOR_TEMPORARY_ALERT_PAYLOAD_ACTIVE_KEY_ID=next CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING='{"fixture_payload":"YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmI=","next":"Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2M="}' php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_f" -t "$PWD" "$PWD/index.php" >"$root/http-f.log" 2>&1 & f=$!
export V11_ALERT_ROTATED_URL="http://127.0.0.1:$port_f/api/v2/temporary-access/biometric-alerts"
port_g=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
env -u CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING -u CHECADOR_TEMPORARY_ALERT_PAYLOAD_ACTIVE_KEY_ID php -d mysqli.default_socket="$root/socket/mysql.sock" -S "127.0.0.1:$port_g" -t "$PWD" "$PWD/index.php" >"$root/http-g.log" 2>&1 & g=$!
export V11_ALERT_NO_PAYLOAD_KEY_URL="http://127.0.0.1:$port_g/api/v2/temporary-access/biometric-alerts"
HTTP_PIDS="$a $b $c $d $e $f $g"
export V11_CHALLENGE_URL_C="http://127.0.0.1:$port_c/api/v2/temporary-access/biometric-alerts/challenge" V11_CHALLENGE_URL_D="http://127.0.0.1:$port_d/api/v2/temporary-access/biometric-alerts/challenge"
export V11_CHALLENGE_URL_A="http://127.0.0.1:$port_a/api/v2/temporary-access/biometric-alerts/challenge" V11_CHALLENGE_URL_B="http://127.0.0.1:$port_b/api/v2/temporary-access/biometric-alerts/challenge"
for _ in {1..100}; do if curl -s -o /dev/null "$V11_CHALLENGE_URL_A"; then break; fi; sleep .1; done

podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade -e "GRANT SELECT, INSERT ON fixture_v11_upgrade.op_rh_v2_temporary_access_biometric_alerts TO 'fixture_runtime'@'localhost'; INSERT INTO op_rh_v2_dispositivo_credenciales VALUES (2,2,'fixture-key-2','$hash','2020-01-01',NULL,'ACTIVE',NULL);"
V11_FIXTURE_SOCKET="$root/socket/mysql.sock" php tests/v2_temporary_biometric_alert_http_tests.php
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade -e "DELETE FROM op_rh_v2_temporary_access_device_rate_events WHERE kind='ALERT'; CREATE TRIGGER fixture_fail_alert_rate BEFORE INSERT ON op_rh_v2_temporary_access_device_rate_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rate failure';"
token=$(php -r 'require "modelo/v2/TemporaryAccessAlertChallengeV11.php"; echo TemporaryAccessAlertChallengeV11::issue(1,1,"00000000-0000-4000-8000-000000000020",time());')
body=$(php -r 'echo json_encode(["alert_uuid"=>"00000000-0000-4000-8000-000000000020","freshness_token"=>$argv[1],"attempt_group_uuid"=>"00000000-0000-4000-8000-000000000021","failed_capture_uuids"=>["00000000-0000-4000-8000-000000000022","00000000-0000-4000-8000-000000000023","00000000-0000-4000-8000-000000000024"],"elapsed_monotonic_ms"=>100]);' "$token")
code=$(curl -s -o "$root/alert-failure.json" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-Device-Id: 1' -H 'X-Credential-Key: fixture-key' -H 'Authorization: Bearer synthetic-device-secret' --data "$body" "${V11_CHALLENGE_URL_A%/challenge}")
count=$(podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot fixture_v11_upgrade -N -e "SELECT COUNT(*) FROM op_rh_v2_temporary_access_biometric_alerts WHERE alert_uuid='00000000-0000-4000-8000-000000000020'")
[[ "$code" == 503 && "$count" == 0 ]] || { echo 'FAIL alert persistence rollback'; exit 1; }
echo 'PASS alert and rate failure rollback (HTTP 503, no alert persisted)'
