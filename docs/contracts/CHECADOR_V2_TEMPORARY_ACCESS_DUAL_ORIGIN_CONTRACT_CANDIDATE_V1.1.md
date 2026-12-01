# CHECADOR V2 — Temporary Access Dual Origin Addendum

**Document type:** Cross-project contract candidate V1.1
**Version:** V1.1
**Status:** CANDIDATE — PENDING CROSS-PROJECT AND ARCHITECTURE APPROVAL
**Date:** 2026-11-30
**Projects:** API, Portal3, Lector
**Base contracts:** `TEMPORARY_ACCESS_API_CONTRACT.md` V1.0, `TEMPORARY_ACCESS_SECURITY_ADDENDUM_V1.0.md`, the approved Portal3 ACL addenda, and `PUNCH_EVENTS_INGESTION_API.md`
**Architecture:** `CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md` remains unchanged. This proposal does not authorize implementation, DDL, grants, deployment, or cutover.

## 1. Purpose and scope

This proposal adds two ways for a supervisor to initiate the existing, one-use temporary attendance authorization:

1. **Reader-originated biometric support alert:** after three consecutive valid fingerprint captures return “not recognized,” Lector sends an identity-free alert. A supervisor verifies the person in person, selects the worker, and authorizes a temporary PIN.
2. **Supervisor-direct authorization:** a supervisor selects a worker and authorized device in Portal3 and asks the API to create and authorize a one-use PIN, without a preceding biometric alert.

Both origins converge on the existing canonical `op_rh_v2_solicitudes_acceso_temporal` authorization and the existing API PIN validation and PunchEvent binding. They do not create another attendance writer or another PIN issuer. The supervisor’s in-person identity verification is an explicit human control; neither a fingerprint alert nor a PIN is proof of identity by itself.

This document is a proposal, not an approved contract revision. Existing endpoints and clients remain governed by V1.0 until a coordinated V1.1 approval and implementation.

## 2. Current contract and implementation evidence

The frozen V1.0 temporary-access contract already describes a three-fingerprint-attempt contingency in its sequence diagram and defines `FINGERPRINT_NOT_RECOGNIZED` as the reason code. Its §5 expressly says that this reason is independent of the number of failed attempts and forbids encoding the count in the reason string. V1.0 does not define an identity-free alert resource, alert endpoint, alert persistence, or the direct supervisor-origin flow.

The current API implementation has these relevant operations:

| Existing operation | Current behavior relevant to this proposal |
|---|---|
| `POST /api/v2/temporary-access/requests` | Device Auth; requires `request_uuid` and `external_worker_reference`; resolves a worker and creates a `PENDING` row. |
| `GET /api/v2/temporary-access/requests` | Human JWT/ACL and authorized station scope; returns pending worker-known requests. |
| `POST /requests/{request_uuid}/authorize` | Human authorization of a `PENDING` request; generates a six-digit PIN, stores bcrypt hash, returns the PIN once. |
| `POST /api/v2/temporary-access/validate` | Device Auth; currently requires external worker reference, PIN, and `validation_uuid`; checks the worker/device/station-bound authorization. |
| `POST /api/v2/punch-events` | Device Auth and canonical PunchEvent ingestion. For `TEMPORARY_CODE`, the current binding requires request/validation correlation and verifies the authorization before persistence. |

The current physical request table requires `id_personal_resuelto` and `referencia_externa_personal`; it cannot represent an unknown person without weakening its existing integrity. The later binding migration adds `punch_binding_state` and `linked_punch_event_uuid`; neither field is replaced by this proposal.

The current Gatekeeper access-audit contract/service is not a biometric-failure stream: its audit payload requires a worker reference and describes rejected access attempts such as early-entry or ambiguous-direction attempts. It must not be reused to store an identity-free fingerprint alert. The API repository does not establish that the deployed Lector currently counts three consecutive valid “not recognized” captures; that behavior and its reset rules require confirmation in the Lector project.

## 3. Common invariants

- Keep the current six-digit numeric PIN, 15-minute PIN TTL, one successful attendance use, online validation, device binding, physical station scope, worker resolution, bcrypt verification, request/validation UUIDs, and raw-punch immutability.
- Keep the existing 30-minute pending-request TTL. Proposed biometric alerts expire 30 minutes after server receipt, using the same operational horizon; they are not attendance authorizations.
- A PIN only proves possession of a short-lived code. It does not bypass worker/device assignment, station authorization, M11 entry-window policy, or later J1/J2 classification. J1/J2 remain unchanged.
- Device Auth identifies the physical device and its server-resolved station. A client-provided station is never an authorization source.
- Human actions require the existing Portal3 JWT validation, current active-user check, effective `acceso-temporal` permission, and current server-resolved station scope. No browser-supplied role or station allowlist is trusted.
- The API remains the sole administrative writer until a separately approved and completed M08 writer cutover. Portal3 may perform the approved persisted reads for its queue/history, but this proposal does not enable Portal3 SQL writes.
- Do not send fingerprint images, templates, or biometric-derived identity claims in alerts. Do not store the PIN in plaintext or logs. Do not return `pin_hash` or lookup digests in reads.
- A captured PunchEvent remains an original fact. Loss of connectivity after capture queues the same event for retry with its original `event_uuid`; it does not create a replacement event.

## 4. Modality A — identity-free alert from Lector

### 4.1 Counting and reset rule proposed for Lector

The counter increments only after a technically valid fingerprint capture for which the biometric matcher completed normally and returned no enrolled match. Three such results must be consecutive and occur within the approved **60-second** monotonic-device window. The count resets on a recognized fingerprint and on any non-valid/no-match outcome, including sensor disconnect, SDK or capture error, invalid capture, communication error, unavailable biometric catalog, or an M11/Gatekeeper attendance decision. Those outcomes are not “fingerprint not recognized.”

The 60-second window is functionally approved by the owner; implementation remains subject to cross-project contract and architecture approval. Lector should use a monotonic clock for the local interval; wall-clock timestamps do not authorize the alert. No worker identity is inferred from an unknown fingerprint.

### 4.2 Sequence

