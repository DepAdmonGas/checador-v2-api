# Candidate files for GitHub — Checador V2 API

This inventory is for the clean alternative branch `codex/checador-api-release-fix01-clean`, based on `origin/work` at `8521f4b7bc74ece73ceb6d0dfd039dc4d228a653`. It does not describe or authorize publishing the original branch `codex/checador-final-20261229`.

## Security review result

The original candidate history contained environment-specific attendance and identity evidence: worker-level records, a real mark timestamp, local shift identifiers, and administrator eligibility identifiers. Its history is not suitable for publication. The original branch and commits were left unchanged. This candidate was reconstructed from `origin/work`; the sensitive candidate-only documents and changelog additions are absent from its reachable history.

The portable policy-contract examples and isolated test fixtures use synthetic identifiers. No private key, JWT, access token, email address, operational dump, biometric template, PIN, or live environment configuration was found in the published candidate delta. The preproduction repair utility retains its fixed schema identity check as a fail-closed safety guard; no host, account password, or M06 evidence JSON is included.

`PRODUCTION_API_01/` is retained as historical validation material and is superseded by `PRODUCTION_API_02/`. Only P02 is the canonical production SQL installer. Do not install both packages.

## Previous and additional path decisions

- The prior `FILES_READY_FOR_GITHUB.md` allowlist contained 88 paths. The clean candidate carries 84 of those candidate deltas; the existing base changelog remains unchanged.
- Of the 177 additional paths reviewed, 172 are included after content review: PRODUCTION_API_01 (68, historical), PRODUCTION_API_02 (74, canonical), PREPROD_FINAL_API_04 (11 standalone reproducible/read-only artifacts), FINAL_API_05 (6), M06_PREPROD_FINAL (9), and four previously identified tests.
- The final explicit publication list has 260 paths: 84 retained original deltas, 172 additional approved paths, and four FIX01 paths (HTTP protection, Nginx proposal, and two focused tests). The manifest itself is one of the 84 retained original paths.
- Five PREPROD_FINAL_API_04 paths are withheld because they contain worker/station/date-specific operational evidence or refer to excluded environment-specific files: `JOURNEY_ROOT_CAUSE.md`, `MANIFEST.sha256`, `OPERATOR_RUNBOOK.md`, `README.md`, and `run_migration_preprod.sh`. The root `migraciones/v2/` copies and P02 package preserve the migrations; the included `MIGRATIONS.sha256`, dependency order, recovery reference, and standalone read-only SQL probes preserve reproducibility.
- Candidate-only additions to `docs/changelog/CHECADOR_V2_API_CHANGELOG.md` were not carried because their latest entries included real attendance and identity evidence. The `origin/work` version is unchanged in this candidate.
- The two REMOTE-19 architecture exception reports and `READ_ONLY_ADMINISTRATOR_ELIGIBILITY.sql` are withheld because they identify a worker, administrative accounts, and local operational scope. The corrected manifest replaces the old manifest without retaining its inaccurate publication claims.

## HTTP protection

Root `.htaccess` denies internal source, migration, script, test, documentation, repository, configuration, log, backup, and SQL paths before front-controller dispatch, disables indexes, and preserves the explicitly public frozen contract files. Apache tests cover the document-root and `/portal-api-v.1.0.1/` layouts, denied source/config artifacts, public contract files, the API front controller, and expected no-credential authentication responses.

Plesk/Nginx was not accessed. The Nginx blocks in `HTTP_PROTECTION_PLESK_NGINX_PROPOSAL.md` are review proposals. Effective server protection remains unverified until an operator checks document root, proxy/static settings, generated location order, and performs HTTP requests after a separately authorized deployment.

## Published candidate paths

