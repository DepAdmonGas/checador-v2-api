# CHECADOR V2 — API/Portal3 Coordinated Transport Addendum V1.0

**Status:** Authorized coordination record for Prompt 08/10
**Date:** 2026-12-07
**Applies to:** API/Motor, Portal3, MariaDB
**Architecture Freeze:** unchanged; SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`

## 1. Ownership and transport

The transport remains `Lector → API/Motor → MariaDB → Portal3`. MariaDB is the canonical store. Portal3 uses institutional SQL for the administrative operations expressly assigned to it and reads persisted daily/weekly projections. No new Portal3-to-API HTTP transport is introduced.

API/Motor owns ingestion, technical evaluation, J1/J2/Level 2, derived incidence applications, and the automatic journey batch. Portal3 owns the M06 master and revision writer, the M11 policy writer after the API cut, and the existing authorized M03 schedule writer. No second writer may be activated for the same operation.

## 2. M11 writer cut

`POST /api/v2/attendance-policies` is closed with HTTP 410 `M11_WRITER_TRANSFERRED` only when `CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1`. The API GET route remains available for existing consumers. The API engine continues reading versioned M11 policy rows. Portal3 SQL writes require both `CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1` and `CHECADOR_M11_SQL_WRITER_ENABLED=1`, plus the existing authenticated session, CSRF, effective ACL, station scope, prospective effective date, optimistic/current-version checks, transaction, idempotency, audit, and readback. Both writers must never be enabled simultaneously.

Portal3 appends to `op_rh_v2_attendance_policy_versions` and its existing M11 audit. It does not update/delete old policy versions or initialize real station policy during this implementation.

## 3. M06 and derived effects

Portal3 remains the sole writer of `op_rh_v2_incidencias_maestro` and `op_rh_v2_incidencias_revisiones`. The six API M06 mutation routes remain closed. The API/Motor may materialize/reconcile derived applications and append administrative evaluations through the existing canonical evaluator. Portal3 does not insert or update `op_rh_v2_incidencias_aplicaciones`, J1, J2, Level 2, or raw punches.

Daily and weekly reads reuse Portal3 C01/C02 SQL projection services. They may expose only the current persisted calculation/evaluation, current applicable incidence revision and application, referenced M11 policy, factual deltas, raw-punch references, and provisional/final status. An ACTIVE master/revision alone is not proof of an applied effect. Revoked, superseded, stale, out-of-scope, or mismatched applications are not projected as current. Portal3 performs no attendance calculation.

Canonical derived administrative states include `AUTHORIZED_LATENESS_APPLIED`, `EARLY_DEPARTURE_AUTHORIZED`, `OFFICIAL_MISSION_APPLIED`, and the existing full-day `VACATION_APPLIED`, `PERMISSION_APPLIED`, or `DISABILITY_APPLIED` where eligibility is satisfied. Factual entry/exit times and J2 seconds remain unchanged; mission/absence does not create presence or worked time. Revocation/correction is reconciled by the existing batch and preserves append-only history.

## 4. Human FALTA boundary

Technical eligibility remains API/Motor-owned. An automatic process never confirms FALTA. Current B01 human confirmation uses the authenticated Direction actor, effective ACL `checador-v2-incidencias-autorizacion.editar`, station scope, explicit reason, current calculation reference, Level 2 `VERIFIED`, no applicable punches/adjustments, an atomic evaluator transaction, actor/position snapshot, append-only evaluation, and actor-scoped idempotency hash.

The existing B01 evaluation row combines the technical evaluation result (`estado_evaluacion`) and human decision (`estado_revision_humana`) in one immutable record. There is no independent SQL decision record/service in the current schema. Therefore this release does not create a Portal3 writer that fabricates or re-evaluates `FALTA`; the established API/Motor B01 path remains the only authorized confirmation route pending a separately authorized persistence boundary. Portal3 keeps the operation unavailable rather than bypassing the engine or writing a competing evaluation. Historical unattributed rows remain NULL and are not backfilled.

## 5. Scheduling and rest

Ordinary future scheduling remains in the existing Portal3 SQL writer with Encargado ACL and station scope. Retrospective exception edits require active Direction position 13, effective permission `checador.programacion.excepcion_descanso.editar`, station scope, reason, expected version, transactional audit and idempotent replay. A schedule exception does not itself authorize work on a rest day. The existing technical engine remains responsible for classifying such punches; unsupported rest-work decisions remain pending review and do not invent hours.

The API M03 writer remains disabled unless its existing `CHECADOR_M03_API_ASSIGNMENT_WRITES_ENABLED` gate is explicitly enabled. Production cutover must keep that gate closed while Portal3 is the active schedule writer.

## 6. Data and schema constraints

No new table or migration is introduced by this addendum. The approved forward migrations from 2026-12-07 are retained and must be preflighted before installation. B01 partial repair is additive-only per the existing partial-repair SQL; it must first inspect each column and the unique index, preserve existing columns and historical NULLs, and must not run the complete B01 migration over an already-partial schema. No Plesk SQL or grants are authorized here.

## 7. Permissions and release order

Portal3 needs SELECT for canonical identity/scope, schedules, M11 policy/audit readback, raw-punch read views, J1/J2/Level 2/evaluation, and M06 read projection; INSERT for append-only M11 policy/audit, M06 master/revisions, ordinary schedule/audit, and existing administrative operations explicitly owned by Portal3. It must not receive writes to raw punches, J1, J2, Level 2, derived incidence applications, or administrative evaluations for the blocked SQL FALTA path. M06 revision history has no UPDATE/DELETE grant. API/batch retain only the existing engine and derived-result privileges; API policy-version INSERT is removed only after the coordinated cut and privilege review. No grants are executed by this addendum.

Deployment must first verify schema/ACL and take read-only snapshots; close and verify the API M11 POST writer; then enable the Portal3 SQL M11 writer; then read back existing policies before allowing new versions. The API GET remains available throughout. This source-level addendum does not deploy, run migrations, initialize a real policy, or alter operational flags.

## 8. Historical and idempotency invariants

PunchEvents, timestamps, Level 2 history, J1/J2 revisions, M06 master/revisions, administrative evaluation history, and M11 policy versions remain immutable. Replays use existing idempotency keys and exact readback. Batch replay creates no duplicate application or evaluation. Evidence or authorization changes are reconciled only by the existing canonical batch/evaluator.