```mermaid
sequenceDiagram
    actor Worker as Colaborador
    participant Reader as Lector
    participant API as API
    participant P3 as Portal3
    Worker->>Reader: Captures fingerprint
    Reader->>Reader: 3 valid consecutive NO_MATCH results within window
    Reader->>API: Request signed 30-second challenge (Device Auth, alert_uuid)
    API-->>Reader: Server-signed bound challenge
    Reader->>API: POST identity-free alert with challenge (Device Auth, alert_uuid)
    API->>API: Resolve device/station; idempotency and limits
    API-->>Reader: 201 accepted / 200 exact retry
    Reader-->>Worker: Show support message only after ACK; return to ready screen
    P3->>API: Human-authorized assign/authorize action
    API->>API: Verify actor, station, worker/device identity; create canonical AUTHORIZED request
    API-->>P3: PIN once; no PIN readback on retry
    P3-->>Worker: Supervisor delivers PIN
    Worker->>Reader: Enters six-digit PIN only
    Reader->>API: POST /validate (PIN, validation_uuid, Device Auth)
    API->>API: Indexed scoped lookup; atomically consume authorization
    API-->>Reader: VALID with request_uuid and validation_uuid
    Reader->>API: POST /punch-events with TEMPORARY_CODE and binding IDs
    API->>API: Resolve worker from canonical authorization; persist event/binding atomically
    API-->>Reader: Existing canonical ingestion acknowledgement
```

### 4.3 Alert operation and lifecycle

Proposed endpoint: `POST /api/v2/temporary-access/biometric-alerts` (Device Auth). The request includes an `alert_uuid` UUIDv4, an attempt-group UUID, exactly three unique capture-attempt UUIDs, and a client-reported monotonic elapsed duration from 0 through 60,000 ms. It contains no worker ID/reference, station ID, PIN, biometric data, or user-entered identity. The API records its own `received_at_utc`; client timing is diagnostic and is not attendance evidence. A signed stateless freshness challenge is required (§19).

Device Auth supplies `id_dispositivo`, its active credential, and the physical `id_estacion`. The API rejects an unsupported/mismatched device, invalid attempt count/UUIDs, malformed duration, or out-of-policy rate. It does not claim to prove that a sensor actually made the three captures; it records an authenticated device assertion, followed by required in-person supervisor verification.

An exact retry with the same `(id_dispositivo, alert_uuid)` and same request fingerprint returns the same non-secret alert result. Reusing the UUID with different content returns `409 IDEMPOTENCY_CONFLICT`. `(id_dispositivo, attempt_group_uuid)` is also unique, so a retry cannot create a second alert by changing only `alert_uuid`. A new attempt-group UUID represents a new failure group. Multiple open alerts may coexist for one device; an open alert must not hold the Lector on a blocking screen or prevent normal capture for another person. Per-device abuse limits are required but must not merge alerts or assign a worker automatically; their numeric policy remains an owner decision.

Proposed states: `OPEN -> LINKED_AUTHORIZED | REJECTED | CANCELLED | EXPIRED`. A supervisor assignment operation locks the alert, confirms it is open and unexpired, selects a real worker from the authorized station catalog, and completes creation/authorization of one canonical request in the same database transaction. `LINKED_AUTHORIZED` stores the canonical `request_uuid`, actor, and resolution time; the worker identity is read from the linked authorization, not copied into the alert. Failed worker/device membership checks leave the alert `OPEN` and create no authorization. Reject/cancel/expiry are terminal. No alert transition changes a PunchEvent.

Alerts are online only. Lector never queues alerts offline or transmits them after restart. Immediate transport retries reuse the same UUID and original signed challenge; a committed exact replay is recoverable even after challenge expiry (§19). It may show the specified “request sent” message only after a successful API acknowledgement. Without an ACK, it must not claim a request was sent; it returns to the main ready state and can show a connectivity/support message that does not imply server receipt. PIN validation remains online-only. No queued alert or PIN authorizes offline attendance.

## 5. Modality B — supervisor-direct PIN

Proposed endpoint: `POST /api/v2/temporary-access/direct-authorizations` (human JWT and existing ACL/scope). Portal3 sends an idempotency UUID, a selected canonical worker ID, a selected device ID, and one approved reason code. It does not send a station as authority. The API resolves the device's current physical station, verifies the actor's scope over it, maps the worker to the device's active external identity, and validates the worker's effective station/coverage using existing authorization rules. For Comodines, the API resolves the effective coverage station; it does not substitute the worker's home station.

The API creates and authorizes the normal canonical temporary-access request in one transaction, recording `authorized_by_user_id`, the reason, device/station, worker identity, UTC timestamps, PIN hash, lookup digest, origin `MANAGER_DIRECT`, and the existing binding state. There is no alert and no `PENDING` request visible to Portal3 for this direct flow. V1.1 never cancels an active authorization automatically. An incompatible existing authorization yields 409 ACTIVE_AUTHORIZATION_CONFLICT and requires explicit audited manager cancellation; the device lock serializes all versions (§20).

Reason codes proposed for new V1.1 origins:

| UI label (es-MX) | Canonical code |
|---|---|
| Huella no reconocida | `FINGERPRINT_NOT_RECOGNIZED` |
| Lesión en el dedo | `FINGERPRINT_INJURY` |
| Huella no registrada | `FINGERPRINT_NOT_ENROLLED` |
| Otro motivo | `OTHER` |

No free-text health/personal detail is proposed. `FINGERPRINT_NOT_RECOGNIZED` remains the V1.0 code. New codes are accepted only after approval of this revision; legacy request behavior is unchanged until then.

The response displays the generated six-digit PIN once, with `Cache-Control: no-store`. The UI clears it from memory when dismissed and does not put it in browser storage, telemetry, URLs, analytics, or logs. If the commit succeeds but the response is lost, the API cannot recover the plaintext PIN. An exact idempotent retry must not generate a second PIN or reveal a value; it returns a stable non-secret `PIN_ALREADY_ISSUED_NOT_RETRIEVABLE` conflict. The manager cancels the authorization and starts a new operation with a new UUID if the worker did not receive the code.

## 6. PIN-only resolution, collision resistance, and attempts

### 6.1 Scoped indexed lookup

The current V1.0 validation requires `external_worker_reference`; it cannot identify an authorization from only a PIN and authenticated device. V1.1 proposes that the same validate endpoint accept either the full V1.0 body or a new PIN-only body. Device Auth determines device/station. The API derives the authorization worker/reference only after it finds one unique active scoped PIN; the device never asks the worker for an employee number.

