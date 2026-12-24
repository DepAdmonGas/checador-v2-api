#!/bin/bash
set -euo pipefail

PACKAGE_DIR="$(cd -- "$(dirname -- "$0")" && pwd -P)"
API_DIR=/var/www/vhosts/admongas.com.mx/api.admongas.com.mx
PHP=/opt/plesk/php/8.4/bin/php

test -x "$PHP"
test -f "$API_DIR/scripts/journey_processor.php"
test -f "$API_DIR/scripts/JourneyEnvironmentProfile.php"
test -f /etc/checador/journey-prod.json
test -f /etc/checador/journey-production-policy.json
test -f /etc/checador/journey-host-identity
test -f /etc/checador/journey-prod.env
test -f "$PACKAGE_DIR/checador-journey-prod.service"
test -f "$PACKAGE_DIR/checador-journey-prod.timer"
id -u checador-journey-prod >/dev/null
runuser -u checador-journey-prod -- test -r "$API_DIR/scripts/journey_processor.php"
runuser -u checador-journey-prod -- test -r /etc/checador/journey-production-policy.json
runuser -u checador-journey-prod -- test -r /etc/checador/journey-host-identity
runuser -u checador-journey-prod -- test -r /run/mysqld/mysqld.sock
runuser -u checador-journey-prod -- test -w /run/mysqld/mysqld.sock
for gate in \
  CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED \
  CHECADOR_J1_V11_PERSISTENCE_ENABLED \
  CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED \
  CHECADOR_JOURNEY_BATCH_PRODUCTION_EXECUTION_ENABLED \
  CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED \
  CHECADOR_J1_V12_PERSISTENCE_ENABLED \
  CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED \
  CHECADOR_REMOTE_SOURCE_BATCH_EXECUTION_ENABLED \
  CHECADOR_REMOTE_SOURCE_BATCH_PRODUCTION_ENABLED; do
  grep -qx "$gate=0" /etc/checador/journey-prod.env || {
    echo "PRODUCTION_PREFLIGHT_GATE_NOT_CLOSED: $gate" >&2
    exit 2
  }
done

"$PHP" -r '
$config=json_decode(file_get_contents("/etc/checador/journey-prod.json"),true,32,JSON_THROW_ON_ERROR);
$policy=json_decode(file_get_contents("/etc/checador/journey-production-policy.json"),true,32,JSON_THROW_ON_ERROR);
$configStat=stat("/etc/checador/journey-prod.json");
$policyStat=stat("/etc/checador/journey-production-policy.json");
$hostStat=stat("/etc/checador/journey-host-identity");
$envStat=stat("/etc/checador/journey-prod.env");
$serviceUser=posix_getpwnam("checador-journey-prod");
require_once $argv[1];
if (!is_array($config) || !is_array($policy)
    || !is_int($config["system_uid"]??null) || $config["system_uid"]<1
    || !is_array($serviceUser) || (int)$serviceUser["uid"]!==$config["system_uid"]
    || !JourneyEnvironmentProfile::isPreparedProduction($config,$config["system_uid"])
    || ($config["database"]??null)!=="admongas_portal"
    || !JourneyEnvironmentProfile::productionDatabaseAllowed($config["database"])
    || ($config["execution_enabled"]??null)!==false
    || ($config["batch_execution_enabled"]??null)!==false
    || ($config["remote_source_execution_enabled"]??null)!==false
    || ($config["remote_source_batch_execution_enabled"]??null)!==false
    || ($policy["database_identity"]["database"]??null)!=="admongas_portal"
    || ($policy["profile_authorized"]??true)!==false
    || ($policy["dry_run_authorized"]??true)!==false
    || ($policy["single_write_authorized"]??true)!==false
    || ($policy["batch_write_authorized"]??true)!==false
    || ($policy["system_uid"]??null)!==($config["system_uid"]??null)
    || ($policy["stations"]??null)!==($config["stations"]??null)
    || ($policy["database_identity"]["account"]??null)!==($config["sql_account"]??null)
    || !is_string($policy["host_identity"]??null)
    || preg_match("/\\A[a-f0-9]{64}\\z/D",$policy["host_identity"])!==1
    || !hash_equals($policy["host_identity"],trim((string)file_get_contents("/etc/checador/journey-host-identity")))
    || ($configStat["uid"]??-1)!==($config["system_uid"]??-2)
    || (($configStat["mode"]??0)&0077)!==0
    || ($envStat["uid"]??-1)!==0 || (($envStat["mode"]??0)&0077)!==0
    || ($policyStat["uid"]??-1)!==0 || (($policyStat["mode"]??0)&0022)!==0
    || (($policyStat["mode"]??0)&0040)===0
    || ($hostStat["uid"]??-1)!==0 || (($hostStat["mode"]??0)&0022)!==0
    || (($hostStat["mode"]??0)&0040)===0) {
    fwrite(STDERR,"PRODUCTION_PREFLIGHT_CONFIG_DENIED\n"); exit(2);
}
echo "private profile identity, target and closed gates: PASS\n";
' "$API_DIR/scripts/JourneyEnvironmentProfile.php"

"$PHP" -l "$API_DIR/scripts/journey_processor.php"
if command -v systemd-analyze >/dev/null 2>&1; then
  systemd-analyze verify "$PACKAGE_DIR/checador-journey-prod.service" "$PACKAGE_DIR/checador-journey-prod.timer"
fi
echo "READ_ONLY_LOCAL_PREFLIGHT=PASS"
echo "DATABASE_CONNECTION=NOT_ATTEMPTED"
