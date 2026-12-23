# Checador V2 — Administración de políticas de fuente

**Contract:** `REMOTE-SOURCE-ADMIN-P01/V1.0`<br>
**Status:** Owner-authorized local implementation; gates off; not deployed<br>
**Date:** 2026-12-22

## 1. Authority and scope

The API is the only writer for `op_rh_v2_attendance_source_policy_versions`. Portal3 keeps the administrative screen, authenticated actor, and local permission/scope checks. Portal3 must not write these rows directly with SQL. This contract authorizes only the source-policy API route below; it does not authorize new HTTP integrations for M03, M04, M11, permissions, rotations, or other administrative modules.

The supported source modes are exactly:

- `BIOMETRIC_ONLY`
- `REMOTE_ONLY`
- `MIXED`

`PHYSICAL_ONLY` and client-provided actor or permission fields are invalid. A remote attendance authorization does not imply a source mode.

## 2. Endpoint

All numeric IDs and approval references in the examples below are synthetic; they do not identify a live worker, administrator, locality, or policy.

`GET /api/v2/attendance-source-policies?worker_id={id}&workplace_id={id}&effective_date=YYYY-MM-DD`

Reads the effective version and up to 100 history entries. `workplace_id` is the canonical `op_rh_localidades.id`; the API resolves physical station scope through its existing authority. The response `data` contains `worker_id`, `workplace_id`, `effective_date`, `status`, `effective_policy`, `effective_source_mode`, `history`, `history_limit`, and `history_may_be_truncated`.

Read status values:

- `NO_EFFECTIVE_POLICY`: no policy version covers the requested date. Source completeness remains `UNKNOWN`.
- `ACTIVE`: `effective_policy` is active and `effective_source_mode` is one of the three modes above.
- `REVOKED`: an effective revocation exists; `effective_source_mode` is null. The engine does not infer an empty or complete source set from revocation. A later active version is required to establish a source expectation again.

`POST /api/v2/attendance-source-policies`

Append a future version with one of these JSON bodies:

```json
{
  "action": "SET_MODE",
  "worker_id": 900001,
  "workplace_id": 900002,
  "source_mode": "MIXED",
  "effective_from_local_date": "2026-12-23",
  "approval_ref": "SYNTHETIC-APPROVAL-001",
  "reason": "Aprobación administrativa documentada"
}
```

```json
{
  "action": "REVOKE",
  "worker_id": 900001,
  "workplace_id": 900002,
  "effective_from_local_date": "2026-12-23",
  "approval_ref": "SYNTHETIC-APPROVAL-002",
  "reason": "Revocación administrativa documentada"
}
```

`REVOKE` has no `source_mode`. Both actions are prospective: the effective date must be later than the API's current local date and later than the latest policy version. The API does not rewrite or delete history and does not allow retroactive mode changes.

## 3. Authentication, authorization, and replay control

Both methods require a Portal3 Bearer JWT. The API resolves the actor from the validated token and checks the existing effective `checador.asistencia.remota.administrar` grant, its validity timestamps, supported position, canonical workplace scope, active worker, and effective worker membership. A request cannot declare an actor, permission, or scope on its own.

POST also requires `Idempotency-Key`, `X-Correlation-ID`, `X-Portal-Service-Timestamp`, `X-Portal-Service-Nonce`, and `X-Portal-Service-Signature`. The signature is HMAC-SHA256 over the newline-separated values:

```text
POST
/api/v2/attendance-source-policies
{unix_timestamp}
{nonce}
{idempotency_key}
{correlation_id}
{sha256_of_exact_body}
```

The timestamp tolerance is 60 seconds. The nonce is 16 random bytes encoded as lowercase hex and is consumed by the API replay guard. The actor and idempotency key are hashed into `policy_ref`; the raw key is not stored. Same-actor, same-payload replay returns the original version; reuse with another payload returns `IDEMPOTENCY_CONFLICT`.

The writer locks the active worker row, checks canonical membership, orders version dates under that lock, inserts the immutable version, and reads it back before commit. The API does not grant privileges from a Portal3 claim. Current Portal3 systems-department policy can authorize the local screen without a direct API permission grant; those requests remain denied until an equivalent effective API grant exists. No privilege expansion is part of this contract.