Bcrypt is one-way and is not an index. To avoid scanning all active bcrypt hashes and to prevent a PIN collision from selecting an ambiguous authorization, add a keyed lookup digest to the canonical request row. At issue time, generate the six-digit PIN with CSPRNG, store the existing bcrypt hash, and store `HMAC-SHA-256(key, domain || device_id || station_id || PIN)` plus a key ID. The HMAC key is private API configuration, separate from database contents and never logged. A unique index on `(id_dispositivo, id_estacion, pin_lookup_key_id, pin_lookup_hmac)` enforces no same-key active collision. If the insert collides, generate another PIN inside the same device-first serialized transaction before returning any value. Only `AUTHORIZED` rows hold a non-NULL lookup digest; terminal transitions clear it while retaining the existing bcrypt/history fields needed for exact `validation_uuid` lost-ACK recovery. Legacy rows start with NULL and are not backfilled.

On PIN-only validation the API computes the digest using the current accepted lookup key set and queries by authenticated device, resolved station, key ID, and digest. It then locks/revalidates the device and one candidate, confirms `AUTHORIZED`, expiry, station, current identity binding, and `password_verify()`, and atomically changes the request to `USED`, assigns `successful_validation_uuid`, and sets `punch_binding_state='PENDING'`. Zero, expired, consumed, mismatched, or ambiguous candidates return a uniform non-enumerating response. The API never searches across devices or stations. A repeat with the same successful `validation_uuid`, device, PIN, and context follows existing lost-ACK behavior; another UUID cannot consume the authorization again.

The lookup HMAC cannot be used to verify older active PINs after discarding its key. Proposed rotation rule: retain every referenced lookup key; issue with exactly one active key; check active candidates across retained key IDs while holding the device lock; rotate only after the old active PINs are expired/cancelled, or retain their old key until all dependent recovery obligations end. If a key is compromised, revoke active PINs issued under it before removing it. Never store PIN plaintext to support rotation.

### 6.2 Incorrect PIN attempts without harming another authorization

With no worker or request selector, a wrong six-digit value cannot be attributed to one worker authorization. The current `pin_failed_attempts` counter cannot safely be incremented on an arbitrary row; doing so could lock another person's authorization. The current Gatekeeper attempt table requires a worker and is unrelated; the administrative PIN limiter is also a separate PIN domain and must not be reused.

Proposed PIN-only control: Lector creates a `validation_uuid` per user submission and reuses it for transport retry. The API records an append-only attempt row keyed by `(id_dispositivo, validation_uuid)`, containing only station, a keyed request fingerprint, generic outcome, and server receive time—never the PIN, bcrypt hash, worker, or request UUID for an unmatched attempt. Under the existing device-row lock, the API counts invalid attempts for that device/station over a rolling 60-second window. After three invalid submissions, PIN-only input is rate-limited for 60 seconds with `429 PIN_INPUT_RATE_LIMITED`; no unrelated authorization is changed. Exact repeated delivery with the same UUID/fingerprint does not increment twice; divergent reuse returns `409 IDEMPOTENCY_CONFLICT`.

The owner approved this shared device-scoped limiter as a versioned security extension to V1.0 and V1.1 (§20). V1.0 also retains its per-authorization three-failure counter. Shared devices have a temporary denial-of-service tradeoff; biometrics and administrative PIN remain available.

## 7. Proposed HTTP contracts

All examples are illustrative; UUIDs and PIN placeholders are not credentials.

### 7.1 Device submits identity-free alert

```http
POST /api/v2/temporary-access/biometric-alerts
X-Device-Id: <device-id>
X-Credential-Key: <credential-key-id>
Authorization: Bearer <device-secret>
Content-Type: application/json
```

```json
{
  "alert_uuid": "<uuid-v4>",
  "freshness_token": "<server-signed-token>",
  "attempt_group_uuid": "<uuid-v4>",
  "failed_capture_uuids": ["<uuid-v4-1>", "<uuid-v4-2>", "<uuid-v4-3>"],
  "elapsed_monotonic_ms": 28400
}
```

```json
{
  "code": 201,
  "status": "ALERT_ACCEPTED",
  "alert_uuid": "<uuid-v4>",
  "alert_status": "OPEN",
  "received_at_utc": "<server-utc>",
  "expires_at_utc": "<server-utc-plus-30m>"
}
```

Exact replay returns `200 ALERT_ACCEPTED` with the original non-secret identifiers/timestamps. A content mismatch is `409 IDEMPOTENCY_CONFLICT`. Device/station failures preserve the existing 401/403 behavior. Response must not contain an employee identity.

### 7.2 Supervisor resolves and authorizes an alert

```http
POST /api/v2/temporary-access/biometric-alerts/<device_id>/<alert_uuid>/authorize
Authorization: Bearer <portal3-user-token>
Idempotency-Key: <uuid-v4>
Content-Type: application/json
```

```json
{ "worker_id": 1005, "reason": "FINGERPRINT_NOT_RECOGNIZED" }
```

```json
{
  "code": 200,
  "status": "AUTHORIZED",
  "alert_uuid": "<uuid-v4>",
  "request_uuid": "<uuid-v4>",
  "temporary_pin": "<six-digits-once>",
  "pin_expires_at_utc": "<server-utc-plus-15m>"
}
```

`Idempotency-Key` is a UUIDv4 and becomes the canonical `request_uuid` for the linked authorization. An exact replay after the alert is linked reports `PIN_ALREADY_ISSUED_NOT_RETRIEVABLE`; it never issues or reveals a second PIN. A changed worker, reason, actor, alert, or key is a conflict. Proposed sibling actions `POST .../{device_id}/{alert_uuid}/reject` and `POST .../{device_id}/{alert_uuid}/cancel` require the same human ACL and station scope. Unknown/out-of-scope identifiers must not reveal whether another station has an alert. A successful operation is serialized by InnoDB and read back before its response.

### 7.3 Supervisor directly generates a PIN

```http
POST /api/v2/temporary-access/direct-authorizations
Authorization: Bearer <portal3-user-token>
Idempotency-Key: <uuid-v4>
Content-Type: application/json
```

```json
{ "worker_id": 1005, "device_id": 17, "reason": "FINGERPRINT_INJURY" }
```

```json
{
  "code": 201,
  "status": "AUTHORIZED",
  "request_uuid": "<uuid-v4>",
  "pin_expires_at_utc": "<server-utc-plus-15m>",
  "temporary_pin": "<six-digits-once>"
}
```

