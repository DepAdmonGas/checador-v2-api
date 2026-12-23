# HTTP file protection — Plesk verification and Nginx proposal

**Status:** local proposal only. It has not been installed or validated on Plesk.

## Apache behavior in this candidate

The repository `.htaccess` denies HTTP access to source, migration, test, documentation, configuration, repository, backup, and database-artifact paths before the front-controller fallback. Directory indexes are disabled. The explicitly distributed frozen temporary-access contract files remain public. Includes from `index.php` and local CLI execution are unaffected because these rules govern HTTP requests only.

Apache coverage must be verified against the actual virtual host. A successful local Apache test does not prove that Plesk's Nginx proxy, static-file handling, document root, or generated location order applies the same rules.

## Read-only Plesk checks for an operator

Use a restricted administrative session and substitute the exact domain and API URL prefix. Do not paste complete server configuration or environment output into a ticket.

1. In Plesk, open **Websites & Domains → Hosting Settings** for the domain and record the effective **Document root**. Confirm whether the API directory is that root or a subdirectory such as `portal-api-v.1.0.1`.
2. Open **Apache & nginx Settings** and record **Proxy mode**, **Serve static files directly by nginx**, and the effective additional Apache/Nginx directives. Do not change these settings during the check.
3. On the host, the following commands are read-only and report the effective vhost metadata and configuration validity:

   ```sh
   DOMAIN='<exact-domain>'
   sudo plesk bin domain --info "$DOMAIN"
   sudo apachectl -S
   sudo nginx -t
   sudo grep -nE '^[[:space:]]*(server_name|root|location|try_files|proxy_pass|include)[[:space:]]' \
     "/var/www/vhosts/system/$DOMAIN/conf/nginx.conf"
   sudo grep -nE '^[[:space:]]*(ServerName|DocumentRoot|Alias|ProxyPass|RewriteRule)[[:space:]]' \
     "/var/www/vhosts/system/$DOMAIN/conf/httpd.conf"
   ```

   If a Plesk version stores the generated per-domain files elsewhere, use the paths reported by that installation; do not substitute a global configuration file. Review `server_name`, `root`/`DocumentRoot`, proxy destinations, static-file locations, and the exact API URL prefix. Avoid printing private key paths or credentials.

4. Check that requests to denied paths are handled before any Nginx static-file location. If the generated location order cannot be established, `.htaccess` alone is not sufficient. The Nginx proposal below needs a separately reviewed per-domain placement, or the direct-static path must remain disabled for this app until a safe placement is established.

## Nginx proposal — API at the virtual-host document root

Review this only in the domain's Plesk **Additional nginx directives** context. Exact public contract locations precede the deny patterns for readability; Nginx exact-match locations take precedence over regex locations.

```nginx
location ^~ /.well-known/acme-challenge/ {
    try_files $uri =404;
}
location ^~ /.well-known/pki-validation/ {
    try_files $uri =404;
}

location = /dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip {
    try_files $uri =404;
}
location = /dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip.b64 {
    try_files $uri =404;
}
location = /dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.md {
    try_files $uri =404;
}
location = /dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.sha256 {
    try_files $uri =404;
}

location ~* ^/(?:\.git|\.svn|\.hg|\.agents|\.aws|\.codex|\.github|docs|migraciones|scripts|tests|modelo|config|secrets|private|backups?|logs?|storage|cache|tmp|temp)(?:/|$) {
    return 404;
}
location ~* ^/(?:[^/]+/)*\.[^/]+(?:/|$) {
    return 404;
}
location ~* ^/(?:[^/]+/)*[^/]*\.(?:md|sql|log|ini|conf|config|env|pem|key|crt|p12|sqlite3?|db|bak|backup|old|orig|save|swp|tmp|dump|zip|tgz|tar(?:\.(?:gz|bz2|xz))?|bundle)$ {
    return 404;
}
```

## Nginx proposal — API under `/portal-api-v.1.0.1/`

Use this variant when the virtual-host document root is the parent directory and the API is served from that URL subdirectory. Replace the prefix only if read-only inspection shows a different effective mount path.

```nginx
location = /portal-api-v.1.0.1/dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip {
    try_files $uri =404;
}
location = /portal-api-v.1.0.1/dist/TEMPORARY_ACCESS_API_CONTRACT_V1.0_FROZEN.zip.b64 {
    try_files $uri =404;
}
location = /portal-api-v.1.0.1/dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.md {
    try_files $uri =404;
}
location = /portal-api-v.1.0.1/dist/temporary-access-contract-v1.0/TEMPORARY_ACCESS_API_CONTRACT.sha256 {
    try_files $uri =404;
}

location ~* ^/portal-api-v\.1\.0\.1/(?:\.git|\.svn|\.hg|\.agents|\.aws|\.codex|\.github|docs|migraciones|scripts|tests|modelo|config|secrets|private|backups?|logs?|storage|cache|tmp|temp)(?:/|$) {
    return 404;
}
location ~* ^/portal-api-v\.1\.0\.1/(?:[^/]+/)*\.[^/]+(?:/|$) {
    return 404;
}
location ~* ^/portal-api-v\.1\.0\.1/(?:[^/]+/)*[^/]*\.(?:md|sql|log|ini|conf|config|env|pem|key|crt|p12|sqlite3?|db|bak|backup|old|orig|save|swp|tmp|dump|zip|tgz|tar(?:\.(?:gz|bz2|xz))?|bundle)$ {
    return 404;
}
```

A regex `location` can conflict with Plesk-generated static-file locations. Before considering this proposal usable, inspect the effective per-domain config and verify that the deny locations win for both root and mounted-subdirectory URLs. Then validate the config through Plesk's supported workflow and perform HTTP checks after a separately authorized change. No reload, server edit, or request to Plesk was made for this candidate.

## HTTP acceptance checks after an authorized deployment

Substitute the actual host and mount path. Denied paths must return `403` or `404` with no source body. The public contract files must remain `200`. The API route must reach the application: an unauthenticated `POST` to `api/v2/punch-events` is expected to return `401`, and an unsupported method is expected to return `405` with `Allow: POST, GET`.

```sh
BASE='https://<host>/<api-prefix>'
for path in docs/release/2026-12-29/README.md migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql scripts/JourneyBatchProcessor.php tests/v2_tests.php modelo/v2/IngestaPunchV2Controller.php .env; do
  curl --silent --show-error --output /dev/null --write-out "$path %{http_code}\n" "$BASE/$path"
done
curl --silent --show-error --output /dev/null --write-out 'POST %{http_code}\n' -X POST "$BASE/api/v2/punch-events"
curl --silent --show-error --output /dev/null --write-out 'PATCH %{http_code}\n' -X PATCH "$BASE/api/v2/punch-events"
```

Do not treat a successful Nginx syntax check as proof of HTTP denial. Record the observed status for each protected path from both the domain root and the preproduction subdirectory.
