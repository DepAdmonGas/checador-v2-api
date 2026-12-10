# Checador V2 — Capture frontier API/Lector contract

**Document ID:** CHECADOR_V2_CAPTURE_FRONTIER_API_LECTOR_CONTRACT_CANDIDATE_V1.0
**Status:** CANDIDATE — PENDING OWNER AND API/LECTOR CONTRACT APPROVAL
**Date:** 2026-12-05
**Related proposal:** `CHECADOR_V2_OFFLINE_RESILIENCE_ADDENDUM_CANDIDATE_V1.0.md`
**Effective:** None until explicitly approved and implemented.

> Additive proposal. It does not authorize a deployment, change Architecture Freeze, or prove that a currently installed Lector build implements this contract.

## 1. Existing routes and identity

Use the existing Device Auth endpoints; do not add a route:

- Punches: `POST /api/v2/punch-events`
- Device generation: `POST /api/v2/devices/generations`
- Telemetry/frontier: `POST /api/v2/devices/telemetry`

Use the authenticated device identity from the existing headers/credential. `device_generation` and each sequence are scoped to the authenticated device and must not be accepted as authority for another device or station. Station attribution continues to come from API's effective historical assignment; a client-supplied station does not override it.

## 2. PunchEvent request and acknowledgement

The existing PunchEvent request remains unchanged. The relevant fields are:

```json
{
  "event_uuid": "<stable-event-uuid>",
  "external_worker_reference": "<device-worker-reference>",
  "source_timestamp": "2026-12-05T08:29:06-06:00",
  "device_generation": "<generation-uuid>",
  "device_sequence": 42,
  "metodo_captura": "FINGERPRINT"
}
```

The example values are illustrative. The Lector must atomically persist the event, original timestamp/timezone, active generation and next 1-based `device_sequence` before the first HTTP attempt. A retry reuses the exact event UUID, generation, sequence, and original timestamp. A new physical capture gets a new event UUID and sequence.

- `201 ACCEPTED`: API durably accepted the event; Lector may mark that exact row acknowledged.
- `200 ALREADY_RECEIVED`: the same `(device, event_uuid)` and same payload/sequence are already accepted; treat as acknowledgement of that exact row.
- `400`, `401`, `403`, `409`, `429`, `500`, `503`, timeout or lost response: do not delete or mutate the event identity. Follow the existing retry/error policy; an unresolved rejection or conflict prevents the capture frontier from being treated as delivered.

These acknowledgements confirm server acceptance only. They do not mean J1/J2 or attendance classification is final.

## 3. Telemetry request — additive field

`POST /api/v2/devices/telemetry` retains its existing body and adds one field inside its existing arbitrary `payload` object:

```json
{
  "device_generation": "<generation-uuid>",
  "telemetry_sequence": 88,
  "observation_timestamp": "2026-12-05T15:10:00.000Z",
  "clock_status": "SYNCED",
  "payload": {
    "application_running": true,
    "sdk_initialized": true,
    "sensor_connected": true,
    "capture_thread_alive": true,
    "queue_writable": true,
    "captured_through_sequence": 42
  }
}
```

`captured_through_sequence`:

- JSON integer, unsigned 64-bit range `0..9223372036854775807` for compatibility with signed SQL/PHP integer handling; booleans, floats, strings, negatives, overflow and null are invalid.
- `0` means no event is durably committed in the generation. A positive value `X` means every sequence from `1` through `X` has one exact locally durable event record accounted for, regardless of its local state (`PENDING`, `SENDING`, `RETRY`, `AUTH_CONFIGURATION_ERROR`, `REJECTED`, or `SYNCED`).
- It is cumulative for the generation, not the current queue length and not the highest ACK. Removing acknowledged queue rows does not reduce it.
- It is an observation made at the enclosing `observation_timestamp`. `telemetry_sequence` orders frontier observations; `server_received_at_utc` is assigned only by API.
- It may advance but never regress within one generation. A higher telemetry sequence with a lower frontier is a device integrity conflict and cannot support a positive claim. An older telemetry sequence arriving late never rolls back a newer accepted frontier.
- It resets to `0` only in a newly registered generation after a genuine local queue reset/reprovisioning. Normal app or OS restart preserves the generation, frontier and pending queue.

