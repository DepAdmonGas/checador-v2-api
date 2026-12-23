-- Firmas por objeto. Comparar salida batch sin cabeceras con el TSV de la fase.
SELECT 'TABLES', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(TABLE_TYPE,ENGINE,TABLE_COLLATION,ROW_FORMAT),256) digest
  FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'COLUMNS', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(ORDINAL_POSITION,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION),256) digest
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'STATISTICS', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,INDEX_TYPE,IGNORED),256) digest
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'KEY_COLUMN_USAGE', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(CONSTRAINT_NAME,ORDINAL_POSITION,COLUMN_NAME,REFERENCED_TABLE_SCHEMA=DATABASE(),REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME),256) digest
  FROM information_schema.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'REFERENTIAL_CONSTRAINTS', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME),256) digest
  FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'CHECK_CONSTRAINTS', TABLE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT TABLE_NAME, SHA2(JSON_ARRAY(CONSTRAINT_NAME,CHECK_CLAUSE),256) digest
  FROM information_schema.CHECK_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY TABLE_NAME ORDER BY BINARY TABLE_NAME;
SELECT 'TRIGGERS', EVENT_OBJECT_TABLE, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT EVENT_OBJECT_TABLE, SHA2(JSON_ARRAY(TRIGGER_NAME,ACTION_ORDER,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT,SQL_MODE,CHARACTER_SET_CLIENT,COLLATION_CONNECTION,DATABASE_COLLATION),256) digest
  FROM information_schema.TRIGGERS
  WHERE TRIGGER_SCHEMA=DATABASE() AND LEFT(EVENT_OBJECT_TABLE,9)='op_rh_v2_' AND EVENT_OBJECT_TABLE NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
) metadata_rows
GROUP BY EVENT_OBJECT_TABLE ORDER BY BINARY EVENT_OBJECT_TABLE;
SELECT 'ROUTINES', ROUTINE_NAME, COUNT(*),
       SHA2(GROUP_CONCAT(digest ORDER BY BINARY digest SEPARATOR ''),256)
FROM (
  SELECT ROUTINE_NAME, SHA2(JSON_ARRAY(ROUTINE_NAME,ROUTINE_TYPE,DTD_IDENTIFIER,ROUTINE_DEFINITION,SQL_DATA_ACCESS,SECURITY_TYPE,SQL_MODE,CHARACTER_SET_CLIENT,COLLATION_CONNECTION,DATABASE_COLLATION),256) digest
  FROM information_schema.ROUTINES
  WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='m06_required_trigger_count'
) metadata_rows
GROUP BY ROUTINE_NAME ORDER BY BINARY ROUTINE_NAME;
