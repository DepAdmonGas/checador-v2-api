# Production endpoint compatibility — 2026-12-22

This file records code-path compatibility only, checked against the Portal3 candidate worktree based on `origin/work` commit `d76043fa`. No production request, deployment, secret, or environment value was used or changed.

## Attendance source-policy administration

- API route dispatch for `/api/v2/attendance-source-policies` is not local-only.
- API now selects a gate by `APP_ENV`: local `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED`, preproduction `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PREPROD_ENABLED`, and production `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED`. Only value `1` enables a profile; all are off by default.
- Portal3's API adapter already has a production-specific client gate `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED` and HTTPS base `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL`. The production base rejects private/reserved IPs. The production HMAC variable is now `CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`; API counterpart is `PORTAL_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`. Preproduction uses separate `PREPROD` keys. Local names remain separate.
- Portal3 signs the delegated JWT with `CHECADOR_API_JWT_SECRET`; API validates it with `JWT_SECRET`. Their values must match through separately provisioned production configuration; neither value was read or set.
- GET still requires Portal3 JWT, effective API permission, and canonical workplace scope. POST also requires its timestamped HMAC, nonce, idempotency and correlation controls. None were disabled.

## Telegram remote-capture path

- Portal3's authenticated capture routes remain the same. The client now has a production-only opt-in `CHECADOR_PORTAL_CAPTURE_PROD_ENABLED`, an HTTPS-only public API base `CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL`, and a separate `CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET`.
- API requires both existing `PORTAL_CAPTURE_ENABLED=1` and new `PORTAL_CAPTURE_PROD_ENABLED=1` in production. It additionally requires an HTTPS request whose `Host` exactly matches `PORTAL_CAPTURE_PROD_ALLOWED_HOST`.
- Portal3 capture JWT uses `CHECADOR_API_JWT_SECRET`, which must match the API's `JWT_SECRET` as above.
- Production API HMAC uses `PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET`; OTP verification uses `PORTAL_CAPTURE_PROD_OTP_HMAC_KEY_ID` plus `PORTAL_CAPTURE_PROD_OTP_HMAC_KEY_RING`. Production does not fall back to the local single OTP key.
- The existing API Bearer/JWT checks, service HMAC, timestamp/nonce replay control, identity and remote-attendance authorization checks, OTP verification, rate limits, and confirmed-punch persistence flow remain in place. Client cURL/stream transports continue certificate and hostname verification and do not follow redirects.
- No production environment keys, values, or credentials were created or configured.

### Preproduction capture profile

- API requires `APP_ENV=preprod`, `PORTAL_CAPTURE_ENABLED=1`, and the independent `PORTAL_CAPTURE_PREPROD_ENABLED=1` gate. The exact HTTPS `Host` must equal `PORTAL_CAPTURE_PREPROD_ALLOWED_HOST`; forwarded protocol headers are not accepted as proof of TLS.
- HMAC and OTP inputs use only `PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET`, `PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_ID`, and `PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_RING`. The preproduction OTP ring does not fall back to local OTP settings. API JWT validation still uses `JWT_SECRET`; Portal3 supplies the matching environment-specific JWT key.
- The capture route keeps RAW integrity sealing, worker identity and authorization checks, one-time OTP, idempotency, rate limits and append-only audit. Unit/transport regression: 30/30 PASS. This is code-level compatibility; it does not verify Plesk's TLS termination or proxy headers.

## Journey processing profiles

- `scripts/journey_processor.php` and `scripts/journey_batch_runtime.php` now recognize explicit preproduction and production profiles. They require socket transport and compare the connected schema, SQL account, hostname, socket, datadir, server ID, port, service UID and allowed locality IDs with root-authorized configuration before processing.
- Independent single-run, batch and remote-source gates remain unset/off by default. Dry-run checks target identity and does not create a checkpoint or write rows. Persistent J1/J2 execution keeps the existing materializer, evidence checks, row lock, idempotent recovery, checkpoint, limits and diagnostics.
- Production profile and CLI guard tests: 21/21 and 39/39 PASS. Preproduction profile preparation and runtime guards: 18/18 and 17/17 PASS. These tests used synthetic profiles; no target connection was configured.
- Templates are in `docs/v2/CHECADOR_JOURNEY_PREPROD_*_TEMPLATE.json`, `docs/v2/CHECADOR_JOURNEY_PRODUCTION_*_TEMPLATE.json`, and `docs/release/2026-12-29/systemd/`. The preproduction service has no timer template. The existing preproduction timer and production host have not been inspected; systemd/Plesk operations remain pending.

## Activation gates

Leave all capture, source-policy and journey gates unset or set to `0` until an independently approved deployment procedure confirms the target schema, exact HTTPS host, TLS termination signal (`HTTPS=on` or equivalent server-provided value), matching per-environment HMAC/JWT keys, OTP key ring, active grants, canonical locality scope, database identity, service UID, checkpoint ownership, cadence and operational rollback/monitoring. This code review does not mark production as deployed or operationally ready.
