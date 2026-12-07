# ADMON GAS — JL04
# Addendum de Autorización y Trazabilidad V1.0

**Status:** APPROVED — scoped JL04 implementation authorized
**Project:** ADMON GAS — Consolidación de Tiempo Laboral entre Workplaces
**Base:** JL01 commit `b076bf9fc7e1afb719c38d588904f3471dd2046a`
**Branch:** `feature/jl04-multi-workplace-working-time`
**Worktree:** `/tmp/checador-v2-api-jl04`
**Architecture Freeze V1.0 SHA-256:** `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85` (must remain unchanged)

## 1. Purpose

Document the separate JL04 evolution line and request a narrow companion authorization for a future pure consolidation helper. JL04 is separate from operational Checador, AS01, JL01, and JL06. The JL01 implementation authorization does not transfer to JL04.

The project owner approved the JL04 contract and the exact companion authorization wording in §8 on 2026-12-07. This addendum does not change the Architecture Freeze and does not authorize a runtime call.

## 2. Requested objective

Produce a deterministic, second-based worker report with scheduled seconds, technically complete worked intervals, provisional/unknown time, rest and incomplete-source state, station/locality breakdown, current administrative references, overlap findings, and original persisted source/revision identifiers. The service will preserve the difference between source seconds and a unique interval union, and will not decide whether multi-establishment hours aggregate legally or are payable.

## 3. Requested allowlist after approval

Only the following four files may be created/changed for the independent JL04 code slice:

1. `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_CONSOLIDATION_CONTRACT_V1.0.md`
2. `modelo/v2/labor/LaborWorkplaceConsolidationService.php`
3. `tests/v2_labor_workplace_consolidation_tests.php`
4. `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_AUTHORIZATION_ADDENDUM_V1.0.md`

The JL04 contract and this addendum were approved on 2026-12-07 under the scoped companion authorization recorded in §8. The service and test file may now be implemented only within the four-file allowlist and the limits below.

The initial preparation step created the independent worktree/branch only. The owner's 2026-12-07 approval now also authorizes the additive governance updates necessary to record this specific decision in Current Status, Delivery Roadmap, Activity Ledger, and Changelog under the canonical procedure. Historical entries/hashes must be retained and reconciled by procedure, not replaced arbitrarily. Architecture Freeze, Implementation Status, and Master Schedule remain unchanged.

## 4. Pure-service and operational boundaries

If §8 is approved, the service may only accept explicit normalized snapshots of persisted, effective sources and return a non-persisted report. It will have no database/I/O/network/clock access, no route/controller/batch/processor call, and no invocation from runtime.

The authorization excludes:

- Changes to J1, J2, M03, M04, M06, M11, Level 2, or the automatic processor.
- Portal3, Lector, Asistencia semanal/AS01, JL01, JL02/JL03, JL06/Antigravity, or any shared contract change.
- Tables, indexes, DDL, migrations, real-data reads/writes, production/Plesk/deployment, or schema/grant work.
- Legal interpretation, compliance status, payroll or overtime-pay calculation, employer inference, or silent selection of a rule for a cross-year week.
- Automatic invocation/integration; any future reader/API, data adapter, scheduler, and operational rollout each require a new contract and authorization.
- Commit, push, merge, or deployment under the proposed implementation approval. Publication must be requested/approved separately after review and tests.

## 5. Required input and evidence safeguards

- Canonical worker key is `op_rh_personal.id`; canonical Workplace/locality is `op_rh_localidades.id`; physical `tb_estaciones.id` remains distinct and must be resolved through the validated mapping. Ambiguity fails closed.
- Include only the effective J1/J2 revision associated with a persisted scheduled shift. Historical revisions, duplicate pages, raw mark events, or schedule assignment/template rows must not add a second copy of a journey.
- `NULL`, absent, incomplete, provisional, not-verified, and ambiguous inputs remain unknown/provisional; they cannot become zero hours or legally confirmed hours by default.
- Keep M06 human decisions/incidences and M03 coverage as separate provenance. Neither is a work-duration source. Palo Solo/Autolavado permission scope cannot establish location worked or employer identity.
- Employer identity is grouped only when backed by a verified source. Unknown employer stays `UNKNOWN`; do not infer it from ADMON GAS branding, worker ID, locality, or Portal3 scope.
- Preserve segment/punch/revision IDs, source status, timezone and local work date. A conflict/overlap is surfaced; this service does not adjudicate it.
- Cross-establishment accumulation, legal week anchor, overnight/day attribution, cross-year weeks, and STPS record scope remain pending. JL01 may only be consumed read-only for versioned policy facts; no legal weekly conclusion is allowed while the inputs/interpretation remain unresolved.

## 6. Required tests before code completion

The isolated test must cover the matrix in the contract, including one station, multi-station Comodines, locality changes, duplicate IDs, effective versus historical revisions, partial/provisional/unknown evidence, explicit rest versus missing schedule, incidents, nighttime, overlaps, verified and unknown employer identity, Palo Solo/Autolavado authorization-only semantics, deterministic idempotence, and JL01 cross-year policy pending behavior.

Required validation: `php -l` for new PHP artifacts, the focused test file, and `git diff --check`. No unrelated test suite or live database is implied.

## 7. Open decisions not settled by this authorization request

