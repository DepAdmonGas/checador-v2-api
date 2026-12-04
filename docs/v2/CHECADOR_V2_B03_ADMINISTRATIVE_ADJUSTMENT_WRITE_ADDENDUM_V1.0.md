# Checador V2 — B03 Administrative Adjustment Write API Addendum V1.0

Status: implementation addendum authorized for the narrow authenticated adjustment façade. Architecture Freeze and the M06 master/revision writer remain unchanged.

## Boundary

`POST /api/v2/administrative-adjustments` exposes only the existing `AdministrativeEvaluationService::createAdjustmentRevision()` writer. It does not create or change M06 master records, revisions, raw punches, scheduled shifts, J1 pairings, or J2 calculations. The existing GET routes remain read projections.

The caller must present a valid Portal3 JWT, the existing `editar` permission for module `checador-v2-ajustes`, and station scope resolved by the existing institutional scope service. The actor ID is taken only from the validated JWT context and is recorded as creator and confirmer. The API does not relate the user to a personnel ID.

## Request

Required header: `Idempotency-Key` (1–64 printable characters).

Required JSON fields: `operation`, `worker_id`, `workplace_id`, `work_date` (`YYYY-MM-DD`), `journey_id`, `calculation_revision_id`, and non-empty `reason` (maximum 2,000 bytes). The shift and calculation must be the exact canonical worker/workplace/date tuple and the calculation must be the latest revision.

Supported operations:

- `MISSING_ENTRY` / `MISSING_EXIT`: records an administrative `OVERRIDE_STATUS`; it does not create a physical event, interpreted timestamp, pairing, or worked time.
- `CORRECTION`: requires `previous_adjustment_uuid` and exactly one interpreted UTC timestamp (`interpreted_entry_at_utc` or `interpreted_exit_at_utc`). The time is administrative interpretation only.
- `REVOCATION`: requires `previous_adjustment_uuid`; the current active revision is retained in history and a `CANCELLED` revision is appended.

All corrections and revocations must reference the active latest revision of the same adjustment lineage and exact shift/calculation. The adjustment write and its administrative evaluation/link are committed or rolled back together. Human absence remains gated; this façade never authorizes FALTA.

## Idempotency and response

The physical adjustment UUID is derived from the authenticated actor and idempotency key and protected by the existing unique key. A replay of identical data returns HTTP 200 with `idempotent_replay=true`; reuse with different data returns HTTP 409 `IDEMPOTENCY_CONFLICT`. New writes return HTTP 201 with `adjustment_uuid`, `logical_adjustment_uuid`, `revision_number`, `adjustment_status`, and the linked administrative evaluation ID/status when available.

Errors: 401 unauthenticated; 403 permission or station scope denied; 400 malformed request; 404 canonical shift/calculation or active predecessor not found; 409 stale revision, conflicting active omission, or idempotency conflict; 500 internal persistence/evaluation failure. A failed evaluation rolls back the adjustment as well.

## Portal3 projection

Portal3 can read the appended lineage and linked evaluations using the existing `GET /api/v2/administrative-adjustments` and `GET /api/v2/administrative-adjustments/{uuid}` routes. It must present an omission as an administrative adjustment, not as a raw punch or verified physical time. Current derived status comes from the latest administrative evaluation; historical revisions remain auditable through the detail route.
