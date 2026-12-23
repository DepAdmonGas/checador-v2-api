# API deployment preparation

This package contains deployment instructions only. It did not inspect or change Plesk, preproduction, production, credentials, SQL grants, services, or timers.

## Remote capture profiles

The API selects policy by `APP_ENV`. Every capture route still requires `PORTAL_CAPTURE_ENABLED=1`; the environment gate is an additional check and is unset by default.

| Environment | Capture gate | HTTPS host | Service HMAC | OTP key ID and ring |
| --- | --- | --- | --- | --- |
| Preproduction | `PORTAL_CAPTURE_PREPROD_ENABLED` | `PORTAL_CAPTURE_PREPROD_ALLOWED_HOST` | `PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET` | `PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_ID`, `PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_RING` |
| Production | `PORTAL_CAPTURE_PROD_ENABLED` | `PORTAL_CAPTURE_PROD_ALLOWED_HOST` | `PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET` | `PORTAL_CAPTURE_PROD_OTP_HMAC_KEY_ID`, `PORTAL_CAPTURE_PROD_OTP_HMAC_KEY_RING` |

Preproduction and production require HTTPS and an exact environment-specific `Host` match. They do not accept forwarded-proto as proof of TLS. Their HMAC and OTP key names are separate, and neither profile falls back to the local OTP key. `JWT_SECRET` is the API JWT verification input; Portal3 uses `CHECADOR_API_JWT_SECRET`. Each environment must provision distinct values through its own protected runtime configuration. `RAW_PUNCH_ACTIVE_KEY_ID` and `RAW_PUNCH_KEY_RING` also use the same variable names per isolated API deployment; their values must be unique per environment. No real values were read or generated.

The source-policy administration route has independent gates and HMAC variables:

- Preproduction: `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PREPROD_ENABLED`, `PORTAL_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET`.
- Production: `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED`, `PORTAL_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`.
- Portal3 client gates: `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED`, `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL`, and the corresponding `...PROD_API...` names.

Portal3 and API JWT values must match within the same environment and differ between environments. Never copy capture, policy, OTP, RAW integrity, or JWT values between local, preproduction, and production.

## Journey processor profiles

The local path remains pinned to `bd_admongas` (or the explicitly attested disposable E2E profile). Preproduction retains its strict socket/server identity allowlist. Production now has an explicit profile that cannot connect without a root-owned `/etc/checador/journey-production.json` policy and a matching root-controlled `/etc/checador/journey-host-identity`.

Private runtime configuration shapes are in:

- [preproduction service config](../../v2/CHECADOR_JOURNEY_PREPROD_PRIVATE_CONFIGURATION_TEMPLATE.json)
- [preproduction root policy](../../v2/CHECADOR_JOURNEY_PREPROD_ROOT_POLICY_TEMPLATE.json)
- [production service config](../../v2/CHECADOR_JOURNEY_PRODUCTION_PRIVATE_CONFIGURATION_TEMPLATE.json)
- [production root policy](../../v2/CHECADOR_JOURNEY_PRODUCTION_ROOT_POLICY_TEMPLATE.json)

The templates have write authorization off. Preproduction has separate `/etc/checador/journey-preprod.json` service configuration and `/etc/checador/journey-preprod-policy.json` root authorization files. Production has separate `/etc/checador/journey-production.json` service configuration and `/etc/checador/journey-production-policy.json` root authorization files. The production policy contains the matching `database_identity`, UID, station scope, host fingerprint, and mode approvals. In both environments the root policy records the approved server identity, not credentials. `DB_PASS` stays in a protected environment file. The config must name a private checkpoint directory owned by the service UID.

Environment-specific write gates are independent of the JSON settings and general gates:

- Preproduction single-run: `CHECADOR_JOURNEY_PREPROD_EXECUTION_ENABLED`; source-aware single-run also requires `CHECADOR_REMOTE_SOURCE_PREPROD_EXECUTION_ENABLED`.
- Production single-run: `CHECADOR_JOURNEY_PRODUCTION_EXECUTION_ENABLED`; source-aware single-run also requires `CHECADOR_REMOTE_SOURCE_PRODUCTION_EXECUTION_ENABLED`.
- Preproduction batch: `CHECADOR_JOURNEY_BATCH_PREPROD_EXECUTION_ENABLED`; remote-source batch also requires `CHECADOR_REMOTE_SOURCE_BATCH_PREPROD_ENABLED`.
- Production batch: `CHECADOR_JOURNEY_BATCH_PRODUCTION_EXECUTION_ENABLED`; remote-source batch also requires `CHECADOR_REMOTE_SOURCE_BATCH_PRODUCTION_ENABLED`.
- Both environments still require the common `CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED`, `CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED`, and the applicable J1/J2 gates.
- Source-aware persistence additionally requires `CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED`, `CHECADOR_J1_V12_PERSISTENCE_ENABLED`, `CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED`, and the JSON `remote_source_execution_enabled` plus `remote_source_batch_execution_enabled` values.

All gates are off when unset. Dry-run requires an authorized environment profile and target identity, but does not create a checkpoint or write database rows. Execution retains the shared materializer, evidence evaluation, Level 2 decision, J1/J2 writers, per-worker database lock, private scope-specific checkpoint, idempotent replay, retry accounting, and bounded cycle. A dry-run is not an authorization to execute.

## Commands

Local read-only:

```sh
php scripts/journey_processor.php --remote-source --batch-dry-run --config=/absolute/path/to/journey-local.json
```

Preproduction read-only:

```sh
php scripts/journey_processor.php --remote-source --batch-dry-run --config=/etc/checador/journey-preprod.json
```

Production read-only:

```sh
php scripts/journey_processor.php --remote-source --batch-dry-run --config=/etc/checador/journey-production.json
```

The preproduction and production commands first verify the root policy, host fingerprint, Unix-socket transport, SQL principal, schema, server hostname, socket, datadir, server ID, port, UID, and station scope. They do not connect when any field is missing or unexpected.

## Plesk and systemd preparation

The systemd files are templates. They were not installed or activated. Replace `EXAMPLE` with the exact Plesk virtual-host path after verifying the checkout commit and deployment directory.

First inspect the pre-existing preproduction timer and its target service:

```sh
sudo systemctl show checador-journey-preprod.timer -p LoadState -p Unit -p Triggers -p ActiveState -p UnitFileState
sudo systemctl cat checador-journey-preprod.timer
sudo systemctl show checador-journey-preprod.service -p LoadState -p ExecStart -p User -p EnvironmentFiles -p FragmentPath
sudo systemctl list-timers --all checador-journey-preprod.timer
```

The API template provides only `checador-journey-preprod.service`; it does not add a preproduction timer. Install or replace that service only if the existing timer resolves to this exact service name and an operator has reviewed the target. Do not create or enable a second preproduction timer:

```sh
sudo install -o root -g root -m 0644 /var/www/vhosts/EXAMPLE/portal-api-v.1.0.1/docs/release/2026-12-29/systemd/checador-journey-preprod.service /etc/systemd/system/checador-journey-preprod.service
sudo systemctl daemon-reload
sudo systemctl show checador-journey-preprod.timer -p Unit -p Triggers -p ActiveState -p UnitFileState
```

For production, the templates use distinct unit names. These are future install commands only:

```sh
sudo install -o root -g root -m 0644 /var/www/vhosts/EXAMPLE/portal-api-v.1.0.1/docs/release/2026-12-29/systemd/checador-journey-production.service /etc/systemd/system/checador-journey-production.service
sudo install -o root -g root -m 0644 /var/www/vhosts/EXAMPLE/portal-api-v.1.0.1/docs/release/2026-12-29/systemd/checador-journey-production.timer /etc/systemd/system/checador-journey-production.timer
sudo systemctl daemon-reload
sudo systemctl show checador-journey-production.timer -p Unit -p Triggers -p ActiveState -p UnitFileState
```

Timer activation is a separate operational decision and is not included above. After a separately approved preproduction/production identity, SQL scope, cadence, runtime files, and physical acceptance, an authorized administrator may run the selected service once and then decide whether its timer should be enabled. No such command was run here.

Plesk's Git extension must remain in manual deployment mode. Pull and deploy the reviewed API commit as separate steps. SQL is a separate operator-reviewed process using the package's read-only preflight and postflight. No push, pull, deploy, migration, systemd action, or timer action was performed in this intervention.
