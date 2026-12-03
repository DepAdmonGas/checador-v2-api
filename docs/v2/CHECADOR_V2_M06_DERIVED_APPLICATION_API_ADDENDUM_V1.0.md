# CHECADOR V2 — M06 Derived Applications API Addendum V1.0

**Status:** APPROVED — owner authorization recorded 2026-12-02
**Scope:** Derived incidence-to-scheduled-shift applications and their existing administrative evaluation
**Base contracts:** `CHECADOR_V2_ADMINISTRATIVE_INCIDENCES_CONTRACT_V1.0.md`, `CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md`, and `CHECADOR_V2_M06_PORTAL3_SQL_FULL_LIFECYCLE_ADDENDUM_V1.0.md`
**Architecture Freeze:** unchanged

## 1. Responsibility boundary

Portal3 remains the sole administrative SQL writer for `op_rh_v2_incidencias_maestro` and `op_rh_v2_incidencias_revisiones`, including creation, revision, resolution, authorization, rejection, and revocation. API does not create, update, or delete those records. The six administrative API POST routes remain closed.

API is authorized to materialize the derived rows in `op_rh_v2_incidencias_aplicaciones` during its existing canonical administrative evaluation of an eligible scheduled shift. This is a derived application operation, not an additional M06 lifecycle writer. API must not create an incidence, authorize it, change its current revision, or alter its administrative history.

## 2. Eligibility and scope

For the evaluated worker, canonical workplace, and local work date, API may apply only a master whose current projection is `ACTIVE` and whose current revision (`revision_numero = revision_actual`) is `ACTIVE` and records an approving actor. The inclusive local date range must cover the shift.

- `WORKER` applies worker-wide across the date range.
- `WORKPLACE` applies only when the master `id_estacion` equals the scheduled shift's canonical workplace.
- `SCHEDULED_SHIFT` or an unknown scope cannot be widened to worker or workplace scope. Where the current schema cannot bind it to the exact shift, evaluation fails closed without creating an application.
- Non-`SCHEDULED` shifts do not receive an application through this operation.

The evaluated P2 calculation and the scheduled shift must agree on worker, workplace, and local date. Invalid or unapproved current `ACTIVE` state fails closed.

## 3. Transaction, idempotency, and history

Application materialization runs on the same connection and in the same transaction as the existing administrative evaluation. The service locks applicable current master/revision rows in stable order, checks the existing unique identity `(id_jornada_programada, id_incidencia_revision)`, inserts only when absent, and verifies the persisted application before committing the evaluation.

Repeated evaluation reuses the same application row and existing evaluation fingerprint when inputs are unchanged. The API does not update or delete application history. A superseded, rejected, cancelled, revoked, or otherwise non-current revision is not eligible for a new evaluation; existing applications and evaluations remain intact as historical evidence and are excluded from the current evaluation by current-revision/status selection.

## 4. Decision boundary

This addendum does not authorize Portal3 to write application rows. It does not authorize new administrative decisions, automatic `FALTA`, changes to J1/J2, payroll effects, schema changes, new endpoints, or changes to Architecture Freeze. Existing human authorization and fail-closed rules for administrative absence remain in force.

The existing unique index on `(id_jornada_programada, id_incidencia_revision)` is reused; no migration or new table is required.