The `Idempotency-Key` is a UUIDv4 and becomes the canonical `request_uuid`; no second idempotency identifier is needed. On replay, API compares actor and complete worker/device/reason context. An exact replay reports that the PIN was already issued but is no longer retrievable; divergent reuse is `409 IDEMPOTENCY_CONFLICT`. The API derives station from the authorized device. The worker ID is a supervisor selection, not an identity asserted by Lector. The response is non-cacheable and the PIN is not returned again after a committed lost ACK.

### 7.4 Lector validates PIN only

```http
POST /api/v2/temporary-access/validate
X-Device-Id: <device-id>
X-Credential-Key: <credential-key-id>
Authorization: Bearer <device-secret>
Content-Type: application/json
```

```json
{ "temporary_pin": "<six-digits>", "validation_uuid": "<uuid-v4>" }
```

```json
{
  "code": 200,
  "status": "VALID",
  "request_uuid": "<uuid-v4>",
  "validation_uuid": "<uuid-v4>",
  "external_worker_reference": "<server-resolved-reference>",
  "mensaje": "Código temporal validado. Registre el PunchEvent."
}
```

The V1.0 body with `external_worker_reference` remains accepted until a separately coordinated compatibility sunset. PIN-only validation returns the canonical external_worker_reference resolved by API alongside request_uuid and validation_uuid. Lector uses that reference in the existing PunchEvent payload; API independently resolves and verifies it against the canonical authorization. The reference is not entered by the worker and is not trusted as authority. Non-temporary PunchEvent contracts remain unchanged.

Proposed generic failures: `401 UNAUTHORIZED` for Device Auth, `403 STATION_FORBIDDEN` for scope, `400 INVALID_OR_UNAVAILABLE_PIN` for unmatched/expired/used/ambiguous PIN without exposing which condition occurred, `429 PIN_INPUT_RATE_LIMITED` for the approved device limiter, and `409 IDEMPOTENCY_CONFLICT` for UUID reuse with divergent payload. Exact status/code compatibility requires approval before versioning.

## 8. Portal3 read model and UX

Portal3 keeps the deployed PIN configuration UI separate. Within “PIN de acceso del personal,” it adds “Generar PIN,” pending biometric alerts with a count, worker assignment for an alert, and persisted history. Portal3 reads the persisted alert/request data through its currently authorized direct-read path, under its existing station scope; it excludes PIN hash, PIN lookup HMAC, secrets, and raw biometric material. API remains the only writer for alert resolution and temporary authorization. Existing API pending-request and history read endpoints remain compatible for current consumers. This proposal does not activate the separate pending M08 SQL-writer cutover.

The UI offers the four reason labels above. It shows the plaintext PIN only after a successful API response, one time, with no browser persistence or telemetry. A timeout is an unknown result; it must not retry the operation with a new UUID. It queries/readbacks non-secret status, then directs the supervisor through cancel-and-new-request recovery if the PIN cannot be delivered.

## 9. Persistence proposal (not executable; no migration authorized)

The existing canonical authorization table remains worker-bound. Do not make its worker columns nullable and do not use placeholder worker IDs/references. A separate alert entity is required for an unidentified event. A minimal conceptual DDL is:

```sql
-- DRAFT ONLY — do not execute. Exact types, grants, triggers and migration
-- ordering require review against the target MariaDB schema and Freeze approval.
CREATE TABLE op_rh_v2_temporary_access_biometric_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  alert_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempt_group_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_dispositivo INT NOT NULL,
  id_estacion INT NOT NULL,
  id_credencial INT NULL,
  failed_capture_count TINYINT UNSIGNED NOT NULL,
  elapsed_monotonic_ms INT UNSIGNED NOT NULL,
  payload_hmac BINARY(32) NOT NULL,
  payload_hmac_key_id VARCHAR(32) NOT NULL,
  status VARCHAR(24) NOT NULL,
  linked_request_uuid VARCHAR(64) NULL,
  received_at_utc DATETIME(6) NOT NULL,
  expires_at_utc DATETIME(6) NOT NULL,
  resolved_by_user_id INT NULL,
  resolved_at_utc DATETIME(6) NULL,
  terminal_reason VARCHAR(40) NULL,
  UNIQUE KEY uq_ta_alert_uuid_device (id_dispositivo, alert_uuid),
  UNIQUE KEY uq_ta_alert_attempt_group (id_dispositivo, attempt_group_uuid),
  UNIQUE KEY uq_ta_alert_request (linked_request_uuid),
  KEY ix_ta_alert_station_status (id_estacion, status, expires_at_utc),
  KEY ix_ta_alert_device_received (id_dispositivo, received_at_utc)
) ENGINE=InnoDB;
```

Additional additive fields/index on the existing request table are proposed:

```sql
-- DRAFT ONLY — do not execute; algorithm/lock behavior needs target-version review.
ALTER TABLE op_rh_v2_solicitudes_acceso_temporal
  ADD COLUMN request_origin VARCHAR(24) NOT NULL DEFAULT 'LEGACY_V1',
  ADD COLUMN pin_lookup_key_id VARCHAR(32) NULL,
  ADD COLUMN pin_lookup_hmac BINARY(32) NULL,
  ADD UNIQUE KEY uq_ta_device_pin_lookup
    (id_dispositivo, id_estacion, pin_lookup_key_id, pin_lookup_hmac);
```

New code sets `request_origin` explicitly (`LEGACY_V1`, `LECTOR_REQUEST`, `BIOMETRIC_ALERT`, or `MANAGER_DIRECT`). Existing rows retain the migration default and are not backfilled. Existing `punch_binding_state` and `linked_punch_event_uuid` remain intact. Terminal transitions clear only the lookup digest/key ID; they do not clear the bcrypt hash or binding/history fields required by existing ACK recovery. Issuance is serialized by the device-row lock and checks the candidate PIN digest against every retained active lookup key before returning it; the unique index is a final same-key collision guard.

For PIN-only failed-attempt auditing/rate control, a separate append-only table is proposed:

