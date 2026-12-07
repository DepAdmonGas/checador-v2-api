# JL01 — Labor Working Time Policy Authorization Addendum V1.0

**Status:** APPROVED — scoped JL01 implementation authorized on the isolated feature branch
**Prepared:** 2026-12-07
**Project:** Checador V2 API
**Base commit:** 1f91d5aa6acbbac0d78eb01a458f6859d40c09c0
**Branch:** feature/jl01-labor-working-time-policy
**Worktree:** /tmp/checador-v2-api-jl01
**Architecture Freeze V1.0 SHA-256:** 87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85 (must remain byte-identical)

## 1. Objective

Prepare a small, independent, deterministic PHP policy component that selects approved Mexican working-time rules by effective date, represents durations in integer seconds, and preserves reproducibility through immutable policy versions and fingerprints.

The component provides policy limits and rule references only. It does not make attendance, payroll, legal-compliance, or administrative decisions.

## 2. Documentary resolution and authority

The initial conflict report involved these exact documents:

1. docs/status/CHECADOR_V2_IMPLEMENTATION_STATUS.md — dated 2026-10-13; its “Current Phase” points to Level 2 remediation and Portal3 P04B, while its final section names V2.7 hardening as next target.
2. docs/planning/CHECADOR_V2_MASTER_SCHEDULE_2026.md — rows show V2.3 Shift Scheduling, V2.4, V2.5 and V2.6 as NOT_STARTED even though later project records show implementation; dates are historical and its top-level GREEN label is not evidence of JL01 approval.
3. docs/status/CHECADOR_V2_CURRENT_STATUS.md — before this task's reconciliation, the canonical status was dated 2026-11-03, identified V2.7 as the active operational milestone, and did not list JL01. It was updated on 2026-12-07 to represent JL01 as an independent line while retaining V2.7 as the active operational milestone.
4. docs/status/CHECADOR_V2_DELIVERY_ROADMAP.md — canonical roadmap dated 2026-10-09; likewise shows V2.7 as current active milestone and does not include JL01.
5. docs/status/CHECADOR_V2_ACTIVITY_LEDGER.md and docs/changelog/CHECADOR_V2_API_CHANGELOG.md — the prior ledger entries documented scoped work through 2026-11-25 and the changelog through 2026-12-07. Append-only Entry 079 now records the 2026-12-07 JL01 scope decision; none of this history is blanket implementation authorization.

The status and schedule discrepancies were documentary staleness/historical sequencing, not evidence that prior activities were closed or that JL01 was already approved. Reconciliation updated the current status and roadmap prospectively, appended the ledger, and preserved prior history. No activity was declared complete and no base contract or changelog was rewritten.

### Context gate facts captured for this review

- Pre-reconciliation Current Status SHA-256: 582f808f7a8ad247897c58022f0b728871977ff49cb37a931c9ed4e2a4586a36. It retained CURRENT_PHASE POST_OCT12_STABILIZATION_AND_LEVEL2_READ_CONTINUATION and CURRENT_ACTIVE_MILESTONE V2.7_PREPRODUCTION_HARDENING_AND_CUTOVER_READINESS.
- At that snapshot the status gate required TASK_CONSISTENT_WITH_CURRENT_STATUS: YES, although JL01 was absent. The authorized reconciliation now represents JL01 as a separate line and retains YES for task consistency; its text expressly says this does not authorize source implementation.
- The old gate's ACTIVITY_LEDGER_SHA256 was 110f7aa0f24d75bec205520e9befdfaeb8338217015d38c928775d2e2602a0d7. Before appending Entry 079, both the working ledger and the committed blob hashed to dd6f2bacc93320edbc564a2c0350cde6ddd64384425406a8c89bbd3911c966c5. After append, the mandatory pointer was updated to the verified final ledger digest documented in Current Status §8.2.
- Delivery Roadmap SHA-256 is 06e2d6080952dd74235885a4b3b80451ae9ac64e66bebd4906f55dd8668d5955. Architecture Freeze, shift physical model, and shift service/API contract hashes match their documented values.
- The canonical current status itself says its gate must stop work when task consistency is not YES. This creates a real authorization/document-control blocker even though preparation of this isolated proposal and worktree was expressly authorized.

The Architecture Freeze V1.0 remains frozen. It has IMPLEMENTATION_AUTHORIZED: NO; it does not itself authorize JL01 implementation. This addendum does not amend, reinterpret, or bypass that global gate. A separate explicit owner decision is required before source implementation, and the project governance record must identify how a pure, non-operational JL01 slice is authorized consistently with the Freeze and canonical status. If that authorization requires cross-project or architecture review, implementation remains blocked until recorded.