The policy writer uses its own service key. API environment variable: `PORTAL_SOURCE_POLICY_SERVICE_HMAC_SECRET`. Portal3 environment variable: `CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET`. These values must match only after a separately provisioned, dedicated key is approved. The existing capture HMAC is not reused because its external deployment scope has not been confirmed. No key was created, copied, or configured in this activity.

## 4. Version history and revocation schema

`SET_MODE` is supported by the installed REMOTE-19 schema. The existing append-only `policy_ref` and unique version constraints provide request replay and concurrent version protection; an additional plaintext idempotency column is unnecessary.

True `REVOKE` requires `migraciones/v2/2026_12_22_000002_add_remote_source_policy_revocation_state.sql`, which adds `policy_state ACTIVE|REVOKED` and a CHECK constraint. This migration and its rollback are proposals validated only in disposable MariaDB. The real local database does not have `policy_state`; consequently the API rejects revocation with `SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED` until a separate database authorization is granted. Revocation does not modify a prior row and does not create a fourth source modality.

## 5. Response and Portal3 presentation contract

Success is JSON `{"status":"success","data":...}` with HTTP 200 for read or idempotent replay and 201 for a new version. Errors are JSON `{"status":"error","code":"...","message":"..."}`. Portal3 should keep the response code for audit/support, show Spanish messages, and distinguish unavailable from empty history.

| API code | HTTP | Portal3 message |
| :--- | ---: | :--- |
| `FEATURE_DISABLED` | 503 | La administración de políticas de fuente aún no está habilitada. |
| `FUNCTION_PERMISSION_DENIED` | 403 | No tienes permiso vigente para administrar modalidades de fuente. |
| `STATION_SCOPE_DENIED` | 403 | La localidad está fuera del alcance autorizado o requiere revisión. |
| `INVALID_PAYLOAD` | 400 | Revisa el trabajador, localidad, fecha y datos de la solicitud. |
| `WORKER_UNAVAILABLE` | 404 | El trabajador no está activo o no existe. |
| `WORKER_MEMBERSHIP_UNVERIFIED` | 422 | No se verificó una adscripción laboral única para esa fecha. |
| `SELF_ASSIGNMENT_DENIED` | 422 | No se permite autoasignar una modalidad de fuente. |
| `POLICY_MUST_BE_PROSPECTIVE` | 422 | La fecha efectiva debe ser futura respecto al día local. |
| `POLICY_VERSION_DATE_CONFLICT` | 409 | Existe una versión posterior o concurrente; consulta de nuevo el historial. |
| `IDEMPOTENCY_CONFLICT` | 409 | La clave de solicitud ya se usó con otros datos. |
| `SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED` | 422 | La revocación requiere una ampliación de esquema autorizada. |
| `SOURCE_POLICY_NOT_ACTIVE` | 409 | No hay una modalidad activa que pueda revocarse. |
| `UNAUTHORIZED` / `SERVICE_AUTHENTICATION_FAILED` | 401 | No se pudo autenticar la sesión o el servicio. |
| `AUTH_DEPENDENCY_UNAVAILABLE` / `SERVER_ERROR` | 503 | El servicio no pudo validar o guardar la solicitud; inténtalo después. |

The existing `remote-add-modal` is the future UI integration point. This contract does not add a menu, route, form, or visual change. A later UI change must recheck `REMOTE_ATTENDANCE_MANAGE` and locality scope in the Portal3 handler and rely on the API's independent checks. It should offer the three official modes, effective date, approval reference, and reason; history should show version, mode/state, date, actor, reference, and creation time. A revoke action is unavailable while the revocation schema is absent.

## 6. Gating and current local state

API gate: `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED=1` (unset/off by default). Portal3 client gate: `CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED=1`, restricted by code to local/development/test environments (off by default). Portal3 base URL must be loopback. The client is not connected to a controller, route, or modal.

This contract does not seed or activate a policy. Environment-specific worker state is outside this portable API contract; the gates above remain off by default.
