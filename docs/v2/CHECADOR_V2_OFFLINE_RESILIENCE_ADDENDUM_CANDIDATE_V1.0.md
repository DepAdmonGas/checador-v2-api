# Checador V2 — Evidencia positiva con interrupciones operativas

**Document ID:** CHECADOR_V2_OFFLINE_RESILIENCE_ADDENDUM_CANDIDATE_V1.0
**Status:** CANDIDATE — PENDING OWNER AND API/LECTOR CONTRACT APPROVAL
**Date:** 2026-12-05
**Baseline API:** `187bab5c92dc422d755595f8e9789cedf369d757`
**Architecture Freeze:** V1.0, unchanged
**Effective:** None until explicitly approved and implemented.

> This is a proposal for review. It does not change the frozen Level 2, J1, J2, or M11 contracts, authorize a deployment, or authorize operational database changes.

## 1. Purpose and boundaries

This candidate separates four different statements:

1. A PunchEvent was durably captured by Lector.
2. That event was accepted by API through a contiguous device-generation sequence frontier.
3. Its source time and stored UTC occurrence have valid temporal attribution.
4. Lector had operational coverage during a time interval.

`OPERATIONAL_COVERAGE` remains the actual Level 2 result. An outage, missing heartbeat, or powered-off reader is not changed to `VERIFIED`. A positive attendance result may use complete, accepted and temporally attributable events under the criteria below without making a claim about continuous operation or the absence of physical interactions.

This candidate preserves raw PunchEvent immutability, J1 competition rules, J2's physical calculation role, M11's station policy selection, B01 human confirmation for FALTA, and append-only revisions. It does not generate marks, worked time for incomplete segments, an automatic FALTA, or a human decision.

## 2. Level 2 — capture and delivery frontier

### 2.1 Frontier evidence

For each `(device_id, device_generation)`, Lector reports `payload.captured_through_sequence` in an authenticated telemetry observation. It means the highest sequence `X` for which every sequence `1..X` has one exact record durably committed locally. The local watermark is cumulative, survives normal application/OS restarts, and does not decrease when already acknowledged rows are removed from the retry queue. `0` means no PunchEvent has yet been durably committed in that generation.

The associated telemetry `device_generation`, `telemetry_sequence`, and `observation_timestamp` identify the generation, order and time of that frontier observation. API `server_received_at_utc` remains server-recorded. The report is an attestation by the authenticated Lector software; it is not independent proof of a physical interaction or of sensor health.

### 2.2 Delivery-complete condition

For a new Level 2 evaluation, delivery through the reported frontier is complete only when all of the following hold for every relevant generation:

- A well-formed frontier observation exists and is temporally usable for the evaluated window.
- The latest valid `captured_through_sequence` is monotonic in increasing `telemetry_sequence`; a newer observation may not regress it.
- API has accepted every governed PunchEvent through that frontier: `accepted_through_sequence >= captured_through_sequence`.
- No accepted server event that could belong to the evaluated window lies beyond the selected frontier. A later-sequence event may be excluded only when its immutable source time has valid attribution and places it after that window; otherwise the frontier cannot close the window.
- There are no holes, unresolved rejects, generation inconsistencies, or event identity/sequence conflicts through the frontier.
- The frontier observation is at or after the end of the evaluated technical window. Its timestamp must satisfy the existing time-attribution policy. A missing, stale, future, regressing, or untrusted frontier is `UNKNOWN`; a known unaccepted event or sequence gap is `INCOMPLETE`.

The API must not infer a capture frontier from `MAX(device_sequence)` received. A generation without frontier support can continue ingesting under backward compatibility but cannot use Level 2 to make the new positive-closure claim.

### 2.3 Retrospective invalidation

Every later accepted PunchEvent, newly reported higher frontier, rejection resolution, or generation transition that changes evidence for a previously evaluated window causes the existing batch processor to reevaluate that window. The earlier evaluation and J1/J2 revisions remain in history; a new effective revision supersedes them through existing append-only/idempotent mechanisms. A frontier proves delivery only through its reported sequence at its observation; it does not promise that a later event can never be received.

### 2.4 Operational coverage is unchanged

The full Level 2 result remains `VERIFIED` only under the existing Level 2 contract. `INCOMPLETE` and `UNKNOWN` retain their actual meanings. A frontier observation may establish delivery for a positive fact while interval coverage remains `INCOMPLETE` or `UNKNOWN`; it does not repair gaps, satisfy heartbeats, or authorize a no-punch/absence conclusion.

## 3. J1 — positive pairing when operational coverage is incomplete

The current J1 V1.1 closure clause requires composite Level 2 `VERIFIED`. This candidate proposes the following limited exception for positive event interpretation:

> A complete positive segment may be closed by J1 when its effective schedule/workplace and policy are resolved; the technical search window is closed under the existing trusted-clock and late-exit rules; capture/delivery frontiers cover every relevant device generation through a post-window observation; API has accepted every event through those frontiers; every candidate's immutable source timestamp is consistent with its stored UTC occurrence; and the segment has one exclusive, unambiguous entry/exit assignment with no unresolved cross-journey, cross-station, cross-segment or active-revision competition. Composite Level 2 remains `INCOMPLETE` or `UNKNOWN` when operational coverage is so classified.

