-- CHECADOR FINAL API — portable, read-only schema metadata inventory.
-- Select the intended database in phpMyAdmin before running this file.
-- Every query is limited to information_schema and the selected schema.
-- No application rows, credentials, grants, JWTs, biometric values, or secrets are read.

-- 1. Selected target and SQL principal. Review the values before comparing metadata.
SELECT DATABASE() AS selected_schema,
       VERSION() AS server_version,
       @@hostname AS server_hostname,
       @@port AS server_port,
       @@socket AS server_socket,
       CURRENT_USER() AS sql_account;

-- 2. Present API, Portal3, and legacy dependency tables with engine and collation.
SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME LIKE 'op_rh_v2_%'
       OR TABLE_NAME IN (
           'op_rh_personal',
           'op_rh_localidades',
           'op_rh_personal_localidad_version',
           'tb_estaciones',
           'tb_usuarios',
           'op_rh_v2_portal_worker_identity',
           'op_rh_v2_portal_worker_identity_audit',
           'op_rh_v2_portal_remote_attendance_authorizations',
           'op_rh_v2_portal_remote_attendance_authorization_audit',
           'op_rh_v2_marcaciones_intentos_auditoria'
       ))
ORDER BY TABLE_NAME;

-- 3. Expected externally owned Portal3 and legacy dependency presence.
SELECT expected.table_name,
       CASE WHEN actual.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS schema_status,
       actual.ENGINE,
       actual.TABLE_COLLATION
FROM (
    SELECT 'op_rh_personal' AS table_name
    UNION ALL SELECT 'op_rh_localidades'
    UNION ALL SELECT 'op_rh_personal_localidad_version'
    UNION ALL SELECT 'tb_estaciones'
    UNION ALL SELECT 'tb_usuarios'
    UNION ALL SELECT 'op_rh_v2_portal_worker_identity'
    UNION ALL SELECT 'op_rh_v2_portal_worker_identity_audit'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorizations'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit'
    UNION ALL SELECT 'op_rh_v2_marcaciones_intentos_auditoria'
) expected
LEFT JOIN information_schema.TABLES actual
  ON actual.TABLE_SCHEMA = DATABASE() AND actual.TABLE_NAME = expected.table_name
ORDER BY expected.table_name;

-- 4. Columns, types, nullability, defaults, generated expressions, and ordering.
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
       COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME LIKE 'op_rh_v2_%'
       OR TABLE_NAME IN ('op_rh_personal','op_rh_localidades','op_rh_personal_localidad_version','tb_estaciones','tb_usuarios'))
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 5. Index columns and order.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME LIKE 'op_rh_v2_%'
       OR TABLE_NAME IN ('op_rh_personal','op_rh_localidades','op_rh_personal_localidad_version','tb_estaciones','tb_usuarios'))
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 6. Foreign keys and referential actions.
SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION,
       k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
       r.UPDATE_RULE, r.DELETE_RULE
FROM information_schema.KEY_COLUMN_USAGE k
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
 AND r.TABLE_NAME = k.TABLE_NAME
WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND (k.TABLE_NAME LIKE 'op_rh_v2_%'
       OR k.TABLE_NAME IN ('op_rh_personal_localidad_version','op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations'))
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;

-- 7. CHECK constraints. MariaDB/MySQL versions may expose different CHECK metadata.
SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS tc
JOIN information_schema.CHECK_CONSTRAINTS cc
  ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA = DATABASE() AND tc.CONSTRAINT_TYPE = 'CHECK'
  AND (tc.TABLE_NAME LIKE 'op_rh_v2_%'
       OR tc.TABLE_NAME IN ('op_rh_personal_localidad_version','op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations'))
ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_NAME;

-- 8. Triggers on API and Portal3 dependency tables; includes code, not application data.
SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION,
       ACTION_ORIENTATION, ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND (EVENT_OBJECT_TABLE LIKE 'op_rh_v2_%'
       OR EVENT_OBJECT_TABLE IN ('op_rh_personal_localidad_version','op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations'))
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

-- 9. Views and routine signatures without DEFINER or routine source text.
SELECT TABLE_NAME AS view_name, CHECK_OPTION, IS_UPDATABLE, SECURITY_TYPE
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME LIKE 'op_rh_v2_%' OR TABLE_NAME LIKE 'v2_%')
ORDER BY TABLE_NAME;

SELECT ROUTINE_NAME, ROUTINE_TYPE, DATA_TYPE, IS_DETERMINISTIC, SQL_DATA_ACCESS, SECURITY_TYPE
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND (ROUTINE_NAME LIKE 'op_rh_v2_%' OR ROUTINE_NAME LIKE 'checador_%' OR ROUTINE_NAME LIKE 'v2_%')
ORDER BY ROUTINE_TYPE, ROUTINE_NAME;
