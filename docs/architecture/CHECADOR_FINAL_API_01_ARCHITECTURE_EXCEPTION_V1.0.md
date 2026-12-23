# CHECADOR-FINAL-API-01 — local architecture exception

**Date:** 2026-12-22<br>
**Scope:** API repository, existing journey CLI only<br>
**Freeze:** Architecture Freeze V1.0 remains unchanged

## Exception

The existing `scripts/journey_processor.php` batch interface now accepts `--remote-source` with its existing `--batch-dry-run` and `--batch-execute` modes. It extends the current recurring reconciliation path; it does not add a second pairing or calculation engine.

The source-aware batch reuses:

1. Existing bounded candidate enumeration and `JourneyBatchProcessor` pagination/checkpoint handling.
2. `RemoteJourneyCliProcessor` for each worker/station/local-date identity.
3. `JourneySharedExecutionService::evaluateRemoteSource()` for the existing lock, `ScheduledShiftMaterializationService`, source-evidence evaluator, conditional Level 2, J1 V1.2, J2 P2.2 and persisted readback.
4. Existing next-cycle retry behavior for failed candidates; only `JOURNEY_LOCK_UNAVAILABLE` receives the existing bounded pre-write retry.

The dry-run calls the read-only plan and does not materialize schedules, save a checkpoint or persist source/J1/J2 rows. The execute mode requires the existing CLI/source/J1/J2 gates plus batch and source-batch gates. Checkpoint storage can be configured outside the repository in a private service-owned directory.

## Boundaries

- `--remote-source` batch is restricted to `APP_ENV=local` plus the local `bd_admongas` identity, or the exact disposable test identity. It is not a production profile.
- No gate was enabled, no service or timer was installed, and no source policy was created.
- Existing legacy behavior and the public PunchEvent contract are unchanged.
- The API policy route stays separately gated. Remote authorization does not choose source mode.

## Verification

- `tests/v2_journey_cli_environment_tests.php`: 34 PASS / 0 FAIL, including independent remote batch gates and private checkpoint path checks.
- `tests/v2_journey_batch_processor_tests.php`: 37 PASS / 0 FAIL, including safe source-aware next-cycle diagnostics.
- `tests/v2_remote_journey_lock_retry_tests.php`: 8 PASS / 0 FAIL.
- `tests/run_v2_journey_batch_day_off_mariadb_tests.sh`: MariaDB 11.8.8 disposable socket-only run, 34 PASS / 0 FAIL; the temporary environment was removed.
- Read-only preflight/postflight SQL parsed and ran against an empty disposable schema.
- PHP syntax checks pass for the CLI and batch files.
- Existing REMOTE-19 disposable full-path result remains 60 PASS / 0 FAIL from the prior local activity; it was not rerun because its harness reads Portal3 files, which were excluded by this task's scope. No hardware acceptance is implied.

## Remaining production gates

The target database shape, Portal3-owned identity table, dedicated secrets, explicit API grants, production process identity, Plesk host permissions, and timer cadence require their own review. The unit template is not executable as a production release under the current local-only profile.