## 3. Allowed scope after approval

Only these JL01 implementation artifacts may be added/changed after the supplemental approval:

- docs/v2/JL01_LABOR_WORKING_TIME_POLICY_CONTRACT_V1.0.md
- modelo/v2/labor/LaborWorkingTimePolicyService.php
- tests/v2_labor_working_time_policy_tests.php
- docs/v2/JL01_LABOR_WORKING_TIME_POLICY_AUTHORIZATION_ADDENDUM_V1.0.md

The owner approved the normative contract and the exact supplemental authorization recorded in §8 on 2026-12-07. The service and isolated tests were implemented and verified under that scoped authorization; the completion evidence is recorded in Entry 081 of the Activity Ledger and in the completion record below.

Separately, the owner-authorized documentary reconciliation for this governance decision updated docs/status/CHECADOR_V2_CURRENT_STATUS.md and docs/status/CHECADOR_V2_DELIVERY_ROADMAP.md and appended Entry 079 to docs/status/CHECADOR_V2_ACTIVITY_LEDGER.md. Those governance records are not implementation artifacts or product code; their hash changes and historical treatment are recorded in Current Status §8.2. No other project files were changed.

## 4. Implementation boundaries

If separately authorized in writing, implementation is limited to a pure, deterministic, versioned policy service:

- No database access, tables, migrations, real data, network, environment reads, clock reads, routes, controllers, background work, processor hooks, automatic invocation, or deployment.
- No edits to Portal3, Lector, Asistencia semanal, PunchEvents, J1, J2, M06, M11, JourneyPairingService, JourneyCalculationService, AdministrativeEvaluationService, or the automatic processor.
- No production compliance status and no claim that CODE_IMPLEMENTED means PRODUCTION_DEPLOYED.
- No change to Architecture Freeze V1.0 or any frozen base contract.
- The original implementation approval did not authorize a push. The owner's later, explicit branch-publication authorization is recorded in §10 and supersedes this restriction only for commit/push of the isolated JL01 branch; it does not authorize merge or deployment.
- No automatic integration into the current operational flow, even after the pure class is implemented. Integration requires a separate approved activity and contract.

## 5. Independence from the operational engine

The class accepts explicit data and returns policy values/findings only. It has no dependency on the operational engine or persistence. It cannot classify or rewrite PunchEvents, pair journeys, calculate canonical attendance, resolve incidences, authorize extra hours, or publish payroll outcomes.

Future integration is not implied. A caller may not treat the policy result as operational until separate approval defines input provenance, lifecycle, storage, historical behavior, and interaction with existing contracts.

## 6. Approved legal-rule boundary

Only rules marked confirmed in the accompanying contract may be encoded as legal constants. Pending interpretations include:

- Weekly evaluation for weeks spanning January 1 effective-date changes.
- Work aggregation across establishments of one employer.
- Workweek anchor and overnight-hour attribution to day/week.
- STPS electronic-record scope/exceptions pending confirmation of operative general provisions.
- Contract/collective terms and approved sources for shift category, breaks, rest day, worker/employer identity.

Pending rules must produce explicit unknown/pending outcomes and cannot generate false compliance, exemption, or payable conclusions. Prior authorization is not required to preserve evidenced actual work time; authorization is a separate attribute.

## 7. Required tests before implementation is considered complete

The isolated test suite must cover:

- 2026–2030 yearly ordinary and extraordinary limits, boundary seconds, and each effective-date transition.
- A cross-year week, which must remain pending rather than choose a legal interpretation.
- Day/night/mixed shifts and the exact 3.5-hour night boundary.
- Lower contractual limits, daily/weekly/extraordinary caps, rests, breaks, and statutory rest-day categories.
- Overnight work across midnight and effective-date boundaries.
- Multi-establishment service without asserting an unapproved aggregation rule.
- Evidenced but unauthorized work retained as worked time.
- Provisional/incomplete evidence never presented as confirmed, payable, or compliant.
- Version/fingerprint stability and preservation of historical outputs.
- Input validation and fail-closed handling of policy gaps/overlaps.

Run PHP syntax checks and the focused test file. Do not add broad unrelated regression suites.

## 8. Approval record and gate