```sql
-- DRAFT ONLY — do not execute.
CREATE TABLE op_rh_v2_temporary_access_pin_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_dispositivo INT NOT NULL,
  id_estacion INT NOT NULL,
  validation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_fingerprint_key_id VARCHAR(32) NOT NULL,
  request_fingerprint BINARY(32) NOT NULL,
  outcome VARCHAR(24) NOT NULL,
  received_at_utc DATETIME(6) NOT NULL,
  UNIQUE KEY uq_ta_pin_attempt (id_dispositivo, validation_uuid),
  KEY ix_ta_pin_attempt_window (id_dispositivo, id_estacion, received_at_utc, outcome)
) ENGINE=InnoDB;
```

No PIN, PIN hash, worker ID, external reference, or attempted PIN digest is stored in this table. A keyed HMAC of canonical request content supports exact retry detection without persisting the submitted code. Proposed append-only triggers match the repository's raw-evidence protections; no trigger is created by this proposal.

The device limiter table specified in §17 is required; under the existing device-row lock, the API counts the last 60 seconds of this append-only audit; the third failure persists blocked_until_utc in a dedicated device limiter row and the lock expires at the server UTC timestamp. This is bounded by per-device admission controls, must be indexed and load-tested, and must not block ordinary biometric ingestion. If volume requires a counter table later, that is a separate design decision.

No foreign key is shown in this conceptual DDL because deployed identifier ownership and cascades must be verified. All audit rows use UTC server time. Existing data defaults to `LEGACY_V1`/NULL HMAC; no backfill, request rewrite, or PunchEvent mutation is allowed.

## 10. Authorization and transaction rules

1. Device-origin alert: authenticate credential and active device; derive physical station; verify request format and idempotency; persist OPEN alert and read it back. Never accept worker identity or station authority from the payload.
2. Human resolution: validate JWT/issuer/active user; resolve effective ACL and station scope; lock in the agreed order (device, alert/request, then current worker-device identity/coverage rows); verify actor station, device station, active worker identity, canonical locality mapping and any effective Comodines coverage; create/authorize one canonical request and link the alert atomically. Revalidate authorization under locks.
3. Direct issuance follows the same human, station, device, worker, and coverage checks; it uses the same canonical request writer and idempotency semantics.
4. PIN issue and request write commit together. A failed transaction returns no PIN and leaves no partially authorized request/alert transition. A committed response lost in transit is never reconstructed from the bcrypt hash.
5. PIN validation is serialized on the device and authorization; it atomically consumes exactly one request and writes `USED`, `successful_validation_uuid`, and `PENDING` binding. Existing PunchEvent and optional Level 2 sidecar plus `LINKED` binding retain their current shared transaction and immutable raw-event rules.
6. Errors, lock conflicts, stale scope, ambiguous identity, mismatched device, duplicate active request, or unknown effective coverage fail closed. They must not consume a different worker's authorization or increment another request's counter.

## 11. M11, offline, and attendance behavior

Temporary access only supplies a one-time identification/authorization to submit a raw attendance event. It is not a Gatekeeper bypass, shift assignment, early-entry exception, or attendance classification. Existing M11 values and policy versions remain authoritative at the event's logical date; J1/J2 decide classification under their current contracts. No evaluation or punch is fabricated from an alert.

PIN validation remains online-only. The Lector's durable PunchEvent queue remains unchanged: after a successful validation and local event capture, a network failure preserves and resends the same event UUID and the same request/validation binding. The API may accept the delayed event only under the existing binding and contract; it does not accept an unvalidated offline PIN or create an event from an alert.

## 12. Compatibility and coordinated rollout

V1.0 request creation, worker-reference validation, API administrative queue/action routes, PIN format/TTL, and current clients remain supported during transition. V1.1 adds the identity-free alert and direct supervisor flow and makes worker reference optional only for the PIN-only validation/event-binding path. BIOMETRIC ingestion is unchanged. Existing `request_uuid`, `validation_uuid`, `event_uuid`, and PENDING/LINKED semantics are preserved.

Recommended minimum sequence:

1. Approve this addendum, the PIN-only attempt/rate-limit semantics, canonical reason values, and whether Architecture Freeze needs a versioned addendum for the new alert entity. Obtain API, Portal3, and Lector sign-off; do not edit Freeze unilaterally.
2. Review exact DDL, MariaDB compatibility, append-only triggers, backup/rollback, device-first transaction/lock ordering, grants, query plan, PIN key management, and storage retention. Create no production schema until separately authorized.
3. Implement API backwards-compatibly with the new routes and fields behind default-off feature gates. Keep existing V1.0 routes operational. Add synthetic unit/integration, concurrency, lost-ACK, PIN collision, authorization, offline-queue and M11 regression tests.
4. Implement Portal3 UI using the existing visual system: persisted scoped reads; API-only writes; worker/device selection; reason; one-time PIN; pending alert count and resolution; no PIN configuration coupling.
5. Implement Lector: valid consecutive no-match counter/window/reset behavior; immediate online alert retry by UUID; server-ACK-only confirmation; non-blocking ready screen; PIN-only entry; Device Auth validation; unchanged durable event queue.
6. Deploy additive schema first only after approval; deploy API with gates off; verify read-only/schema and synthetic smoke checks; deploy Portal3 and Lector; test all origins in an authorized synthetic/preproduction setup; activate each gate separately after owner sign-off. Production remains a separate approval.

Rollback is coordinated, not a schema reversal: stop new alert/direct issuance; preserve additive tables/columns and all audit/history; cancel or let outstanding PINs expire under API; keep compatible API validation/ingestion until no PIN-only client or outstanding authorization depends on it. If restoring pre-V1.1 Lector/API, disable the new UI/gates and return to the existing V1.0 worker-reference flow only after all new-origin PINs are terminal. Do not drop tables/columns or run two writers. Raw punches are never deleted or rewritten.

## 13. Responsibilities and later file scope

### API (sole writer)

- Add alert intake, supervisor alert resolution/rejection/cancellation, direct authorization, PIN-only scoped lookup, and PIN-only attempt limiting.
- Extend `TemporaryAccessV2Controller.php`, `TemporaryAccessV2Service.php`, `index.php`, `IngestaPunchV2Controller.php`, and the OpenAPI/contract documentation only after approval.
- Add an additive migration and rollback/recovery documentation for alert storage, request-origin/lookup fields, and PIN attempt audit if approved.
- Preserve existing `punch_binding_state`/`linked_punch_event_uuid`, Device Auth, JWT/ACL, scope, audit, idempotency, and raw-event transaction.

### Portal3 (authorized human interface and persisted read)