This exception applies only to positive, completely paired segments. It does not make `UNMATCHED_NO_PUNCHES`, an incomplete segment, an ambiguous event or an absence definitive. New evidence invalidating a prior pairing triggers an append-only reevaluation.

## 4. J2 — calculate only complete evidenced segments

J2 may produce `CALCULATED` worked time for a segment only when J1 has an effective complete pair and the Level 2 positive-evidence conditions in §3 are met. It uses the original entry/exit PunchEvents and the existing schedule/time calculation rules. It does not fabricate events or hours.

If any segment lacks an entry or exit, has unresolved competition, lacks a current delivery frontier, or lacks temporal attribution, its worked time remains unavailable/partial under existing J2 semantics. `CALCULATED` under this exception describes calculability of the positive segment; it does not mean that Level 2 operational coverage was `VERIFIED`. The two results must remain separately queryable.

## 5. M11 — positive punctuality independent of continuous coverage

`RETARDO` or `SIN_RETARDO` may be definitive before the exit or full shift closes only when:

- A current J1 revision identifies one entry PunchEvent for the worker and effective segment.
- The event's original timestamp, effective timezone and UTC projection are valid under the existing Level 2 attribution rules.
- The effective versioned M11 policy for that effective workplace and work date is valid; its persisted tolerance is used unchanged.
- A current post-entry capture frontier and contiguous API acceptance prove delivery through all locally durable earlier candidates; there is no earlier pending event, unresolved sequence, or competing J1 assignment that could change the entry.
- The current calculation supplies the factual delta from that entry; `RETARDO` is emitted only when the delta exceeds the effective tolerance. Equality remains `SIN_RETARDO`.

The result is `PROVISIONAL` when these positive-evidence conditions cannot be established. An exit that arrives later does not erase a valid lateness result. A later earlier PunchEvent, a changed frontier, or a revised J1 entry causes reevaluation and a new append-only effective result. Human decisions and B01 attribution remain intact.

`POSIBLE_FALTA` remains a temporary attendance alert only. It does not authorize or create FALTA. No absence is inferred from missing PunchEvents or Level 2 gaps; only the existing authorized human B01 path can confirm FALTA.

## 6. Reconnect and recovery behavior

After connectivity returns, Lector reloads the same generation, queue and sequence state; sends pending PunchEvents with their original `(event_uuid, device_generation, device_sequence, source_timestamp)`; accepts only matching `201 ACCEPTED` or `200 ALREADY_RECEIVED` as acknowledgement; and sends a fresh telemetry observation with its current durable capture frontier. It never changes event UUID, source time, generation or sequence to force acceptance. Rejected/conflicting events remain unresolved and block the frontier.

The existing batch processor reevaluates when accepted PunchEvents, telemetry frontiers or other relevant evidence changes. No additional timer, processor or writer is introduced.

## 7. Persistence and migration position

The existing telemetry `payload_json` and Level 2 `canonical_evidence_json` appear able to store the frontier value, its telemetry sequence, observed/received times, accepted-through value, generation and validation outcome. This proposal requests no new table. Implementation must verify that the existing append-only Level 2 evaluation stores enough immutable evidence to reproduce the comparison and that J1 fingerprints bind the exact Level 2 evaluation/frontier used. If that cannot be proven from the existing JSON and references, stop and submit a minimal schema proposal before adding columns or migrations.

Historical Level 2, J1, J2, M11 and B01 records are never backfilled or rewritten. Evaluations without frontier evidence retain their historical meaning and cannot be promoted retroactively.

## 8. Required acceptance tests

Use a disposable MariaDB 10.11.19 instance and the existing API and batch paths. Preserve the Level 2 operational status in every assertion. Cover: monotonic frontier; zero/positive frontiers; pending tail; sequence hole; rejected event; stale/post-window/future frontier; old/new generation; restart without generation reset; generation reset with invalidated continuity; event arriving after prior closure; lost ACK replay; offline punch and telemetry buffering; overnight shift; exact pair with `OPERATIONAL_COVERAGE=INCOMPLETE` and with `UNKNOWN`; complete versus partial segments; M11 tolerance boundary and earlier-entry recovery; B01 human decision preservation; no automatic FALTA; batch idempotency and checkpoint recovery; B02, B03, M06, and daily/weekly read consistency.

No test may force Level 2 to `VERIFIED`, fabricate telemetry/marks/hours, or change operating data. Physical Lector checks are separate and do not require leaving the unit online for 24 hours: capture a small known set offline, restart, reconnect, drain, and compare the exact original event tuples and frontier.

## 9. Approval required

Approval is requested for the semantic exceptions in §§2–6 and the exact Lector wire contract in `CHECADOR_V2_CAPTURE_FRONTIER_API_LECTOR_CONTRACT_CANDIDATE_V1.0.md`. Until approved, current contract behavior remains in force: no final J1/J2 closure or definitive M11 classification based on Level 2 `INCOMPLETE`/`UNKNOWN`.
