# CHECADOR V2 — Level 2 Temporal Attribution and Policy Snapshot Addendum V1.0

**Status:** APPROVED — owner approval recorded 2026-12-02
**Applies to:** Level 2 Ingestion Contract V1.1, sections 8.2, 10.1, 10.4 and 10.6
**Architecture Freeze:** unchanged

## 1. Purpose and boundary

This owner-approved addendum clarifies how the existing Level 2 evaluator uses the immutable source timestamp, its UTC projection, telemetry clock evidence and `coverage_policy_ref`. It supplements the Level 2 Ingestion Contract V1.1. For API coverage-policy selection only, it replaces the explicit effective-period requirement in §8.2 with the approved immutable-reference and active-row selection described in §3. All other Level 2 contract provisions remain in force. It does not modify the Architecture Freeze, add endpoints or tables, or authorize a new time-source authority.

## 2. Temporal attribution

1. `source_timestamp_raw` remains the original device value. At ingestion, the API normalizes that value using the persisted `effective_timezone` and stores the resulting UTC value in `ocurrido_at_utc`. The integrity envelope protects both values, and the raw-punch append-only controls protect the accepted record from later application changes.
2. Punch membership in a Level 2 business window uses `ocurrido_at_utc` and the existing inclusive bounds `[window_from_utc, window_to_utc]`. Server receipt time never substitutes for occurrence time; delayed delivery remains compatible with offline capture.
3. `TIME_WINDOW_ATTRIBUTION` uses the existing Level 2 telemetry evidence: persisted `clock_status`, the difference between `observado_at_utc` and `server_received_at_utc`, and the effective policy tolerance. This is contextual evidence about the device clock during the covered interval. It is not an assertion that receipt time is the punch time.
4. For governed punches associated with a relevant device generation, the evaluator also checks that the stored UTC occurrence is the UTC projection of the immutable raw timestamp and its persisted effective timezone. A source/occurrence mismatch intersecting the evaluated window yields `DEGRADED`; an unparseable source value or an in-window event without a usable UTC projection yields `UNKNOWN`. Healthy telemetry cannot upgrade either condition to `VERIFIED`.
5. `CLOCK_DRIFT_ALERT` caused only by a difference between receipt and occurrence is not treated as proof of a bad device clock; it may represent late offline delivery. The independent telemetry checks remain required.

`VERIFIED` therefore means the received source value is internally consistent with its stored UTC projection and the telemetry evidence meets policy. It cannot establish ground truth independent of a device that reports a consistently incorrect timestamp while also reporting a healthy clock. That limitation remains explicit; this addendum does not invent an external time authority or a per-punch tolerance absent from the current contract.

## 3. Coverage-policy identity and historical evidence

1. Selection for a new evaluation continues to use the supplied `coverage_policy_ref` and an active (`es_activo = 1`) row. The owner approves this as the effective policy-selection rule in place of time-range columns; no effective-date framework or additional table is introduced.
2. Each new evaluation records the three exact policy parameters used—`max_heartbeat_gap_seconds`, `max_clock_drift_seconds`, and `require_telemetry_continuity`—inside `canonical_evidence_json`. `manifest_digest` covers this snapshot. A later database change therefore cannot rewrite the prior evaluation's policy interpretation.
3. A `coverage_policy_ref` is an immutable version identity. Changing any parameter under a reference that already has a parameter snapshot causes the evaluator to fail closed with `POLICY_REF_PARAMETERS_CHANGED` and does not persist a conflicting evaluation. A changed policy must use a new unique reference. Changing `es_activo` controls selection for new evaluations; it does not alter persisted results.
4. Evaluations created before this addendum's snapshot field retain their original status, evidence JSON and digest. They do not contain enough information in their manifest alone to independently reproduce the exact parameter values used. This limitation is explicit; the change does not claim parameter-level reconstruction for those older rows. No historical rows are rewritten or backfilled.

## 4. Implementation and validation record

The API change is limited to the Level 2 evaluator: source/UTC consistency is included in the evidence manifest, policy parameters are snapshotted there, and reuse of a mutated policy reference is rejected. No database schema change is required. The contract source file remains unchanged; this versioned addendum is the approved companion clarification.

The focused synthetic MariaDB runner is `tests/run_v2_level2_timestamp_policy_snapshot_mariadb_tests.sh`. It uses a private Unix socket, networking disabled, and port 0. The Level 2 telemetry suite passed 22/22, including healthy telemetry with mismatched source/occurrence values, an unresolvable governed timestamp, and a later policy-row mutation. These results validate local code and synthetic evidence only; they do not verify an operational database.