- Add the buttons, alert queue/count, worker assignment/catalog, reason selection, direct generation, history, one-time display, and timeout handling in the existing PIN de acceso del personal section.
- Use the current authorized persisted-read path for queue/history and the API as the sole writer. Do not use the biometric configuration PIN and do not write grants, authorization rows, or PIN hashes directly.

### Lector (capture client)

- Implement valid consecutive no-match counting/reset, alert UUID and durable retry, ACK-sensitive Spanish message, non-blocking main screen, and six-digit-only input.
- Call Device Auth endpoints; never access MariaDB or choose worker identity for an unknown print. Keep offline PIN validation disabled and preserve the canonical event UUID/binding queue.

Expected future file families (exact paths must be confirmed in each repository during its implementation task):

- API: `index.php`, temporary-access controller/service, punch ingestion controller, OpenAPI, additive migrations, and focused API tests.
- Portal3: existing PIN-temporary-access page/controller/read model and API client; no implementation in this API proposal.
- Lector: biometric no-match event/counter, temporary PIN view-model/UI, API DTO/client and durable request retry; no implementation in this API proposal.

## 14. Acceptance criteria for a future authorized implementation

1. Existing V1.0 Device Auth, human JWT/ACL, station isolation, PIN configuration security, and all legacy clients pass unchanged.
2. Exactly three consecutive valid no-match captures in the approved time window create one ACKed alert; all excluded error cases create none; a recognized capture resets the streak.
3. Alert carries no worker identity or biometric material; duplicates are idempotent; open alerts do not block the Reader.
4. Only an in-scope active manager can resolve/reject/cancel; the selected real worker/device/current effective coverage is checked server-side; no fake identity is used.
5. Direct manager flow issues one PIN without a preceding alert and creates only one canonical authorization.
6. PIN-only validation succeeds without employee number, resolves one unique device/station-scoped active authorization, does not enumerate codes, survives exact ACK retry, and consumes once.
7. Collision tests prove two active six-digit PINs cannot be issued for the same device/station scope; PIN HMAC/Bcrypt/plaintext do not leak in reads/logs.
8. Wrong PIN attempts do not mutate/lock an unrelated authorization; the approved limiter and audit are atomic, durable and idempotent.
9. A matching `TEMPORARY_CODE` event uses the reference returned by validation, with request/validation binding revalidated by API; BIOMETRIC ingestion and raw immutability are unchanged.
10. M11 restrictions apply normally; unknown/invalid policy, station mapping, identity or coverage fails closed.
11. Offline alerts are not queued; offline PIN validation is rejected; already captured authorized PunchEvents retain their original event UUID and can follow the existing delayed-delivery binding.
12. Concurrency, lock release, rollback, duplicate request, lost ACK, alert expiry, PIN expiry, cancellation-vs-validation, and one-time display are verified in isolated MariaDB and HTTP tests before activation.

## 15. Decisions and approvals required

1. Approve/reject the dual-origin behavior and V1.1 contract revision across API, Portal3, and Lector.
2. The 60-second capture window is functionally approved; confirm its physical capture and reset semantics against the Reader matcher.
3. Approve the separate identity-free biometric-alert entity and its 30-minute lifetime, alert rate limit, retention, and whether it requires an Architecture Freeze revision/addendum. This proposal considers an architecture approval required before implementing the new durable alert object.
4. Approve the canonical reason values and whether `OTHER` is sufficient without free text.
5. Approve PIN-only HMAC/index fields, key ownership/rotation, unique collision policy, and same-device issuance serialization.
6. Approve the implementation details of the approved PIN-only three-invalid-attempt/60-second device limiter. This intentionally avoids incrementing/locking any worker authorization when an entered code cannot be mapped; its shared-device denial-of-service risk must be accepted or a different non-identifying mechanism approved.
7. Approve the V1.1 validation response semantics, generic non-enumerating errors, and the returned canonical reference and existing `TEMPORARY_CODE` ingestion contract.
8. Confirm Portal3's existing persisted-read source and API's sole-writer status remain the approved arrangement; no M08 SQL writer cutover is included.
9. Approve retention, grants, DDL/triggers, migration window, feature-gate names/defaults, rollout, and rollback in a later operational task.

## 16. Governance statement

This draft changes no approved contract, Architecture Freeze, code, database, permission, Portal3, or Lector artifact. No tests, SQL, grants, migration, or deployment are performed by this contract-only task. Implementation must wait for explicit owner approval and cross-project review; if Freeze approval is required, implement only after the versioned architecture change is approved and published identically to API and Lector.

## 17. V1.1 candidate — decisions and operational boundaries

**Status: CANDIDATE — cross-project and architecture approval pending.** Functional decisions approved: 60-second biometric streak; 30-minute alert; three wrong PIN-only submissions within 60 seconds cause a 60-second device-only PIN-validation block. V1.0 per-authorization three-failure behavior remains unchanged on the legacy worker-reference path. A device shared by several people can suffer a short denial of PIN service; biometrics and the separate administrative PIN remain available.

Each physical capture requires finger removal and a new capture cycle; repeated SDK callbacks count once. After the third capture reset the streak; group UUID and capture UUIDs prevent duplicates. Restart, expiration, recognition, unavailable catalog or capture fault resets the streak. The three unknown prints need not belong to one person. Alerts are online only; no deferred alert queue or resend after restart. Server time determines receipt and expiration; the server-issued freshness challenge in §19 bounds delayed first delivery.

Owner-approved limits: 5 active authorizations per device, 10 new issuances per device per 10 minutes, with a proposed bound of five CSPRNG collision retries before a generic temporary failure. These limits are API-controlled; exact retries do not count. Do not cancel existing authorizations to free capacity. Enforce in the same device lock and count active V1.0 and V1.1 authorizations, including key rotation. V1.0 active PINs lacking HMAC cannot be collision checked without a bounded bcrypt comparison; either compare all active bcrypt hashes under lock (respecting the cap) or defer V1.1 issuance until they expire. Never assume uniqueness across legacy PINs. HMAC lookup, request fingerprint and raw integrity keys are independent domain-separated secrets with independent key IDs; retain old lookup keys until all corresponding active PINs are terminal, and revoke before retiring a compromised key.

Owner-approved initial retention: alerts 90 days after terminal state, PIN attempt records 30 days; preserve records required by audit, outstanding operations, security controls, legal holds and referential integrity. No automatic deletion until explicitly approved; immutable audit and applicable hold requirements prevail. Admission limits and volume monitoring are required.