**Preliminary design:** approved by the user on 2026-12-07.
**Documentary resolution/addendum:** authorized for preparation by the user on 2026-12-07.
**Normative contract:** prepared as a draft for approval.
**Source implementation authorization:** GRANTED for the exact four-file JL01 scope on 2026-12-07.
**Architecture Freeze global implementation gate:** NO.
**Approval:** The user expressly approved the exact supplemental authorization text below on 2026-12-07. The approval source was the addendum candidate SHA-256 23f3082ec86749ca5677cba994eb58bafb16ca1e0e285ff13c60a292a20932e1. This grants only the scoped JL01 implementation authority while the Freeze remains unchanged.

### Exact supplemental authorization requested

> I authorize implementation of the independent JL01 policy component, limited to the four files listed in §3, on branch feature/jl01-labor-working-time-policy. This authorization applies only to a pure deterministic service and its isolated tests. It does not modify or supersede Architecture Freeze V1.0, whose global IMPLEMENTATION_AUTHORIZED value remains NO for all other Checador work. It authorizes no runtime invocation, operational integration, database access or persistence, tables, migrations, real data, Portal3, Lector, Journey, J1, J2, M06, M11, processor, deployment, push, or merge. Legal interpretations marked pending in the contract remain unimplemented. Approval of this text is the scoped companion authorization for the JL01 files only.

The current status consistency gate is recorded separately from implementation authorization. The canonical Current Status and Activity Ledger hash pointer have been reconciled additively under the documented hash-reconciliation procedure. This approval does not authorize any operation excluded by §4.

Approval record:

- Owner approver / date: Project owner, 2026-12-07 (explicit approval in current task).
- Exact approved addendum SHA-256: 23f3082ec86749ca5677cba994eb58bafb16ca1e0e285ff13c60a292a20932e1 (approved candidate bytes).
- Exact approved contract SHA-256: 69e862633cd1707e8885d063931c16a1084c06a17ba32824ddcb4aa6eee9d708.
- Scope decision resolving Architecture Freeze and current-status gate: This addendum is the scoped companion authorization; Architecture Freeze remains globally IMPLEMENTATION_AUTHORIZED: NO outside JL01. Current Status separately records JL01 consistency.
- Cross-project review required: NO for this API-only pure component; no Lector/API shared behavior or operational contract changes.
- Implementation authorized: YES, limited to §3.

Implementation was limited to the four §3 files on the specified branch/worktree. The work is complete locally; no commit, push, merge, runtime invocation, operational integration, or deployment was made.

## 9. Implementation completion record

- **Completed:** 2026-12-07, isolated development on `feature/jl01-labor-working-time-policy` in `/tmp/checador-v2-api-jl01`.
- **Implemented artifacts:** the normative contract, pure service, focused tests, and this authorization addendum. Governance traceability was updated append-only in Activity Ledger Entry 081 and reflected in Current Status/Roadmap; the Architecture Freeze was not edited.
- **Contract fingerprint:** the approved contract candidate at authorization time is recorded in §8 as SHA-256 `69e862633cd1707e8885d063931c16a1084c06a17ba32824ddcb4aa6eee9d708`. After approval, only its status, implementation-gate wording, and whitespace were updated to record the owner's approval and preserve the pending labor-counsel boundary; the current contract SHA-256 is `639cb4e2d9cf30c532d9a47d069eb31118adb4ec7f19570721dfab3ac880a673`.
- **Validation:** both PHP files pass `php -l`; focused suite `tests/v2_labor_working_time_policy_tests.php` passes 97/97; `git diff --check` passes.
- **Behavioral boundary:** no payable result or legal-compliance conclusion is generated; cross-year weeks remain pending; multi-establishment aggregation and other pending interpretations remain unimplemented.
- **Operational isolation:** no runtime references, database access, migration, real data, operational module change, deployment, push, or merge.
- **Freeze:** SHA-256 remains `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`; global `IMPLEMENTATION_AUTHORIZED: NO` remains unchanged outside the scoped JL01 companion authorization.

## 10. Independent branch publication approval

On 2026-12-07, after reviewing the 97/97 JL01 test result, the project owner separately approved committing and pushing exclusively to `feature/jl01-labor-working-time-policy` from `/tmp/checador-v2-api-jl01`. This later approval authorizes publication of the isolated JL01 component and its JL01 authorization/result traceability only. It does not authorize merge to `work`, runtime invocation, operational integration, operational-file changes, database or migration work, Portal3, Lector, processor changes, deployment, or unrelated development. The Architecture Freeze and all global operational gates remain unchanged.

**Publication result:** The JL01 implementation commit `778067f8bb36ebf76eaa086b6d75a39ec27de468` was pushed to `origin/feature/jl01-labor-working-time-policy`; the remote reference matched that SHA during verification. No merge, runtime invocation, operational integration, or deployment followed. The final traceability record is committed separately on the same JL01 branch.