The API stores the field in existing `payload_json`, validates type/range and monotonicity per device-generation, and records the selected frontier and its telemetry sequence/timestamps in the immutable Level 2 evidence snapshot. Existing telemetry duplicate handling remains: identical sequence/payload is idempotent; the same telemetry sequence with a different payload is rejected.

## 4. Delivery frontier calculation at API

For each relevant generation, API computes `accepted_through_sequence` from accepted governed PunchEvents using the existing contiguous-sequence rule. It must not use `MAX(device_sequence)` as a substitute for the Lector frontier.

The frontier comparison is:

```text
captured_through_sequence <= accepted_through_sequence
AND
captured_through_sequence >= highest accepted sequence observed for that generation
```

Both conditions must hold for a window to claim delivery complete through the reported capture frontier. A pending/rejected sequence, hole, collision, mismatch, missing frontier, or regressing frontier is not complete evidence. An accepted event after the selected frontier blocks closure when it could belong to the evaluated window; it may be excluded only when its immutable source time is validly attributed after that window. Keep the exact per-generation values and the selected telemetry evidence reference in `canonical_evidence_json`; include them in its manifest digest and in the Level 2/J1 input fingerprint.

For positive closure, the selected frontier observation must be at or after the UTC end of the relevant technical window and pass existing time-attribution checks. The existing coverage policy and Level 2 status calculations remain unchanged. A frontier never changes `OPERATIONAL_COVERAGE` to `VERIFIED`.

## 5. Offline, retry, restart and reconnect procedure

1. Capture path assigns UUID and sequence and atomically commits them with the event to durable local storage. No HTTP attempt precedes that commit.
2. With no internet, preserve all pending records and their original facts; the queue is not cleared and sequences are not reassigned.
3. On application/OS restart, reload the same generation, cumulative frontier, next sequence and pending rows from durable storage before capture or dispatch resumes.
4. On reconnect, send pending PunchEvents using their exact persisted identity. Accept only matching `201` or `200 ALREADY_RECEIVED` as ACK. Do not increment sequence on retry.
5. Send a fresh telemetry observation after restoring local queue state, and again after the queue drains or the frontier changes. The heartbeat reports the current `captured_through_sequence` and a new monotonic `telemetry_sequence`; it preserves its actual observation time even if transport is delayed.
6. API compares the fresh frontier with accepted-through. While it is ahead, Level 2 delivery is `INCOMPLETE`; missing/invalid/stale frontier is `UNKNOWN`. Once they meet without holes/rejections, delivery may be complete through that frontier.
7. Any subsequently accepted event or higher frontier that changes the evaluated window invalidates reuse of the old evaluation and triggers the existing batch reevaluation. The history remains append-only.

No field in this protocol asserts that no human touched the sensor. A reader powered off during an interval has `OPERATIONAL_COVERAGE=INCOMPLETE` or `UNKNOWN`; later evidence can establish delivery of captured events but cannot retroactively claim continuous hardware operation.

## 6. Backward compatibility

- Existing clients omitting `payload.captured_through_sequence` continue to use current endpoints and event idempotency. No rejected old request is introduced solely because the additive property is absent.
- Without a valid frontier, that generation cannot be credited for the new positive-closure rule; it remains on existing conservative behavior (`UNKNOWN`/pending as applicable).
- New clients keep the same route, authentication and punch body; only the optional telemetry payload property is added. No pin, biometric template, token, credential or new secret is introduced.
- A new generation is required after queue deletion/corruption recovery/reset as specified by the existing generation contract. A normal restart is not a new generation.

## 7. Required interoperability tests

The API/Lector acceptance suite must validate exact payload type/range, missing-field legacy behavior, monotonicity, lower telemetry sequence arriving late, divergent duplicate telemetry, queue pending through frontier, accepted-through catching up after offline replay, gaps/rejections/conflicts, stale and post-window observations, source/UTC mismatch, restart with same generation, reset/new generation, out-of-order event delivery, same-UUID lost-ACK replay, overnight attribution, and a later event that changes a previously evaluated result. All database writes occur only in MariaDB 10.11.19 disposable isolated test instances. Physical Lector test records must be compared by exact UUID, generation, sequence and original source timestamp; no 24-hour continuous run is required.