1. Counsel/RH resolution of employer-wide aggregation and legal workweek/overnight/cross-year attribution.
2. Verified source/identifier for legal employer and its effective history.
3. Owner-approved definition of technically complete, confirmed, provisional, and human-reviewed work.
4. Whether consumers need the mathematical union of overlapping elapsed intervals in addition to per-source sums, and how conflict output is presented.
5. Authorized multi-workplace read source, pagination/snapshot completeness and actor scope. Current persisted Journey reader requires a workplace filter.
6. Coverage contract maturity and source of effective approved M03 coverage rows.
7. Future interfaces for JL02/JL03 and JL06; none is assumed.

## 8. Exact scoped implementation authorization requested

**Exact text approved by the project owner on 2026-12-07:**

> I authorize implementation of the independent JL04 workplace time consolidation component, limited to the four files listed in §3, on branch `feature/jl04-multi-workplace-working-time` in `/tmp/checador-v2-api-jl04`, based on commit `b076bf9fc7e1afb719c38d588904f3471dd2046a`. This authorization applies only to a pure deterministic service and its isolated tests using explicit persisted-source snapshots. It does not modify or supersede Architecture Freeze V1.0, whose global `IMPLEMENTATION_AUTHORIZED` value remains `NO` for all other Checador work. It authorizes no runtime invocation, operational integration, database access/persistence, tables, migrations, real data, API reader/adapter, Portal3, Lector, Asistencia semanal, J1, J2, M03, M04, M06, M11, Level 2, processor, JL01, JL02/JL03, JL06/Antigravity, deployment, commit, push, or merge. Legal interpretations and employer identity marked pending in the contract remain unimplemented. Approval is limited to these JL04 files and does not approve legal compliance or payroll conclusions.

Before implementation, record separately:

- Owner approval of this exact JL04 contract V1.0 and the text above.
- The approved contract/addendum hashes in the designated append-only governance record and any status/roadmap entries required by canonical procedure.
- `IMPLEMENTATION_AUTHORIZED: YES` only for the four JL04 paths; Architecture Freeze remains byte-identical and globally `NO` outside this scoped companion authorization.
- Any legal question must remain a pending state until approved in writing by labor counsel/RH.

### Approval record

- Contract approved: **YES**, owner approval dated 2026-12-07. Submitted contract SHA-256: `4741dc6b168f296229505076f6fa8be937a1a4031d1d1ca5e301a8657d22e63b`; current whitespace-clean contract SHA-256: `14dbc19419a8564269d5b4a85d3b04f8419744d65369f5c1d4c5a20c373a5ce7`.
- Exact implementation authorization approved: **YES**, owner approval dated 2026-12-07. Approved addendum candidate SHA-256: `fecf98467b1b9794b094c5a5dabef429986e148320c07672e9b09da64ad475f9`.
- Supplemental governance record updates: **AUTHORIZED** as necessary to record this decision under the canonical process.
- Implementation authorization: **YES**, limited to §3 and the pure service/testing boundaries of §4–§6.
- Architecture Freeze global authorization: **NO**, unchanged for all other Checador work.
- Cross-project review: Not requested for the pure helper; any API/Portal/Lector/AS01 reader or runtime integration requires a separate synchronized review and authorization.
- Commit/push authorization: **NOT REQUESTED**.
- Architecture Freeze SHA-256 to preserve: `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.

### Implementation and validation record

- Scoped implementation: **COMPLETE**, limited to the approved pure service and isolated tests. No runtime caller, adapter, persistence, or operational integration was added.
- Validation: **PASS**, 69 assertions across 29 focused cases; PHP syntax checks and `git diff --check` pass.
- Safeguards exercised: duplicate snapshots/revisions/events, historical revision exclusion from totals, partial/full overlaps, missing or incomplete evidence, null seconds, provisional buckets, explicit rest, station/locality distinction, employer unknown, M06 and coverage provenance, night intervals, Palo Solo/Autolavado authorization-only metadata, deterministic replay, and JL01 policy metadata without legal evaluation.
- Worker-level technical totals include a source sum by evidence class and a descriptive interval union across employer groups; cross-group overlaps are flagged for review and are not treated as a legal or payable total.
- Pending: labor/legal questions in the approved contract remain unresolved and unimplemented. No legal-compliance, employer-wide accumulation, workweek attribution, or payable-time conclusion is produced.
- Architecture Freeze: SHA-256 remains `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`; global authorization remains `NO` outside this scoped companion authorization.
- Isolation: branch `feature/jl04-multi-workplace-working-time`, worktree `/tmp/checador-v2-api-jl04`, base `b076bf9fc7e1afb719c38d588904f3471dd2046a`. No operational files changed; JL01 remains unchanged.
- Publication: **NOT AUTHORIZED / NOT PERFORMED**. No commit, push, merge, or deployment.

### Separate publication authorization and result

- After the implementation close, the project owner separately authorized commit and push exclusively to `feature/jl04-multi-workplace-working-time` from this worktree. This later approval does not change the §8 implementation authorization or allow merge/integration.
- Component commit `9f3362025d6c3f3f638d153d04c281b5648cd3ac` was pushed to `origin/feature/jl04-multi-workplace-working-time`; `git ls-remote` returned the same SHA at verification.
- No merge to `work`, operational integration, runtime invocation, database/data access, migration, or deployment occurred.
