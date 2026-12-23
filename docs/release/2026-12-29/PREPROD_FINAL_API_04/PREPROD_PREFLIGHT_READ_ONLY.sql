-- Solo lectura para Plesk. No depende del esquema que plesk db selecciona por defecto.
-- Todos los objetos de aplicación se consultan con TABLE_SCHEMA literal.
SELECT 'bd_admongas_v2_preprod' AS target_schema,
       DATABASE() AS plesk_selected_schema,
       VERSION() AS server_version,
       @@hostname AS server_hostname,
       @@port AS server_port,
       @@server_id AS server_id,
       @@datadir AS server_datadir,
       @@character_set_database AS database_charset,
       @@collation_database AS database_collation,
       CURRENT_USER() AS sql_account;

-- Deben existir bases y padres existentes. Identidad/autorización son de propiedad Portal3.
SELECT expected.table_name,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS object_state,
       t.ENGINE,
       t.TABLE_COLLATION
FROM (
  SELECT 'tb_usuarios' table_name UNION ALL
  SELECT 'op_rh_personal' UNION ALL SELECT 'op_rh_localidades' UNION ALL
  SELECT 'op_rh_v2_marcaciones_crudas' UNION ALL SELECT 'op_rh_v2_jornadas_programadas' UNION ALL
  SELECT 'op_rh_v2_pareos_jornada' UNION ALL SELECT 'op_rh_v2_calculos_jornada' UNION ALL
  SELECT 'op_rh_v2_portal_worker_identity' UNION ALL SELECT 'op_rh_v2_portal_worker_identity_audit' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorizations' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit' UNION ALL
  SELECT 'op_rh_v2_marcaciones_intentos_auditoria' UNION ALL
  SELECT 'op_rh_v2_portal_capture_operations' UNION ALL SELECT 'op_rh_v2_portal_capture_challenges' UNION ALL
  SELECT 'op_rh_v2_portal_capture_confirm_requests' UNION ALL SELECT 'op_rh_v2_portal_capture_service_nonces' UNION ALL
  SELECT 'op_rh_v2_portal_capture_audit' UNION ALL
  SELECT 'op_rh_v2_attendance_source_policy_versions' UNION ALL
  SELECT 'op_rh_v2_source_completeness_evaluations'
  UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence'
  UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence_revisions'
  UNION ALL SELECT 'op_rh_v2_m06_responsibility_versions'
) expected
LEFT JOIN information_schema.TABLES t
  ON t.TABLE_SCHEMA='bd_admongas_v2_preprod' AND t.TABLE_NAME=expected.table_name
ORDER BY expected.table_name;

-- Tipos/nulabilidad actuales de las columnas que las migraciones modifican o referencian.
SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,CHARACTER_SET_NAME,COLLATION_NAME,EXTRA
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND (
    (TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME IN ('id','event_uuid','id_dispositivo','referencia_externa_personal','source_timestamp_raw')) OR
    (TABLE_NAME='op_rh_v2_jornadas_programadas' AND COLUMN_NAME IN ('id','id_personal','id_estacion')) OR
    (TABLE_NAME='op_rh_v2_pareos_jornada' AND COLUMN_NAME IN ('id','fecha_jornada_local','source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','applicable_sources_json')) OR
    (TABLE_NAME='op_rh_v2_calculos_jornada' AND COLUMN_NAME IN ('id','fecha_jornada_local','source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','estado_finalidad')) OR
    (TABLE_NAME='op_rh_v2_portal_worker_identity' AND COLUMN_NAME IN ('id','id_usuario','id_personal','estado')) OR
    (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND COLUMN_NAME IN ('identity_id','workplace_id','estado','permission_key','valido_desde_utc','valido_hasta_utc')) OR
    (TABLE_NAME='op_rh_v2_incidencias_revisiones' AND COLUMN_NAME IN ('id','id_politica_m11','id_m06_authorization_evidence','id_m06_responsibility_version','modalidad_autorizacion_m06','creado_at_utc')) OR
    (TABLE_NAME='op_rh_v2_m06_authorization_evidence' AND COLUMN_NAME IN ('id','id_localidad','id_politica_m11')) OR
    (TABLE_NAME='tb_usuarios' AND COLUMN_NAME='id') OR
    (TABLE_NAME='op_rh_personal' AND COLUMN_NAME='id') OR
    (TABLE_NAME='op_rh_localidades' AND COLUMN_NAME='id')
  )
ORDER BY TABLE_NAME,ORDINAL_POSITION;

-- Debe existir la clave única RAW física compuesta en este orden. La migración no la reemplaza.
SELECT INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod' AND TABLE_NAME='op_rh_v2_marcaciones_crudas'
ORDER BY INDEX_NAME,SEQ_IN_INDEX;

-- Portal3-owned identity/authorization indexes: compare to their handed-off SQL.
SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
                     'op_rh_v2_portal_remote_attendance_authorizations',
                     'op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX;

