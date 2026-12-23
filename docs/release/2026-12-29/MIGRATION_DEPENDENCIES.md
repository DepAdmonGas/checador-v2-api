# Migration groups and dependencies

Use `MIGRATION_MANIFEST.tsv` for the exact total order, hashes and rollback pairs. The dates and sequence suffixes define candidate order; they do not prove a file is missing from a target. This repository has no applied-migration ledger.

## Dependency order

| Order block | Files / family | Depends on | Review condition |
|---|---|---|---|
| 1 | 2026-09-28 raw device and PunchEvent base | Legacy `op_rh_personal`, `op_rh_localidades` | Target must already have compatible legacy keys and types. |
| 2 | 2026-10-01 temporary access base | Legacy worker, locality and user tables | Schema only; no PIN/OTP fixture data. |
| 3 | 2026-10-02 raw integrity, append-only triggers and read index | Raw base | Trigger DDL can replace same-named objects; compare definitions first. |
| 4 | 2026-10-05 snapshots and Level 2 | Raw base and device tables | Level 2 file inserts `POLICY_V1.0_DEFAULT`; separate config write review. |
| 5 | 2026-10-06 shift scheduling | Legacy worker/locality; templates and assignments referenced by later groups | Confirm existing M03/M04 schema before DDL. |
| 6 | 2026-10-07 journey pairing, calculation, administrative incidence/provenance, comparison | Raw, shift and Level 2 | Administrative incidence base is required by the automatic-lateness batch stage. Provenance entry `2026_10_07_000004` creates `op_rh_v2_evaluaciones_incidencias`, which the batch preflight reads; it also backfills `op_rh_v2_ajustes_administrativos`, so it stays `MANUAL_REVIEW` and blocks batch readiness until an operator reviews existing rows and applies it if absent. |
| 7 | 2026-10-09 snapshot UUID widening/reference integrity | Read-snapshot group and raw base | Widening and foreign key must match target types and orphan count. |
| 8 | 2026-10-12 timezone authority | Locality and shift data | Existing station timezone coverage must be reviewed outside DDL. |
| 9 | 2026-10-20 access audit | Raw device base and append-only trigger privileges | Do not promote `2026_10_20_000001_create_v2_access_audit_tables.sql`; it is hard-coded to preproduction. The portable equivalent is `2026_10_20_000002_create_v2_access_audit_tables_portable.sql` (manifest order 18); select the target database explicitly and compare the existing table, indexes, and both triggers before installation. |
| 10 | 2026-11-02 grants table, day-off support and M05 grant | Shift scheduling and `op_rh_v2_permission_grants` | Permission grant files are excluded from unattended install pending authorization. |
| 11 | 2026-11-03 policy base, punch/incidence link, M11 configuration, M03/M04 addendum and grants | Incidence, shift and permission tables | M11/M03-M04 files include grants; M03/M04 also drops/replaces a unique index. |
| 12 | 2026-11-04 lineage; 2026-11-05 read snapshots | Shift and read-snapshot bases | Snapshot-state file follows snapshot creation. |
| 13 | `docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql` | Attendance policy table from 2026-11-03 | Apply only if all three columns are absent; stop on partial/incompatible shape. |
| 14 | 2026-11-30 temporary access punch binding and dual-origin V1.1 | Temporary access, raw, device identity and attendance policy | Dual-origin file has no rollback companion. |
| 15 | 2026-12-02 through 2026-12-05 lateness, M11 status, durable human attribution and J1-Level2 link | Administrative and journey tables | Mostly additive; several have no rollback companion. |
| 16 | 2026-12-07 authorization provenance and M11/rest-day grants | Attendance policy and permission table | Provenance schema candidate; grants require independent review. |
| 17 | 2026-12-11 M06 responsibility persistence | Legacy user/locality and M11 permission concepts | Large additive DDL; no rollback companion. |
| 18 | 2026-12-15 grant-validity and M11 audit JSON conditional reconciliation | `op_rh_v2_permission_grants` and M11 audit table | DDL stored in procedures; each is a schema write, not preflight SQL. |
| 19 | 2026-12-16 M06 trigger metadata probe | M06 tables and routine privileges | Hard-coded to `bd_admongas_v2_preprod` and `checador_motor_preprod@localhost`; preproduction-only, never run for production. |
| 20 | 2026-12-17 Portal3 identity + remote authorization, then 2026-12-18 API capture | Legacy parents, raw base, and Portal3 `op_rh_v2_portal_worker_identity` | Definition compatibility and dependency order are documented in `PORTAL3_IDENTITY_SCHEMA_COMPATIBILITY_20261222.md`. Preflight exact target columns, keys, checks, FKs, and triggers first. No API rollback is present. |
| 21 | 2026-12-22 source completeness | Shift, J1 and J2 tables | Exact first migration was installed locally once. Do not repeat locally. |
| 22 | 2026-12-22 source-policy revocation | Source-policy table from order 21 | Optional; isolated validation only. Not installed on local `bd_admongas`. |

## Files intentionally outside normal forward install

- Every `*rollback*.sql`: recovery reference only; destructive on populated data.
- `2026_10_20_000001_create_v2_access_audit_tables.sql`: preproduction-only original; use the separately reviewed portable equivalent for another target.
- `migraciones/bootstrap/*`: schema/bootstrap fixtures, not production migrations.
- Proposal entries 47–49 are explicitly catalogued as `DO_NOT_EXECUTE`: device-link token/biometric grants, device-operation idempotency, and admin PIN/session/limit DDL. These runtime dependencies have no approved portable forward/rollback migrations in this release. Compare destination objects and privileges read-only; obtain separate owner approval and prepare a target-compatible migration before activation. Do not apply the proposal files or their commented GRANT examples.
- `docs/operations/interlomas-selective-reset/*` and `scripts/biometric_identity_interlomas_dry_run.sql`: unrelated scoped operations.
- Test fixtures and scripts: not database release inputs.

## No-rollback entries

The manifest has no rollback companions for: `2026_11_03_000004_m11_complete_configuration.sql`, `2026_11_04_000001_create_v2_shift_template_station_lineage.sql`, `2026_11_30_000002_temporary_access_dual_origin_v11.sql`, the 2026-12-02 through 2026-12-05 files, `2026_12_11_000001_create_m06_station_responsibility_persistence.sql`, both 2026-12-15 reconciliation files, `2026_12_18_000001_create_portal_capture_remote.sql`, and the 2026-11-26 policy-column migration. For these, use a pre-change backup and a forward corrective migration; do not fabricate reverse SQL.

The two Portal3 migrations are not in the API manifest and remain owned by Portal3. Apply the identity migration first, then its remote-attendance authorization migration, then the API capture migration. `PORTAL3_IDENTITY_SCHEMA_COMPATIBILITY=COMPATIBLE_BY_DEFINITION` resolves the former definition blocker only; it does not establish target installation or production readiness.
