# M06 — Portal3 authorization and policy provenance addendum V1.0

**Status:** Owner-authorized 2026-12-07. Read together with the existing Portal3 SQL full-lifecycle and API derived-application addenda; the frozen base remains unchanged.

For every newly created, corrected, authorized, rejected, cancelled, or revoked revision, Portal3 stores `id_politica_m11` where applicable and preserves all preceding rows. The referenced policy is selected by canonical locality and incidence effective local date at creation; it must be prospective/effective for that date, canonical, and valid. It is immutable provenance: later policy versions do not change the rule governing that revision. Historical rows remain `NULL` and are never backfilled.

Initial direct revisions are `ACTIVE` only for `AUTHORIZED_LATENESS` and `AUTHORIZED_EARLY_DEPARTURE`, with matching pinned rule `requires_direction_approval=false`, creator and approver both attributed, effective create ACL, worker/locality scope, mandatory reason, transaction, and SQL readback. They require no Direction co-approval. Approval-required types are created pending by Encargado and become `ACTIVE` only through a separate Direction authorization revision and actor; a creator cannot authorize their own request. Direction may reject with reason. Every transition checks expected current revision and remains append-only and idempotent.

API does not create, edit, authorize, reject, cancel, or revoke M06 rows. It validates `id_politica_m11`, current revision, type, state, policy JSON rule, actor separation and scope before materializing derived applications. Missing policy, unknown type, malformed rule, noncurrent revision, invalid actor, or unresolved scope is never direct authority. API mutation endpoints stay closed.
