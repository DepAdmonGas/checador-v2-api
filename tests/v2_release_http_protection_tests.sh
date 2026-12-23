#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
HTTPD="${HTTPD_BIN:-$(command -v httpd || true)}"
CURL="${CURL_BIN:-$(command -v curl || true)}"
PHP_CGI="${PHP_CGI_BIN:-$(command -v php-cgi || true)}"
if [[ -z "$HTTPD" || -z "$CURL" || -z "$PHP_CGI" ]]; then
    echo "BLOCKED: httpd, curl, and php-cgi are required for effective Apache HTTP checks" >&2
    exit 77
fi

TMP="$(mktemp -d "${TMPDIR:-/tmp}/checador-release-http.XXXXXXXX")"
HTTPD_PID=""
cleanup() {
    if [[ -n "$HTTPD_PID" ]]; then kill "$HTTPD_PID" 2>/dev/null || true; wait "$HTTPD_PID" 2>/dev/null || true; fi
    rm -rf "$TMP"
}
trap cleanup EXIT INT TERM

ROOT_DOC="$TMP/root-docroot"
SUB_DOC="$TMP/subdir-docroot"
ROOT_API="$ROOT_DOC"
SUB_API="$SUB_DOC/portal-api-v.1.0.1"

prepare_api() {
    local api="$1"
    mkdir -p "$api/modelo" "$api/docs/release/2026-12-29" "$api/migraciones/v2" "$api/scripts" "$api/tests" "$api/.git" "$api/.agents" "$api/config" "$api/backups" "$api/logs" "$api/dist/temporary-access-contract-v1.0"
    cp -p "$ROOT/.htaccess" "$api/.htaccess"
    cp -p "$ROOT/index.php" "$api/index.php"
    cp -a "$ROOT/modelo/." "$api/modelo/"
    cp -p "$ROOT/AGENTS.md" "$api/AGENTS.md"
    cp -p "$ROOT/README.md" "$api/README.md"
    cp -p "$ROOT/docs/release/2026-12-29/README.md" "$api/docs/release/2026-12-29/README.md"
    cp -p "$ROOT/migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql" "$api/migraciones/v2/"
    cp -p "$ROOT/scripts/JourneyBatchProcessor.php" "$api/scripts/"
    cp -p "$ROOT/dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip" "$api/dist/"
    cp -p "$ROOT/dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip.b64" "$api/dist/"
    cp -p "$ROOT/dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.md" "$api/dist/temporary-access-contract-v1.0/"
    cp -p "$ROOT/dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.sha256" "$api/dist/temporary-access-contract-v1.0/"
    printf '%s' 'SYNTHETIC_HIDDEN_CONFIG' > "$api/.env.release-probe"
    printf '%s' 'SYNTHETIC_GIT_CONFIG' > "$api/.git/config"
    printf '%s' 'SYNTHETIC_AGENT_FILE' > "$api/.agents/private.md"
    printf '%s' 'SYNTHETIC_CONFIG' > "$api/config/db.ini"
    printf '%s' 'SYNTHETIC_BACKUP' > "$api/backups/db.sql"
    printf '%s' 'SYNTHETIC_LOG' > "$api/logs/application.log"
    printf '%s' 'SYNTHETIC_LOG' > "$api/application.log"
    printf '%s' 'SYNTHETIC_SQL' > "$api/schema.sql"
    printf '%s' 'SYNTHETIC_ARCHIVE' > "$api/archive.zip"
    printf '%s' 'SYNTHETIC_KEY' > "$api/service.key"
    printf '%s' 'SYNTHETIC_INTERNAL_PROBE' > "$api/modelo/internal-probe.php"
    printf '%s' 'SYNTHETIC_INTERNAL_PROBE' > "$api/scripts/internal-probe.php"
    printf '%s' 'SYNTHETIC_INTERNAL_PROBE' > "$api/tests/internal-probe.php"
    mkdir -p "$api/tests/child"
    printf '%s' 'SYNTHETIC_INTERNAL_PROBE' > "$api/tests/child/probe.txt"
}
prepare_api "$ROOT_API"
prepare_api "$SUB_API"

