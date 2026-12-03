# CHECADOR V2 — BATCH E2E DATABASE ISOLATION ADDENDUM V1.0

**Status:** Owner-authorized, API test profile only
**Date:** 2026-12-03
**Scope:** `scripts/journey_batch_runtime.php` database boundary only

## 1. Authorization and purpose

The owner expressly authorized extending the existing API E2E isolation profile to the canonical batch database guard. This addendum records only that bounded exception. It does not modify Architecture Freeze, J1/J2, Level 2, SERVICE authorization, or any operational database destination.

## 2. Existing operational boundary

For non-PREPROD batch execution, the existing operational target remains `bd_admongas` over a local connection. PREPROD continues to use its separate `JourneyEnvironmentProfile` authorization and exact socket/server identity checks. No other database name or host is authorized by this addendum.

## 3. E2E-only database exception

The batch may use `checador_batch_isolated_v1` only when all of these checks pass:

- `PHP_SAPI` is `cli`.
- `CHECADOR_E2E_ISOLATED=1` and `APP_ENV=test` are explicitly present.
- `DB_HOST=localhost` and `DB_NAME=checador_batch_isolated_v1`.
- The connected transport is a Unix socket and the effective `DATABASE()` is exactly the synthetic database.
- The existing `ChecadorE2EIsolation::verify()` accepts the effective connection identity, including its private temporary socket, port 0, disabled networking, temporary datadir and MariaDB process ownership/command line.
- The canonical SERVICE principal grant, institutional scope, current grant validity, physical-to-canonical station mappings, and origin/destination scope checks still pass unchanged.

The environment flags or database name alone do not authorize access. An operational schema presented as the E2E schema, an unverified connection, or any failed authorization check is denied before batch writes. The batch does not create SERVICE grants or institutional scope.

When the authorized E2E child process inherits an explicitly empty `DB_PASS` through PHP `proc_open()`, the runtime restores that empty value only after the exact E2E environment predicate passes. This accommodates disposable socket-only fixtures configured with an empty local password; it does not supply or alter a credential for operational profiles. The connected server is still rejected unless the full isolation attestation succeeds before batch work.

## 4. Security and behavior invariants

This exception is unavailable to HTTP/FPM, PREPROD, production, TCP connections, or any database except the attested disposable E2E instance. It does not change permissions, the operational checkpoint derivation, locks, pagination, execution gates, J1/J2 processing, Level 2 evaluation, or automatic lateness classification. All existing operational profile checks remain in force.