Independently disabled gates: biometric alerts, direct issuance, PIN-only validation. Turning off issuance and alerts must leave biometric ingestion operational. Preserve PIN-only validation and compatible binding processing while existing V1.1 authorizations and durable event queues drain; then disable PIN-only after reconciliation. A rollback must retain the binding-safe writer; do not restore vulnerable old ingestion. Never delete schema or history.

```sql
-- DRAFT ONLY, MariaDB 10.11.19 target; schema, grants and lock impact unverified.
CREATE TABLE op_rh_v2_temporary_access_pin_device_limit (
 id_dispositivo INT NOT NULL PRIMARY KEY,
 id_estacion INT NOT NULL,
 blocked_until_utc DATETIME(6) NULL,
 updated_at_utc DATETIME(6) NOT NULL
) ENGINE=InnoDB;
```
The transaction locks device first, then limiter, and atomically checks retry UUID before counting or changing the block. Failed and successful retries retain their original result and never count twice. Successful ACK replay returns the exact originally resolved canonical reference from the USED authorization, after rechecking device and PIN, without extending expiry or re-consuming.

## 18. Direct issuance sequence

```mermaid
sequenceDiagram
 actor Worker as Colaborador
 participant Portal as Portal3
 participant API as API
 participant Reader as Lector
 Worker->>Portal: Solicita apoyo presencial al encargado
 Portal->>API: Emisión directa con trabajador, dispositivo y motivo
 API->>API: Verifica identidad, permisos, alcance y unicidad
 API-->>Portal: PIN visible una sola vez
 Portal-->>Worker: Encargado entrega el PIN
 Worker->>Reader: Introduce seis dígitos
 Reader->>API: PIN y validation_uuid mediante Device Auth
 API-->>Reader: Contexto canónico de la autorización
 Reader->>API: PunchEvent vigente con contexto y UUID originales
```

Implementation requires cross-project and architectural approval, plus isolated verification of device identity, DDL and locking on MariaDB 10.11.19.

## 19. Online signed challenge and alert creation

**Challenge operation:** `POST /api/v2/temporary-access/biometric-alerts/challenge`, JSON `{ "alert_uuid": "<uuid-v4>" }`, with Device Auth. After the third qualifying capture, Lector makes this request for that UUID. The API resolves device and physical station and returns `200 { "status":"ALERT_CHALLENGE_ISSUED", "alert_uuid":"<uuid-v4>", "freshness_token":"<opaque-signed-token>", "issued_at_utc":"<server-utc>", "expires_at_utc":"<server-utc-plus-at-most-30s>" }`, `Cache-Control: no-store`. Tokens are not stored or logged. Rate-limit challenge issuance and alert creation per authenticated device using independently configurable server-side limits; proposed initial limits 10 challenges and 10 new alerts per device per 60 seconds, applied atomically, with `429 ALERT_RATE_LIMITED`. Exact persisted-alert replay does not count as a new alert. Rate-limit storage is required; a challenge-specific table is not.

Token V1 is a canonical unambiguous serialization of `version=1`, `purpose=CREATE_BIOMETRIC_ALERT`, authenticated device ID, server-resolved station ID, alert UUID, UTC issued-at and expires-at, and key ID, signed HMAC-SHA-256 with a dedicated protected versioned key, distinct from JWT, Device Auth, PIN lookup, request fingerprints and PunchEvent integrity. Exactly 30 seconds maximum; use server time, constant-time signature comparison, reject unknown version/purpose/key, future issuance, bad encoding, inactive credential, station change and expiry. Device Auth remains mandatory. The signature proves only freshness and authenticated operation context, not sensor captures or common identity of the three unknown people. Key rotation retains older verification keys until all issued challenges expire; compromise revokes the affected key. No secrets appear in the repository.

**Alert POST:** `POST /api/v2/temporary-access/biometric-alerts` includes the same UUID, signed token, attempt-group UUID, three unique capture UUIDs and elapsed duration. Under device-first lock, authenticate and resolve scope; first look up `(device, alert_uuid)` using its unique index. If a row exists, compare its immutable canonical payload fingerprint and exact device/station context: exact replay returns stored status/timestamps even after token expiry and never reopens a terminal alert; differing payload is `409 IDEMPOTENCY_CONFLICT`. Treat the token as transport proof, excluded from the payload fingerprint. For a missing row, verify token signature, binding and expiry before insertion; expired token returns `400 ALERT_CHALLENGE_EXPIRED` without writing. The unique device/alert UUID and device/attempt-group UUID serialize duplicates; unique linked request plus alert row locking ensure one authorization per alert. Concurrent duplicate inserts read back and compare the winning row. Alert expires 30 minutes after first server acceptance, never extended on replay.

Stateless token plus alert UNIQUE constraints is sufficient: no challenge table is needed to prevent a challenge producing multiple alerts, because its signed UUID is fixed and insertion is unique. Rate-limit state and audit remain persistent. No challenge renewal for the same attempt after the immediate operation ends; no local offline alert queue or resend after restart. Device time is never temporal authority. Exact lost-ACK retry uses same UUID/context; client retries only during the immediate online operation, at most 30 seconds on monotonic timer. If connection fails, display that the request was not confirmed and direct the person to the supervisor. Existing biometric offline queue and already authorized delayed temporary punches remain untouched.

## 20. Approved coexistence and PIN limiter

**B01 — issuing/replacement:** lock the device first; expire applicable records, check idempotency before any capacity change, then lock the worker/device authorizations in stable ID order. V1.0 may replace a same-worker/device V1.0 PENDING or AUTHORIZED request in a single transaction; the replacement and its cancellation roll back together if the new operation fails. A V1.0 request must never automatically cancel a V1.1 authorization. V1.1 never automatically cancels an active authorization: an incompatible authorization yields `409 ACTIVE_AUTHORIZATION_CONFLICT`, preserving it, and the authorized manager may explicitly cancel with a separately audited station/device-scoped operation. USED is never cancelled, and linked punches are never changed. Apply maximum five active authorizations and ten new PIN emissions per rolling ten minutes under the same device lock across both versions. A V1.0 replacement counts when a new PIN is emitted, not on an identical request replay. A capacity rejection is `429 TEMPORARY_ACCESS_CAPACITY_LIMIT` with `Retry-After` where known; legacy clients receive the documented non-success response and must not infer success. This is an explicit V1.0 security/compatibility extension requiring coordinated approval, not existing behavior.

