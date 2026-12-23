# CHECADOR V2 — Attendance Source Policy History Addendum V1.0

**Date:** 2026-12-30<br>
**Applies to:** `CHECADOR_V2_REMOTE_SOURCE_POLICY_ADMIN_CONTRACT_V1.0.md`<br>
**Scope:** Exact JSON projection for `history[]`, `effective_policy`, and POST `data.policy`.

All numeric identifiers, approval references, and dates in the examples are synthetic; no live personnel or policy record is represented.

This addendum is portable for attachment to Portal3. It was checked against API `RemoteSourcePolicyAdminService` and the Portal3 candidate worktree based on `origin/work` commit `d76043fa` on 2026-12-30. The Portal3 client/modal additions in that worktree remain uncommitted. It does not authorize deployment or database changes.

## 1. GET response shape

`GET /api/v2/attendance-source-policies?worker_id=900001&workplace_id=900002&effective_date=2026-12-31` returns HTTP 200:

```json
{
  "status": "success",
  "data": {
    "worker_id": 900001,
    "workplace_id": 900002,
    "effective_date": "2026-12-31",
    "status": "ACTIVE",
    "effective_policy": {
      "id": "990012",
      "policy_ref": "1111111111111111111111111111111111111111111111111111111111111111",
      "id_personal": 900001,
      "workplace_id": 900002,
      "policy_version": 2,
      "effective_from_local_date": "2026-12-31",
      "source_mode": "MIXED",
      "policy_state": "ACTIVE",
      "approved_by_user_id": 900003,
      "approval_ref": "SYNTHETIC-APPROVAL-002",
      "reason": "Cobertura remota aprobada para el periodo",
      "created_at_utc": "2026-12-30 15:30:00.123456"
    },
    "effective_source_mode": "MIXED",
    "history": [
      {
        "id": "990011",
        "policy_ref": "2222222222222222222222222222222222222222222222222222222222222222",
        "id_personal": 900001,
        "workplace_id": 900002,
        "policy_version": 1,
        "effective_from_local_date": "2026-12-30",
        "source_mode": "BIOMETRIC_ONLY",
        "policy_state": "ACTIVE",
        "approved_by_user_id": 900003,
        "approval_ref": "SYNTHETIC-APPROVAL-001",
        "reason": "Modalidad biométrica aprobada",
        "created_at_utc": "2026-12-29 20:10:00.000000"
      },
      {
        "id": "990012",
        "policy_ref": "1111111111111111111111111111111111111111111111111111111111111111",
        "id_personal": 900001,
        "workplace_id": 900002,
        "policy_version": 2,
        "effective_from_local_date": "2026-12-31",
        "source_mode": "MIXED",
        "policy_state": "ACTIVE",
        "approved_by_user_id": 900003,
        "approval_ref": "SYNTHETIC-APPROVAL-002",
        "reason": "Cobertura remota aprobada para el periodo",
        "created_at_utc": "2026-12-30 15:30:00.123456"
      }
    ],
    "history_limit": 100,
    "history_may_be_truncated": false
  }
}
```

Every history element has exactly these keys. `effective_policy`, when non-null, has the same shape as one history element. POST `data.policy` also has the same shape.

The GET `data` object uses these top-level types: `worker_id` and `workplace_id` are JSON integers; `effective_date` is a `YYYY-MM-DD` string; `status` is `NO_EFFECTIVE_POLICY`, `ACTIVE`, or `REVOKED`; `effective_policy` is an item or `null`; `effective_source_mode` is one of the three modality strings or `null`; `history` is an array; `history_limit` is an integer; `history_may_be_truncated` is a boolean. An empty history is `[]`, not `null`.

| Field | JSON type | Nullable | Meaning |
| :--- | :--- | :---: | :--- |
| `id` | string, decimal digits | no | Internal `BIGINT UNSIGNED` row identifier; kept as a string to preserve precision. |
| `policy_ref` | string, 64 lowercase hex characters | no | Opaque SHA-256 idempotency reference. The raw idempotency key is not returned or stored. |
| `id_personal` | integer | no | Canonical RH worker id. |
| `workplace_id` | integer | no | Canonical locality id. |
| `policy_version` | integer | no | Monotonically appended version within the worker/locality pair. |
| `effective_from_local_date` | string, `YYYY-MM-DD` | no | First local calendar date for the version. |
| `source_mode` | string enum | no | `BIOMETRIC_ONLY`, `REMOTE_ONLY`, or `MIXED`. |
| `policy_state` | string enum | no | `ACTIVE` or `REVOKED`. Older base-schema rows are projected as `ACTIVE`. |
| `approved_by_user_id` | integer | no | Administrative actor resolved by the API from the validated JWT. |
| `approval_ref` | string | no | Approval reference recorded with the version. |
| `reason` | string | no | Administrative reason recorded with the version. |
| `created_at_utc` | string, `YYYY-MM-DD HH:MM:SS.ffffff` | no | Database creation timestamp in UTC; the value has no `Z` suffix. |

The API casts the SQL values in this projection explicitly. No `autorizacion_json`, JWT, HMAC key, nonce, Telegram data, biometric template, or raw request body is included. `reason` is an administrative note and must not contain credentials or biometric data.

