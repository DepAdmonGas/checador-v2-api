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
podman exec "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot -e 'CREATE DATABASE f01_environment_fixture'
for migration in migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql; do
  podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f01_environment_fixture < "$migration"
done
sed 's/`bd_admongas_v2_preprod`/`f01_environment_fixture`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | podman exec -i "$name" mariadb --protocol=socket --socket=/fixture/mysql.sock -uroot f01_environment_fixture
F01_SOCKET="$root/socket/mysql.sock" php -r '
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli("localhost", "root", "", "f01_environment_fixture", 0, getenv("F01_SOCKET"));
$db->query("CREATE TABLE fixture (id INT PRIMARY KEY, value_text VARCHAR(30) NOT NULL)");
$db->query("INSERT INTO fixture VALUES (1, '\''synthetic'\'')");
$row = $db->query("SELECT id, value_text FROM fixture")->fetch_assoc();
if ($row !== ["id" => "1", "value_text" => "synthetic"] && $row !== ["id" => 1, "value_text" => "synthetic"]) throw new RuntimeException("FIXTURE_READBACK_FAILED");
echo "PHP_MYSQLI_CONNECTION=PASS\nFIXTURE_WRITE_READBACK=PASS\n";
'
F01_SOCKET="$root/socket/mysql.sock" php tests/v2_f01_frontier_mariadb_tests.php
