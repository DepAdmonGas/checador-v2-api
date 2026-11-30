# Temporary Access — indexed PunchEvent binding migration plan

**Status:** implementation and schema validated in disposable synthetic MariaDB 10.11.19 and 11.8.8.
**Operational use:** NOT APPROVED / NOT EXECUTED.
**Contract:** V1.0 unchanged.
**Architecture Freeze:** V1.0 unchanged.

## Scope and verified schema assumptions

The existing `op_rh_v2_solicitudes_acceso_temporal.successful_validation_uuid` is `VARCHAR(64)` and has the unique index `idx_successful_validation`. Raw `event_uuid` is `VARCHAR(64)` under the table's `utf8mb4_unicode_ci` collation; idempotency is scoped by the existing unique index `(id_dispositivo,event_uuid)`. The proposed link column is also `VARCHAR(64) utf8mb4_unicode_ci` and is deliberately not unique or indexed. PHP compares linked UUIDs with `hash_equals()` so a case-folding SQL collation never decides whether two opaque identifiers are equal.

The migration explicitly requests `ALGORITHM=INSTANT`, so MariaDB fails rather than silently falling back to a table-copy algorithm. The exact two-column ALTER succeeded on synthetic MariaDB 10.11.19 and 11.8.8. MariaDB 10.11.19 also accepted those additions with `ALGORITHM=INSTANT` on an InnoDB fixture matching the relevant table/index shape. The owner reports the PREPROD tables are InnoDB on 10.11.19, but their full live definitions were not independently inspected here; the explicit algorithm makes an incompatibility fail closed. [ALTER TABLE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-table), [InnoDB instant ADD COLUMN](https://mariadb.com/docs/server/server-usage/storage-engines/innodb/innodb-online-ddl/instant-add-column-for-innodb), [character sets and collations](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/setting-character-sets-and-collations).

An isolated metadata-lock check on MariaDB 10.11.19 held a transaction reading the target InnoDB table. The ALTER waited and returned error 1205 after the test's one-second `lock_wait_timeout`; after releasing the transaction, the same `ALGORITHM=INSTANT` ALTER succeeded. Instant addition avoids copying/rebuilding rows, but it still needs a metadata lock and may wait behind long-lived transactions. The operational run should drain writers and use a short, reviewed session timeout; inspect blockers and retry if it expires. This does not establish the exact lock duration or contention of the PREPROD table.

The migration adds exactly two columns and no index. It reuses `idx_successful_validation` to select and lock one authorization. The additional raw event replay lookup uses the existing unique `(id_dispositivo,event_uuid)` index. The migration does not alter raw-punch history.

## Owner-reported PREPROD snapshot — repeat immediately before cutover

The owner reports MariaDB 10.11.19 on `bd_admongas_v2_preprod`; both relevant tables are InnoDB, the validation and raw-event idempotency indexes exist, there are 40 BIOMETRIC raw punches, zero `TEMPORARY_CODE` punches, zero `USED` requests, and one `EXPIRED` request. This snapshot indicates no historical USED-row backfill/reconciliation is needed for the reported state. It was not queried independently here and may become stale: repeat the read-only counts at cutover. If any `USED` authorization or `TEMPORARY_CODE` punch appears, stop and classify its exact match/context; never backfill automatically.

The owner also reports runtime grants `SELECT, INSERT, UPDATE` on temporary-access requests and `SELECT, INSERT` on raw punches and Level 2 metadata. The binding writer requires UPDATE of the two new request fields; if grants are column-level, verify both fields are covered. The reported Level 2 SELECT/INSERT matches the metadata read/insert paths reviewed. Runtime could not inspect trigger definitions; an administrative principal must verify `SHOW CREATE TRIGGER` for raw-punch protection triggers during preflight. Do not alter or disable them.

## State rules

- `LEGACY_REVIEW`: migration default. Historical `USED` rows are not new authorization capacity. No automatic backfill is performed. A historical exact retry is accepted only when an indexed `(device,event_uuid)` lookup finds a raw event whose UUID, request, validation, device, station, worker and external reference all match. It remains `LEGACY_REVIEW` and is not updated. A missing, duplicate, or mismatched historical event is rejected for manual review.
- `PENDING`: written by successful new PIN validation in the same transaction as `USED` and `successful_validation_uuid`. A lost validation ACK reads this state but does not reset it. The punch may arrive after PIN expiry, as allowed by the existing contract.
- `LINKED`: written only after the raw PunchEvent and optional Level 2 sidecar succeed, in the same transaction. Exact event replay is idempotent only if the stored raw row and its context still match. Another UUID, a missing raw row, or any inconsistent state/UUID pair fails closed.

Existing `USED` rows with no matching event may represent a delayed legitimate delivery or an interrupted/unknown case. They remain `LEGACY_REVIEW`; no automatic transition to `PENDING` is safe. The owner must decide how to reconcile these rows before cutover. A read-only report should classify each as exactly one matching event, none, multiple, or context mismatch. No historical row is changed by this implementation or test.

## Read-only PREPROD preflight — not executed

Run from an authorized Plesk shell with an already-protected MariaDB client option file supplied through `MARIADB_CLIENT_CNF`; do not put a password on the command line.

```bash
mariadb --defaults-extra-file="$MARIADB_CLIENT_CNF" --database=bd_admongas_v2_preprod --table <<'SQL'
SELECT DATABASE() AS schema_name, VERSION() AS server_version,
       CURRENT_USER() AS sql_principal, @@hostname AS host_name,
       @@socket AS socket_path, @@port AS port;
SHOW CREATE TABLE op_rh_v2_solicitudes_acceso_temporal;
SHOW FULL COLUMNS FROM op_rh_v2_solicitudes_acceso_temporal;
SHOW INDEX FROM op_rh_v2_solicitudes_acceso_temporal;
SHOW CREATE TABLE op_rh_v2_marcaciones_crudas;
SHOW INDEX FROM op_rh_v2_marcaciones_crudas;
SHOW GRANTS FOR CURRENT_USER;

SELECT s.id, s.request_uuid, s.successful_validation_uuid,
       s.id_dispositivo, s.id_estacion, s.id_personal_resuelto,
       COUNT(p.id) AS raw_rows_for_validation,
       SUM(p.id IS NOT NULL
           AND JSON_UNQUOTE(JSON_EXTRACT(p.metadata_json,'$.request_uuid')) = s.request_uuid
           AND p.id_dispositivo = s.id_dispositivo
           AND p.id_estacion_resuelta = s.id_estacion
           AND p.id_personal_resuelto = s.id_personal_resuelto
           AND p.referencia_externa_personal = s.referencia_externa_personal) AS exact_context_rows
FROM op_rh_v2_solicitudes_acceso_temporal AS s
LEFT JOIN op_rh_v2_marcaciones_crudas AS p
  ON p.metodo_captura = 'TEMPORARY_CODE'
 AND JSON_UNQUOTE(JSON_EXTRACT(p.metadata_json,'$.validation_uuid')) = s.successful_validation_uuid
WHERE s.status = 'USED'
GROUP BY s.id, s.request_uuid, s.successful_validation_uuid,
         s.id_dispositivo, s.id_estacion, s.id_personal_resuelto
HAVING raw_rows_for_validation <> 1 OR exact_context_rows <> 1
ORDER BY s.id;
SQL
```

The last query is read-only but can scan historical JSON metadata. Schedule it off peak and review its query plan/runtime before use on a large PREPROD table. It reports identifiers/context only; it never selects PIN hashes. Any returned row is a cutover blocker requiring owner review. Before migration, also count all `USED` rows with zero, one, and multiple matching events; do not interpret the absence of a matching raw row as unused authorization.

## Backup, migration, and coordinated cutover — proposed only

1. Capture and verify the exact server/schema/principal, table definitions, indexes, row counts, grants and read-only reconciliation output above. Confirm InnoDB, free disk, backups, and maintenance/rollback window with the owner.
2. Drain and stop every old API PHP worker that can accept `TEMPORARY_CODE`. Do not allow old and new writers to coexist. Keep the route unavailable during schema/code transition.
3. Make a protected, verified backup using the institution's configured client file and an owner-selected private backup directory:

   ```bash
   test -n "$MARIADB_CLIENT_CNF" && test -n "$BACKUP_DIR"
   umask 077
   install -d -m 0700 "$BACKUP_DIR"
   mariadb-dump --defaults-extra-file="$MARIADB_CLIENT_CNF" \
     --single-transaction --quick bd_admongas_v2_preprod \
     op_rh_v2_solicitudes_acceso_temporal op_rh_v2_marcaciones_crudas \
     > "$BACKUP_DIR/temporary-access-before-binding.sql"
   sha256sum "$BACKUP_DIR/temporary-access-before-binding.sql"
   ```

4. Immediately before the change, repeat the no-`USED` / no-`TEMPORARY_CODE` counts, verify the effective API database and trigger definitions with an administrative account, and record the state. With all old PHP workers drained, set a short reviewed session `lock_wait_timeout` (the isolated lock test used 1 second), then apply `migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql` using the separately approved migration identity. Its `ALGORITHM=INSTANT` clause must succeed; if it times out or is unsupported, keep the endpoint closed, inspect transactions/schema, and do not remove the clause to allow a table-copy fallback. Do not use the runtime principal for DDL unless separately authorized.
5. Read back both columns, the default, collation, and unchanged unique indexes. Verify row counts and compare the preflight historical report. All existing rows must show `LEGACY_REVIEW` and `NULL` link unless a separately approved reconciliation has occurred.
6. Deploy the application that writes `PENDING` on successful validation and `LINKED` atomically with event/sidecar persistence. Verify all old workers are gone before restoring the endpoint. Use only a specifically authorized synthetic/controlled validation procedure; do not generate an unapproved real punch.
7. Review logs without secrets, verify error/retry behavior, and monitor deadlocks. A transaction error rolls back event, sidecar, and binding; the authorization remains `USED/PENDING` for retry with the same `validation_uuid` and `event_uuid`.

The runtime already needs SELECT/UPDATE on the authorization table and INSERT/SELECT on the raw table for validation and idempotency. If grants are column-level, the new runtime needs SELECT on both added fields and UPDATE on both added fields. No additional index privilege, table, grant, or global `event_uuid` uniqueness is required. The migration principal separately needs `ALTER`. Verify actual grants; do not broaden them speculatively.

## Rollback and recovery — proposed only

- The published pre-binding writer has no binding-aware gate for `capture_method=TEMPORARY_CODE`; retaining the columns does not constrain that writer. Safe recovery is to keep the binding-compatible writer and roll forward with a corrected compatible release. If reverting to the old writer is unavoidable, the fail-closed mechanism is to configure and verify a deny for all `POST /api/v2/punch-events` at the effective Apache/Nginx edge until compatible code is restored. That blocks BIOMETRIC and other punch ingestion too. The Plesk edge rule is not configured or verified by this task. Do not reopen the old endpoint selectively unless a separately verified edge rule can distinguish request bodies safely.
- If application validation fails before reopening the endpoint, keep the punch-events endpoint closed as above and correct/redeploy the new compatible build. Keep both columns and all values.
- If a transaction fails, retry using the same validation and event UUIDs. `PENDING` and a NULL link must remain; the next successful transaction creates the event, optional sidecar and `LINKED` state atomically.
- `migraciones/v2/2026_11_30_000001_rollback_v2_temporary_access_punch_binding.sql` intentionally does not drop columns. Never remove populated linkage fields as emergency rollback. Physical column removal would need separate owner approval, verified zero-link/pending counts, backup and a reviewed migration.
- Legacy rows are never backfilled automatically. Preserve `LEGACY_REVIEW`; an exact existing event can be replayed without state mutation, while unresolved rows remain blocked pending an independent owner-approved reconciliation policy.

## Scope and B01 metadata inventory

No contract or Architecture Freeze change is included. Repository code/test payloads currently use ordinary technical keys `firmware`, `sensor.state`, `fixture`, and `synthetic`, plus the authorized top-level `request_uuid` / `validation_uuid` pair for `TEMPORARY_CODE`; these remain accepted by the implemented field-name checks. Sensitive-name detection remains heuristic. A secret under a benign key cannot be identified, and a closed metadata catalog would require a separate contract proposal.