start_server() {
    local docroot="$1"
    PORT="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m); if(!$s) exit(1); echo substr(strrchr(stream_socket_get_name($s,false),":"),1); fclose($s);')"
    [[ "$PORT" =~ ^[0-9]+$ ]] || { echo "Could not select a loopback port" >&2; exit 2; }
    cat > "$TMP/httpd.conf" <<CONF
ServerRoot "/etc/httpd"
DefaultRuntimeDir "$TMP"
Mutex file:$TMP default
PidFile "$TMP/httpd.pid"
Listen 127.0.0.1:$PORT
ServerName 127.0.0.1
LoadModule mpm_event_module modules/mod_mpm_event.so
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule alias_module modules/mod_alias.so
LoadModule actions_module modules/mod_actions.so
LoadModule dir_module modules/mod_dir.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule mime_module modules/mod_mime.so
LoadModule log_config_module modules/mod_log_config.so
LoadModule unixd_module modules/mod_unixd.so
LoadModule setenvif_module modules/mod_setenvif.so
LoadModule env_module modules/mod_env.so
LoadModule cgid_module modules/mod_cgid.so
User $(id -un)
Group $(id -gn)
ErrorLog "$TMP/error.log"
LogLevel warn
TypesConfig /etc/mime.types
DocumentRoot "$docroot"
<Directory "$docroot">
    AllowOverride All
    Options +FollowSymLinks +ExecCGI -Indexes
    Require all granted
</Directory>
ScriptAlias /php-cgi "$PHP_CGI"
Action application/x-httpd-php /php-cgi
AddHandler application/x-httpd-php .php
SetEnv REDIRECT_STATUS 200
DirectoryIndex index.php
CONF
    "$HTTPD" -f "$TMP/httpd.conf" -t
    "$HTTPD" -f "$TMP/httpd.conf" -DFOREGROUND &
    HTTPD_PID=$!
    for _ in $(seq 1 60); do
        if "$CURL" --silent --output /dev/null "http://127.0.0.1:$PORT/" 2>/dev/null; then return; fi
        if ! kill -0 "$HTTPD_PID" 2>/dev/null; then cat "$TMP/error.log" >&2; exit 2; fi
        sleep 0.1
    done
    echo "Apache did not become ready" >&2
    exit 2
}

stop_server() {
    if [[ -n "$HTTPD_PID" ]]; then kill "$HTTPD_PID" 2>/dev/null || true; wait "$HTTPD_PID" 2>/dev/null || true; HTTPD_PID=""; fi
}

assert_status() {
    local path="$1" expected="$2" method="${3:-GET}" status body
    body="$TMP/response-body"
    status="$("$CURL" --silent --show-error --output "$body" --write-out '%{http_code}' --request "$method" "http://127.0.0.1:$PORT$path")"
    [[ "$status" == "$expected" ]] || { echo "FAIL $method $path: expected $expected, got $status" >&2; cat "$body" >&2; exit 1; }
    if [[ "$expected" == 403 ]]; then
        ! grep -q 'SYNTHETIC_' "$body" || { echo "FAIL $path exposed protected fixture content" >&2; exit 1; }
    fi
    echo "PASS $method $path -> $status"
}

assert_no_listing() {
    local path="$1" status body
    body="$TMP/directory-body"
    status="$("$CURL" --silent --show-error --output "$body" --write-out '%{http_code}' "http://127.0.0.1:$PORT$path")"
    [[ "$status" == 403 || "$status" == 404 ]] || { echo "FAIL directory listing $path: expected 403 or 404, got $status" >&2; cat "$body" >&2; exit 1; }
    ! grep -q 'SYNTHETIC_' "$body" || { echo "FAIL directory listing exposed fixture content" >&2; exit 1; }
    echo "PASS directory listing disabled $path -> $status"
}

check_layout() {
    local prefix="$1"
    assert_no_listing "$prefix/dist/"
    for path in \
        /docs/release/2026-12-29/README.md \
        /migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
        /scripts/JourneyBatchProcessor.php \
        /tests/internal-probe.php \
        /tests/child/probe.txt \
        /modelo/internal-probe.php \
        /.git/config \
        /.agents/private.md \
        /.env.release-probe \
        /config/db.ini \
        /backups/db.sql \
        /logs/application.log \
        /application.log \
        /schema.sql \
        /archive.zip \
        /service.key \
        /AGENTS.md \
        /README.md; do
        assert_status "$prefix$path" 403
    done
    for path in \
        /dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip \
        /dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip.b64 \
        /dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.md \
        /dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.sha256; do
        assert_status "$prefix$path" 200
    done
    assert_status "$prefix/api/v2/punch-events" 405 PATCH
    assert_status "$prefix/api/v2/punch-events" 401 POST
}

start_server "$ROOT_DOC"
check_layout ""
stop_server

start_server "$SUB_DOC"
check_layout "/portal-api-v.1.0.1"
stop_server

echo "RELEASE_HTTP_PROTECTION_RESULT=PASS"
