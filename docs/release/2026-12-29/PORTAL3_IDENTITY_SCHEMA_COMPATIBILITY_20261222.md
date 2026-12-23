# Portal3 identity schema compatibility — 2026-12-22

## Decision

`PORTAL3_IDENTITY_SCHEMA_COMPATIBILITY=COMPATIBLE_BY_DEFINITION` for the dependency used by `migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql`.

The attached `PORTAL_WORKER_IDENTITY_SCHEMA_HANDOFF_20261222.md` was compared with Portal3 candidate `origin/work` at `d76043fa` and with the API migration. The candidate migration is `database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql`.

## Compatibility findings

- Both definitions create `op_rh_v2_portal_worker_identity` with InnoDB and the same identity key contract: `id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY`; `id_usuario INT`; `id_personal INT`; `estado` with `ACTIVE`/`REVOKED`; and the active-user/active-worker generated unique keys.
- Portal3's API migration defines `op_rh_v2_portal_capture_operations.identity_id BIGINT UNSIGNED NOT NULL` and references `op_rh_v2_portal_worker_identity(id)` with `ON DELETE RESTRICT`. The referenced and referencing key types and signedness match exactly.
- The identity table's foreign keys to `tb_usuarios(id)` and `op_rh_personal(id)` use the same signed `INT` identifiers used by the API operation row. API operation also has its own user/worker foreign keys.
- The handoff's validity, state, reason, JSON checks, audit table, indexes, foreign keys, and immutable/audit triggers are consistent with the candidate migration. API capture triggers use the `trg_portal_capture_*` namespace; no trigger-name collision was found.
- API's FK is intentionally to the identity row id only. The database does not impose a composite FK tying `identity_id` to the operation's `id_usuario` and `id_personal`; API resolves exactly one active identity before creating and binds the three IDs into the operation. Later challenge/confirm/result requests revalidate the saved identity/worker pair; an exact operation replay returns only to the original actor and request fingerprint.
- The adjacent Portal3 prerequisite `2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql` also references the same identity `BIGINT UNSIGNED` key. API capture reads this table at runtime; the API migration does not create it.
- API capture's authorization query uses `identity_id`, `workplace_id`, `estado`, `permission_key`, `valido_desde_utc`, and `valido_hasta_utc`; those columns and the required permission constraint are present in the Portal3 candidate definition. This is a runtime dependency even though it is not an API migration FK.

## SQL dependency order

1. Existing canonical parents: `tb_usuarios`, `op_rh_personal`, `op_rh_localidades`, and the API raw event table `op_rh_v2_marcaciones_crudas` with compatible keys.
2. Portal3 identity migration `2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql` (identity and its audit table/triggers).
3. Portal3 authorization migration `2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql` (FK to identity and locality/user parents).
4. API capture migration `2026_12_18_000001_create_portal_capture_remote.sql` (its `identity_id` FK must resolve at CREATE TABLE time).
5. API source-policy/completeness migration `2026_12_22_000001_create_remote_source_completeness.sql` when that separate schema activity is approved. Optional revocation migration `2026_12_22_000002_add_remote_source_policy_revocation_state.sql` follows it and remains separately gated.

This order is a dependency statement, not installation authorization. The API release manifest still contains only API migrations; the two Portal3 migrations remain Portal3-owned.

## Release blocker disposition

The prior blocker “Portal3 identity table definition/order unverified” is resolved at the source-definition level. It is not evidence that the table is installed in preproduction or production. Before any target installation, use the release read-only preflight to compare exact columns, keys, checks, FKs, and trigger definitions; stop on any mismatch. No migration, trigger, account, grant, or production data was changed for this assessment.