**Cross-version PIN collisions:** all V1.0 and V1.1 emission paths check a new random PIN against bcrypt hashes of every active authorization for the device, across every lookup-key generation, under that same lock; compare also indexed HMACs as appropriate. Retry generation on collision; bounded five attempts then fail closed with `503 TEMPORARY_PIN_UNAVAILABLE`. Never recover or invent historical plaintext. A malformed/unverifiable active hash or exceeding configured bounded set fails closed. Key rotation uses an independent protected lookup HMAC key, issues with the active key and retains older keys until authorizations and idempotent recovery cease to need them. Compromise revokes affected active codes only; previously USED/PENDING bindings remain valid for delayed event delivery.

**B02 — shared limit:** Device Auth precedes the transaction. Lock order is device row, shared limiter row, applicable identity rows in stable primary-key order, then authorization/attempt rows in stable primary-key order. Verify successful `validation_uuid` replay and exact original device, station, worker context and PIN before enforcing a current block; it must recover a prior success without another consumption. An exact failed replay is resolved from its persisted keyed fingerprint without counting again; divergent UUID reuse yields 409. For a new attempt, a current `blocked_until_utc > server_now` produces `429 PIN_INPUT_RATE_LIMITED` and `Retry-After` without recording another failure or extending the block. Three incorrect attempts across V1.0 and V1.1 in the preceding 60 seconds atomically set a 60-second block. V1.0 additionally increments its per-authorization counter and retains its terminal LOCKED behavior. PIN-only failures cannot identify an authorization and never penalize one. The limiter affects neither biometric capture, biometric administration, nor delivery of already authorized PunchEvents. Store no PIN or hash of an incorrect PIN in logs or metadata; use a protected keyed request fingerprint solely for idempotency. Persistence and locking are mandatory across PHP processes and restarts. This is an approved functional extension to V1.0 security; reconcile the new 429 with older Lector behavior before activation.

## 21. Rollout, retention and acceptance additions

Keep independent default-off gates for new alerts, direct emission and PIN-only validation. Deactivate new alert and direct issuance first, retain compatible validation until existing codes expire and retain the secure binding-aware PunchEvent writer while already-authorized queues drain; never block biometric ingestion as ordinary PIN rollback. Do not restore the old vulnerable writer or drop schema/history. Retain terminal alerts at least 90 days and PIN-attempt evidence at least 30 days; no automatic purge without separate approval, legal hold checks, pending-operation reconciliation and referential-integrity review.

Acceptance includes concurrent V1.0/V1.1 issue and bcrypt collision in both directions and during key rotation; atomic V1.0 replacement rollback; V1.0 cannot cancel V1.1; explicit scoped cancel; capacity and exact replay; cross-version alternating failed attempts, stable 60-second block without extension, successful lost-ACK recovery during block; challenge tampering, wrong device/station/UUID, expired new alert, exact replay after expiry, duplicate simultaneous POST, terminal state, lost ACK and no offline resend; independent gates and preservation of biometric queue, M11 and delayed PENDING/LINKED punches. Test real API/reader/Portal interoperability and MariaDB 10.11.19 isolated before any authorized activation.

## 22. Proposed persistent rate-limit schema

```sql
-- DRAFT ONLY; MariaDB 10.11.19 target, isolated verification required.
CREATE TABLE op_rh_v2_temporary_access_device_rate_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_dispositivo INT NOT NULL,
  operation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind VARCHAR(24) NOT NULL,
  recorded_at_utc DATETIME(6) NOT NULL,
  UNIQUE KEY uq_rate_operation (id_dispositivo, kind, operation_uuid),
  KEY ix_rate_window (id_dispositivo, kind, recorded_at_utc)
) ENGINE=InnoDB;
```
Kinds `CHALLENGE`, `ALERT` and `PIN_ISSUE` count server-accepted operations; challenge and alert rate counters remain independent, as do PIN issuance limits. Device-row locking makes bounded rolling-window checks and insertion atomic; idempotent alert and issuance replay is checked first. Challenge issuance is a fresh operation UUID and may return a new challenge only during the same live immediate operation; client must not refresh a challenge after offline recovery or restart. No challenge token or PIN is stored in rate events. Retention/cleanup must preserve active windows and audit requirements; no automatic purge is authorized. Cross-project review must approve numeric challenge/alert limits, proposed at 10 each per 60 seconds.

## 23. Focused revision — composite administrative alert identity

The canonical alert identity is `(id_dispositivo, alert_uuid)`; the proposed `uq_ta_alert_uuid_device` UNIQUE constraint remains unchanged. The administrative routes are `POST /api/v2/temporary-access/biometric-alerts/{device_id}/{alert_uuid}/authorize`, `.../{device_id}/{alert_uuid}/reject`, and `.../{device_id}/{alert_uuid}/cancel`. Any future individual administrative lookup or resolution MUST use both components; no route may identify an individual alert using only alert_uuid. Physical station is an authorization property, not a substitute for device identity. Never select the first match.

Portal3 persisted queue/history reads return both `id_dispositivo` and `alert_uuid`; its controller, service and JavaScript carry both unchanged. A client-supplied device_id only selects a candidate and grants no authority. API authenticates the human actor and checks permissions, resolves the pair uniquely, verifies the alert/device/physical-station relationship and current station scope, rechecks selected worker eligibility and effective coverage, then locks device and the exact alert in the prescribed order. Out-of-scope and missing identifiers follow the same non-enumerating response policy. Resolve and link the canonical request transactionally with audit; concurrent actions on the same pair produce at most one authorization. Portal3 remains SQL reader and API remains the sole authorized administrative writer; do not enable `CHECADOR_M08_HUMAN_WRITER=PORTAL3`.

Required isolated acceptance: (1) two devices in one station using the same UUID; (2) two devices in different stations using the same UUID; (3) authorize, (4) reject, and (5) cancel one pair without changing the other; (6) reject nonexistent pair; (7) reject unauthorized cross-station action; (8) tampered device_id grants no scope; (9) concurrent authorization yields at most one linked request; (10) Lector retries preserve the existing Device Auth and original idempotency. Reader creation, signed challenge and validation routes are unchanged.