- `.htaccess`
- `docs/architecture/CHECADOR_FINAL_API_01_ARCHITECTURE_EXCEPTION_V1.0.md`
- `docs/architecture/CHECADOR_V2_REMOTE18_ARCHITECTURE_EXCEPTION_V1.0.md`
- `docs/architecture/CHECADOR_V2_REMOTE_CAPTURE_LOCAL_IMPLEMENTATION_ADDENDUM_V1.1.md`
- `docs/release/2026-12-29/API_LECTOR_FINAL_RESPONSE_20261222.md`
- `docs/release/2026-12-29/DEPLOYMENT.md`
- `docs/release/2026-12-29/FILES_READY_FOR_GITHUB.md`
- `docs/release/2026-12-29/FINAL_API_05/INCIDENCE_M06_ACTIVATION_READ_ONLY.sql`
- `docs/release/2026-12-29/FINAL_API_05/INCIDENCE_PROVENANCE_READ_ONLY.sql`
- `docs/release/2026-12-29/FINAL_API_05/J1_LATE_EXIT_CONFLICT_READ_ONLY.sql`
- `docs/release/2026-12-29/FINAL_API_05/MANIFEST.sha256`
- `docs/release/2026-12-29/FINAL_API_05/README.md`
- `docs/release/2026-12-29/FINAL_API_05/TEST_RESULTS.md`
- `docs/release/2026-12-29/HTTP_PROTECTION_PLESK_NGINX_PROPOSAL.md`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/POSTFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/README.md`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/RECOVERY_PROCEDURE.md`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/SHA256SUMS`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/VALIDATION.md`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/reference/M06_MIGRATION_37.sql`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/repair_m06.py`
- `docs/release/2026-12-29/M06_PREPROD_FINAL/test_isolated.py`
- `docs/release/2026-12-29/MIGRATION_DEPENDENCIES.md`
- `docs/release/2026-12-29/MIGRATION_MANIFEST.tsv`
- `docs/release/2026-12-29/PORTABLE_METADATA_INVENTORY.sql`
- `docs/release/2026-12-29/PORTAL3_IDENTITY_SCHEMA_COMPATIBILITY_20261222.md`
- `docs/release/2026-12-29/POSTFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/MIGRATIONS.sha256`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/PARTIAL_DDL_RECOVERY.md`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/POLICY_PROVENANCE_M06_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/POLICY_PROVENANCE_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_POSTFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/REVOCATION_PRECHECK_READ_ONLY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/SQL_DEPENDENCY_ORDER.md`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/migrations/2026_12_18_000001_create_portal_capture_remote.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/migrations/2026_12_22_000001_create_remote_source_completeness.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/migrations/2026_12_22_000002_add_remote_source_policy_revocation_state.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/BASE.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_01/FINAL.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_01/INSTALLATION_ORDER.md`
- `docs/release/2026-12-29/PRODUCTION_API_01/MIGRATION_MANIFEST.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_01/MISSING_DDL_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/OBJECT_OWNERSHIP.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_01/PARTIAL_RECOVERY.md`
- `docs/release/2026-12-29/PRODUCTION_API_01/PORTAL3_OWNER_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/POSTFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/README.md`
- `docs/release/2026-12-29/PRODUCTION_API_01/REMOTE_PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/REQUIRED_INITIAL_CONFIGURATION.md`
- `docs/release/2026-12-29/PRODUCTION_API_01/SHA256SUMS`
- `docs/release/2026-12-29/PRODUCTION_API_01/VALIDATION.md`
- `docs/release/2026-12-29/PRODUCTION_API_01/install.py`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/01_2026_09_28_000001_create_v2_raw_punch_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/02_2026_10_01_000001_create_v2_temporary_access_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/03_2026_10_02_000002_add_integrity_seal_to_raw_punches.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/04_2026_10_02_000003_add_raw_punch_immutability_triggers.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/05_2026_10_02_000004_add_raw_punch_read_index.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/06_2026_10_05_000001_create_v2_read_snapshot_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/07_2026_10_05_000002_create_v2_level2_server_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/08_2026_10_06_000001_create_v2_shift_scheduling_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/09_2026_10_07_000001_create_v2_journey_pairing_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/10_2026_10_07_000002_create_v2_journey_calculation_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/11_2026_10_07_000003_create_v2_administrative_incidences_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/12_2026_10_07_000004_create_v2_administrative_provenance_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/13_2026_10_07_000005_create_v2_parallel_comparison_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/14_2026_10_09_000001_widen_snapshot_event_uuid.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/15_2026_10_09_000002_add_snapshot_member_raw_reference_integrity.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/16_2026_10_12_000001_create_v2_workplace_timezone_authority.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/17_2026_10_20_000002_create_v2_access_audit_tables_portable.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/18_2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/19_2026_11_02_000002_allow_explicit_day_off_assignments.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/20_2026_11_03_000001_create_attendance_policy_versions.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/21_2026_11_03_000003_create_punch_incidence_check_links.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/22_2026_11_03_000004_m11_complete_configuration.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/23_2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/24_2026_11_04_000001_create_v2_shift_template_station_lineage.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/25_2026_11_05_000001_create_v2_shift_assignment_read_snapshots.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/26_2026_11_05_000002_add_state_to_shift_assignment_read_snapshots.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/27_CHECADOR_V2_COMODINES_COVERAGE_DDL_DERIVED_2026-11-09.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/28_CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/29_2026_11_30_000001_add_v2_temporary_access_punch_binding.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/30_2026_11_30_000002_temporary_access_dual_origin_v11.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/31_2026_12_02_000001_add_administrative_lateness_provenance.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/32_2026_12_03_000001_add_m11_temporal_attendance_status.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/33_2026_12_04_000001_add_durable_human_falta_attribution.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/34_2026_12_05_000001_link_j1_level2_evaluation.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/35_2026_12_07_000001_add_incidence_authorization_policy_provenance.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/36_2026_12_11_000001_create_m06_station_responsibility_persistence.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/37_2026_12_15_000001_reconcile_permission_grant_validity.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/38_2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/39_2026_12_16_000001_create_m06_trigger_metadata_probe.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/40_2026_12_18_000001_create_portal_capture_remote.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/migrations/41_2026_12_22_000001_create_remote_source_completeness.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/review/42_CHECADOR_V2_DEVICE_LINK_SCHEMA_DERIVED_V1.0.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/review/43_CHECADOR_V2_DEVICE_OPERATION_REQUESTS_DDL_DERIVED.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/review/44_CHECADOR_ADMIN_PIN_PHASE_DDL_DERIVED.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/run_isolated.py`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/erp.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/history.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/history_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/inventory_collations.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/m06_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/portal.sql`
- `docs/release/2026-12-29/PRODUCTION_API_01/tests/remote_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/BASE.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_02/FINAL.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_02/INSTALLATION_ORDER.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/M06_PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/M06_PREPROD_REPAIR.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/MIGRATION_MANIFEST.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_02/MISSING_DDL_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/OBJECT_OWNERSHIP.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_02/PARTIAL_RECOVERY.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/PORTAL3_INTEGRATION.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/PORTAL3_OWNER_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/POSTFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/README.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/REMOTE_PREFLIGHT_READ_ONLY.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/REQUIRED_INITIAL_CONFIGURATION.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/SHA256SUMS`
- `docs/release/2026-12-29/PRODUCTION_API_02/VALIDATION.md`
- `docs/release/2026-12-29/PRODUCTION_API_02/device_pin_checks.py`
- `docs/release/2026-12-29/PRODUCTION_API_02/diagnostics/13_2026_10_07_000005_create_v2_parallel_comparison_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/install.py`
- `docs/release/2026-12-29/PRODUCTION_API_02/m06_preprod_repair.py`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/01_2026_09_28_000001_create_v2_raw_punch_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/02_2026_12_23_000001_create_device_link_operation_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/03_2026_10_01_000001_create_v2_temporary_access_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/04_2026_10_02_000002_add_integrity_seal_to_raw_punches.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/05_2026_10_02_000003_add_raw_punch_immutability_triggers.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/06_2026_10_02_000004_add_raw_punch_read_index.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/07_2026_10_05_000001_create_v2_read_snapshot_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/08_2026_10_05_000002_create_v2_level2_server_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/09_2026_10_06_000001_create_v2_shift_scheduling_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/10_2026_10_07_000001_create_v2_journey_pairing_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/11_2026_10_07_000002_create_v2_journey_calculation_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/12_2026_10_07_000003_create_v2_administrative_incidences_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/13_2026_10_07_000004_create_v2_administrative_provenance_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/15_2026_10_09_000001_widen_snapshot_event_uuid.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/16_2026_10_09_000002_add_snapshot_member_raw_reference_integrity.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/17_2026_10_12_000001_create_v2_workplace_timezone_authority.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/18_2026_10_20_000002_create_v2_access_audit_tables_portable.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/19_2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/20_2026_11_02_000002_allow_explicit_day_off_assignments.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/21_2026_11_03_000001_create_attendance_policy_versions.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/22_2026_11_03_000003_create_punch_incidence_check_links.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/23_2026_11_03_000004_m11_complete_configuration.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/24_2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/25_2026_11_04_000001_create_v2_shift_template_station_lineage.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/26_2026_11_05_000001_create_v2_shift_assignment_read_snapshots.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/27_2026_11_05_000002_add_state_to_shift_assignment_read_snapshots.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/28_CHECADOR_V2_COMODINES_COVERAGE_DDL_DERIVED_2026-11-09.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/29_CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/30_2026_11_30_000001_add_v2_temporary_access_punch_binding.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/31_2026_11_30_000002_temporary_access_dual_origin_v11.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/32_2026_12_02_000001_add_administrative_lateness_provenance.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/33_2026_12_03_000001_add_m11_temporal_attendance_status.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/34_2026_12_04_000001_add_durable_human_falta_attribution.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/35_2026_12_05_000001_link_j1_level2_evaluation.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/36_2026_12_07_000001_add_incidence_authorization_policy_provenance.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/37_2026_12_11_000001_create_m06_station_responsibility_persistence.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/38_2026_12_15_000001_reconcile_permission_grant_validity.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/39_2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/40_2026_12_16_000001_create_m06_trigger_metadata_probe.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/41_2026_12_23_000002_create_admin_pin_session_tables.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/42_2026_12_18_000001_create_portal_capture_remote.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/migrations/43_2026_12_22_000001_create_remote_source_completeness.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/run_isolated.py`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/diagnostic_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/erp.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/history.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/history_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/inventory_collations.tsv`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/m06_published.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/m06_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/portal.sql`
- `docs/release/2026-12-29/PRODUCTION_API_02/tests/remote_rows.sql`
- `docs/release/2026-12-29/PRODUCTION_COMPATIBILITY_20261222.md`
- `docs/release/2026-12-29/README.md`
- `docs/release/2026-12-29/systemd/checador-journey-preprod.service`
- `docs/release/2026-12-29/systemd/checador-journey-production.service`
- `docs/release/2026-12-29/systemd/checador-journey-production.timer`
- `docs/release/2026-12-29/systemd/checador-journey.service`
- `docs/release/2026-12-29/systemd/checador-journey.timer`
- `docs/testing/CHECADOR_V2_R3B_ISOLATED_MARIADB_TEST_PROCEDURE.md`
- `docs/v2/CHECADOR_JOURNEY_PREPROD_PRIVATE_CONFIGURATION_TEMPLATE.json`
- `docs/v2/CHECADOR_JOURNEY_PREPROD_ROOT_POLICY_TEMPLATE.json`
- `docs/v2/CHECADOR_JOURNEY_PRODUCTION_PRIVATE_CONFIGURATION_TEMPLATE.json`
- `docs/v2/CHECADOR_JOURNEY_PRODUCTION_ROOT_POLICY_TEMPLATE.json`
- `docs/v2/CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.1.md`
- `docs/v2/CHECADOR_V2_JOURNEY_PAIRING_CONTRACT_V1.1.md`
- `docs/v2/CHECADOR_V2_JOURNEY_PAIRING_CONTRACT_V1.2.md`
- `docs/v2/CHECADOR_V2_REMOTE_SOURCE_COMPLETENESS_CONTRACT_V1.0.md`
- `docs/v2/CHECADOR_V2_REMOTE_SOURCE_POLICY_ADMIN_CONTRACT_V1.0.md`
- `docs/v2/CHECADOR_V2_REMOTE_SOURCE_POLICY_HISTORY_ADDENDUM_V1.0.md`
- `index.php`
- `migraciones/v2/2026_10_20_000002_create_v2_access_audit_tables_portable.sql`
- `migraciones/v2/2026_10_20_000002_rollback_v2_access_audit_tables_portable.sql`
- `migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql`
- `migraciones/v2/2026_12_22_000001_create_remote_source_completeness.sql`
- `migraciones/v2/2026_12_22_000001_remote_source_completeness_rollback.sql`
- `migraciones/v2/2026_12_22_000002_add_remote_source_policy_revocation_state.sql`
- `migraciones/v2/2026_12_22_000002_add_remote_source_policy_revocation_state_rollback.sql`
- `modelo/v2/IngestaPunchV2Controller.php`
- `modelo/v2/Level2ServerController.php`
- `modelo/v2/PortalCaptureV2Controller.php`
- `modelo/v2/RemoteSourcePolicyAdminService.php`
- `modelo/v2/RemoteSourcePolicyAuthorizationService.php`
- `modelo/v2/RemoteSourcePolicyV2Controller.php`
- `modelo/v2/gatekeeper/DeviceAccessAuditV2Controller.php`
- `modelo/v2/gatekeeper/DeviceEntryWindowV2Controller.php`
- `modelo/v2/journey/JourneyCalculationService.php`
- `modelo/v2/journey/JourneyPairingService.php`
- `modelo/v2/journey/JourneySharedExecutionService.php`
- `modelo/v2/journey/JourneyV11EvaluationPlan.php`
- `modelo/v2/journey/RemoteSourceCompletenessService.php`
- `modelo/v2/shift/WorkplaceCoverageAuthorizationService.php`
- `scripts/JourneyBatchProcessor.php`
- `scripts/JourneyEnvironmentProfile.php`
- `scripts/RemoteJourneyCliProcessor.php`
- `scripts/RemoteJourneyLockRetry.php`
- `scripts/journey_batch_runtime.php`
- `scripts/journey_processor.php`
- `tests/fixtures/remote_capture_telegram_test_adapter.php`
- `tests/fixtures/remote_capture_test_proxy.php`
- `tests/portal_capture_transport_regression.php`
- `tests/run_remote_capture_migration_isolated_mariadb.sh`
- `tests/run_v2_journey_calculation_break_focused_tests.sh`
- `tests/run_v2_m11_lateness_batch_mariadb_tests.sh`
- `tests/run_v2_remote_capture_e2e_isolated_mariadb.sh`
- `tests/v2_device_entry_window_api_tests.php`
- `tests/v2_journey_batch_future_window_mariadb_tests.php`
- `tests/v2_journey_batch_processor_tests.php`
- `tests/v2_journey_batch_t01_mariadb_tests.php`
- `tests/v2_journey_calculation_break_focused_tests.php`
- `tests/v2_journey_calculation_runtime_tests.php`
- `tests/v2_journey_cli_environment_tests.php`
- `tests/v2_journey_production_profile_tests.php`
- `tests/v2_journey_utc_timestamp_tests.php`
- `tests/v2_journey_v11_evaluation_plan_tests.php`
- `tests/v2_journey_v12_break_boundary_tests.php`
- `tests/v2_journey_v12_persistence_integration.php`
- `tests/v2_lector_authenticated_no_store_tests.php`
- `tests/v2_level2_server_api_tests.php`
- `tests/v2_level2_telemetry_coverage_runtime_tests.php`
- `tests/v2_m11_lateness_batch_mariadb_tests.php`
- `tests/v2_m11_policy_http_tests.php`
- `tests/v2_release_http_protection_tests.sh`
- `tests/v2_release_manifest_completeness_tests.py`
- `tests/v2_remote_capture_e2e_isolated.php`
- `tests/v2_remote_capture_migrations_mariadb_tests.php`
- `tests/v2_remote_journey_lock_retry_tests.php`
- `tests/v2_remote_policy_projection_and_production_gates_tests.php`
- `tests/v2_remote_source_completeness_integration_tests.php`
- `tests/v2_remote_source_policy_admin_integration_tests.php`

## Withheld paths and original local work

The excluded candidate-only paths are:

- `docs/architecture/CHECADOR_V2_REMOTE19_ARCHITECTURE_EXCEPTION_V1.0.md`
- `docs/architecture/CHECADOR_V2_REMOTE19C_ARCHITECTURE_EXCEPTION_V1.0.md`
- `docs/release/2026-12-29/READ_ONLY_ADMINISTRATOR_ELIGIBILITY.sql`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/JOURNEY_ROOT_CAUSE.md`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/MANIFEST.sha256`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/OPERATOR_RUNBOOK.md`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/README.md`
- `docs/release/2026-12-29/PREPROD_FINAL_API_04/run_migration_preprod.sh`

The existing local changelog, planning, status, proposal, and `__pycache__` changes in the original worktree remain untouched and are not present in this candidate branch.

The manifest completeness test compares every tracked path changed from `origin/work` with the published path list. Expected result: `UNCLASSIFIED_PATHS=0`. No push, deployment, migration, gate change, Plesk request, or operational database access is authorized by this manifest.