-- FKs actuales, sobre todo signedness de las claves INT/BIGINT de Portal3 y padres RH.
SELECT kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.COLUMN_NAME,
       kcu.REFERENCED_TABLE_NAME,kcu.REFERENCED_COLUMN_NAME,
       child.COLUMN_TYPE AS child_type,parent.COLUMN_TYPE AS parent_type,
       rc.DELETE_RULE,rc.UPDATE_RULE
FROM information_schema.KEY_COLUMN_USAGE kcu
JOIN information_schema.COLUMNS child
  ON child.TABLE_SCHEMA=kcu.TABLE_SCHEMA AND child.TABLE_NAME=kcu.TABLE_NAME AND child.COLUMN_NAME=kcu.COLUMN_NAME
LEFT JOIN information_schema.COLUMNS parent
  ON parent.TABLE_SCHEMA=kcu.REFERENCED_TABLE_SCHEMA AND parent.TABLE_NAME=kcu.REFERENCED_TABLE_NAME AND parent.COLUMN_NAME=kcu.REFERENCED_COLUMN_NAME
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
  ON rc.CONSTRAINT_SCHEMA=kcu.CONSTRAINT_SCHEMA AND rc.TABLE_NAME=kcu.TABLE_NAME AND rc.CONSTRAINT_NAME=kcu.CONSTRAINT_NAME
WHERE kcu.TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND kcu.TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations',
                         'op_rh_v2_marcaciones_crudas','op_rh_v2_jornadas_programadas',
                         'op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada')
  AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.ORDINAL_POSITION;

-- CHECK constraints existentes de las dependencias externas y de journey.
SELECT tc.TABLE_NAME,tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS tc
JOIN information_schema.CHECK_CONSTRAINTS cc
  ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA='bd_admongas_v2_preprod'
  AND tc.TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations',
                        'op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada')
  AND tc.CONSTRAINT_TYPE='CHECK'
ORDER BY tc.TABLE_NAME,tc.CONSTRAINT_NAME;

-- Collations: target SQL must not trigger an unreviewed table-wide conversion.
SELECT t.TABLE_NAME,t.ENGINE,t.TABLE_COLLATION,c.COLUMN_NAME,c.COLUMN_TYPE,c.CHARACTER_SET_NAME,c.COLLATION_NAME
FROM information_schema.TABLES t
LEFT JOIN information_schema.COLUMNS c
  ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
  AND c.COLUMN_NAME IN ('event_uuid','id_dispositivo','referencia_externa_personal','source_timestamp_raw',
                        'id','identity_id','policy_ref','source_completeness_ref')
WHERE t.TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND t.TABLE_NAME IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_jornadas_programadas',
                       'op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada',
                       'op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations')
ORDER BY t.TABLE_NAME,c.ORDINAL_POSITION;

-- Los ocho triggers listados en la evidencia deben continuar instalados y ser BEFORE UPDATE/DELETE.
SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod'
  AND EVENT_OBJECT_TABLE IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada',
                             'op_rh_v2_calculos_jornada','op_rh_v2_marcaciones_intentos_auditoria')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;

-- Portal3-owned append-only/audit triggers: compare exact names and bodies to its release.
SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod'
  AND EVENT_OBJECT_TABLE IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
                             'op_rh_v2_portal_remote_attendance_authorizations',
                             'op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;

-- Conteos de control no identificables; registrar antes y comparar tras la migración.
SELECT 'op_rh_v2_marcaciones_crudas' AS table_name,COUNT(*) AS row_count FROM `bd_admongas_v2_preprod`.`op_rh_v2_marcaciones_crudas`
UNION ALL SELECT 'op_rh_v2_pareos_jornada',COUNT(*) FROM `bd_admongas_v2_preprod`.`op_rh_v2_pareos_jornada`
UNION ALL SELECT 'op_rh_v2_calculos_jornada',COUNT(*) FROM `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada`;

-- Detenerse si cualquiera de las cinco tablas de captura existe parcialmente. Las
-- migraciones no usan IF NOT EXISTS y MariaDB DDL no convierte el archivo en transacción.
SELECT expected.table_name,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT_STOP_AND_COMPARE' END AS state
FROM (
  SELECT 'op_rh_v2_portal_capture_operations' table_name UNION ALL
  SELECT 'op_rh_v2_portal_capture_challenges' UNION ALL
  SELECT 'op_rh_v2_portal_capture_confirm_requests' UNION ALL
  SELECT 'op_rh_v2_portal_capture_service_nonces' UNION ALL
  SELECT 'op_rh_v2_portal_capture_audit' UNION ALL
  SELECT 'op_rh_v2_attendance_source_policy_versions' UNION ALL
  SELECT 'op_rh_v2_source_completeness_evaluations'
) expected
LEFT JOIN information_schema.TABLES t
  ON t.TABLE_SCHEMA='bd_admongas_v2_preprod' AND t.TABLE_NAME=expected.table_name
ORDER BY expected.table_name;
