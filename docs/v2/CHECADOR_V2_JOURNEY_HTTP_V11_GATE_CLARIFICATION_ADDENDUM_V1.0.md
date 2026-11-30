# CHECADOR V2 — HTTP Journey V1.1 Gate Clarification Addendum V1.0

**Status:** OWNER_APPROVED_IMPLEMENTATION_CLARIFICATION
**Approved:** 2026-11-30
**Applies to:** `POST /api/v2/journeys/evaluate`
**Base contracts:** Journey On-Demand Evaluation API V1.0 and V1.1 (unchanged)

## Decision

When the effective schedule policy selects J1 V1.1 and the existing
`JourneyPairingService::v11PersistenceEnabled()` gate is closed for the HTTP
request, the API returns HTTP `409` with stable error code
`J1_V11_HTTP_PERSISTENCE_DISABLED`.

The preflight occurs after authentication, authorization, effective schedule
and policy resolution, and handling of non-evaluable schedule states. It occurs
before Level 2 evaluation or any journey write. A rejected request does not
create a Level 2 evaluation, scheduled journey, J1 pairing, or J2 calculation.
Previously persisted Level 2 evaluations and journey history are not changed.

## Preserved behavior

- The existing V1.1 persistence gate remains unchanged: V1.1 persistence is
  available only to the authorized CLI path when its existing gates permit it.
- Effective historical V1.0 policies continue through the existing authorized
  HTTP evaluation path.
- `UNSCHEDULED` and `UNKNOWN` schedules retain their existing non-evaluable
  responses.
- Authentication, `biometricos.leer`, station scope, coverage authorization,
  successful response schemas, Level 2 history, and J1/J2 algorithms are
  unchanged.
- Authentication/authorization failures and actual internal failures retain
  their existing HTTP mappings. The new `409` applies only to the named closed
  V1.1 persistence gate.

This addendum records the owner-approved rejection behavior; it does not enable
HTTP V1.1 persistence or alter the frozen Architecture Freeze or frozen
on-demand contracts.