## 2. Ordering, effective date, future changes, and truncation

- `history` is ordered oldest to newest by `effective_from_local_date`, then `policy_version`.
- `effective_policy` is the newest history row whose effective date is on or before the requested `effective_date`; it is `null` when no row is effective.
- A new version must be prospective in the locality's timezone and later than the latest recorded version. The API appends a row and never edits a previous version.
- The service reads at most 100 newest database rows and reverses that bounded result for display. If 100 rows are returned, `history_may_be_truncated` is `true`; those rows are the newest 100, not the oldest 100. Below 100 it is `false`. The API currently defines no cursor or pagination token for this endpoint.
- `history_limit` is always integer `100`; `history_may_be_truncated` is always boolean.

## 3. Revocation

`REVOKE` appends a `REVOKED` version and has no `source_mode` in its request. The history element retains the prior source mode as the recorded modality at revocation time. When that row is effective, top-level `status` is `REVOKED` and `effective_source_mode` is `null`. A later `SET_MODE` appends a new `ACTIVE` version.

The API migration `2026_12_22_000002_add_remote_source_policy_revocation_state.sql` remains optional and is not installed in the local database. Until that schema is separately authorized and installed, POST `REVOKE` returns `SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED`; existing rows are still projected with `policy_state: "ACTIVE"`.

## 4. POST request validation

- `worker_id` and `workplace_id` are positive JSON integers. `action` is exactly `SET_MODE` or `REVOKE`.
- `SET_MODE` requires `source_mode` as `BIOMETRIC_ONLY`, `REMOTE_ONLY`, or `MIXED`. `REVOKE` must omit `source_mode`.
- `effective_from_local_date` is a valid `YYYY-MM-DD` civil date. It must be later than the current date at the workplace and later than the latest version.
- `approval_ref` is 8–80 ASCII characters matching `[A-Za-z0-9._:/-]`.
- `reason` is 5–500 characters after trimming. It is a business justification and must not contain credentials or biometric data.
- `Idempotency-Key` matches `[A-Za-z0-9._:-]{1,64}`. Portal3's modal generates 48 lowercase hex characters, which fit this API limit.
- POST requires a valid Portal3 Bearer JWT, `X-Correlation-ID`, a 10-digit Unix timestamp within 60 seconds, a 32-character lowercase-hex nonce, and a 64-character lowercase-hex HMAC-SHA256 signature. The raw key and signature are not returned in the response.

## 5. Synthetic POST examples

The first example schedules a mode change. Header values are deliberately synthetic and are not executable credentials; the displayed signature does not authenticate.

```http
POST /api/v2/attendance-source-policies HTTP/1.1
Host: api.example.invalid
Authorization: Bearer <JWT_SINTETICO_NO_UTILIZABLE>
Content-Type: application/json
Idempotency-Key: portal3.policy.synthetic.01
X-Correlation-ID: 00000000-0000-4000-8000-000000000001
X-Portal-Service-Timestamp: 1800000000
X-Portal-Service-Nonce: 0123456789abcdef0123456789abcdef
X-Portal-Service-Signature: 0000000000000000000000000000000000000000000000000000000000000000

{
  "action": "SET_MODE",
  "worker_id": 900001,
  "workplace_id": 900002,
  "source_mode": "MIXED",
  "effective_from_local_date": "2026-12-31",
  "approval_ref": "SYNTHETIC-APPROVAL-003",
  "reason": "Cobertura remota aprobada para el nuevo periodo"
}
```

Synthetic first-write response, HTTP 201:

```json
{
  "status": "success",
  "data": {
    "policy": {
      "id": "990013",
      "policy_ref": "3333333333333333333333333333333333333333333333333333333333333333",
      "id_personal": 900001,
      "workplace_id": 900002,
      "policy_version": 3,
      "effective_from_local_date": "2026-12-31",
      "source_mode": "MIXED",
      "policy_state": "ACTIVE",
      "approved_by_user_id": 900003,
      "approval_ref": "SYNTHETIC-APPROVAL-003",
      "reason": "Cobertura remota aprobada para el nuevo periodo",
      "created_at_utc": "2026-12-30 15:40:00.000000"
    },
    "idempotent_replay": false
  }
}
```

The revocation request has the same transport headers, a new idempotency key/nonce/correlation id, and this body shape:

```json
{
  "action": "REVOKE",
  "worker_id": 900001,
  "workplace_id": 900002,
  "effective_from_local_date": "2027-01-01",
  "approval_ref": "SYNTHETIC-APPROVAL-004",
  "reason": "Se revoca la modalidad por cambio documentado"
}
```

Its successful `data.policy` has the same fields, `policy_state: "REVOKED"`, and the previously active `source_mode`. It returns HTTP 201 for a new row and HTTP 200 for an exact idempotent replay.

## 6. Production transport gates

The Portal3 policy client uses the separate production gate `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED`, the HTTPS base `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL`, and the dedicated secret `CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`. The API requires `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED=1` and `PORTAL_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`. All gates remain off unless explicitly set to `1`; production and preproduction HMAC secrets are separate from the local key.
