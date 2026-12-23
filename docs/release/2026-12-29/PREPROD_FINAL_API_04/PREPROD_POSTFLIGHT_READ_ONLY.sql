-- Solo lectura y esquema explícito; ejecutar después de una instalación autorizada.
SELECT 'bd_admongas_v2_preprod' AS expected_schema,DATABASE() AS plesk_selected_schema,
       VERSION() AS server_version,@@hostname AS server_hostname,@@port AS server_port,
       @@server_id AS server_id,@@datadir AS server_datadir,
       @@character_set_database AS database_charset,@@collation_database AS database_collation;

-- Deben existir las siete tablas de las migraciones incluidas.
SELECT expected.table_name,CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS state,
       t.ENGINE,t.TABLE_COLLATION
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

SELECT expected.table_name,CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS external_dependency_state,
       t.ENGINE,t.TABLE_COLLATION
FROM (
  SELECT 'op_rh_v2_portal_worker_identity' table_name UNION ALL
  SELECT 'op_rh_v2_portal_worker_identity_audit' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorizations' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit'
) expected
LEFT JOIN information_schema.TABLES t
 ON t.TABLE_SCHEMA='bd_admongas_v2_preprod' AND t.TABLE_NAME=expected.table_name
ORDER BY expected.table_name;

-- RAW debe permitir NULL sólo para id_dispositivo y las dos referencias de origen.
SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,CHARACTER_SET_NAME,COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND ((TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME IN ('id_dispositivo','referencia_externa_personal','source_timestamp_raw'))
    OR (TABLE_NAME='op_rh_v2_pareos_jornada' AND COLUMN_NAME IN ('source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','applicable_sources_json'))
    OR (TABLE_NAME='op_rh_v2_calculos_jornada' AND COLUMN_NAME IN ('source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution','estado_finalidad')))
ORDER BY TABLE_NAME,ORDINAL_POSITION;

-- Las claves compuestas y FK de instalación deben seguir visibles con tipos idénticos.
SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND TABLE_NAME IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_portal_capture_operations',
                     'op_rh_v2_portal_capture_challenges','op_rh_v2_portal_capture_confirm_requests',
                     'op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada')
ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX;

SELECT kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.COLUMN_NAME,kcu.REFERENCED_TABLE_NAME,
       kcu.REFERENCED_COLUMN_NAME,child.COLUMN_TYPE AS child_type,parent.COLUMN_TYPE AS parent_type
FROM information_schema.KEY_COLUMN_USAGE kcu
JOIN information_schema.COLUMNS child
 ON child.TABLE_SCHEMA=kcu.TABLE_SCHEMA AND child.TABLE_NAME=kcu.TABLE_NAME AND child.COLUMN_NAME=kcu.COLUMN_NAME
JOIN information_schema.COLUMNS parent
 ON parent.TABLE_SCHEMA=kcu.REFERENCED_TABLE_SCHEMA AND parent.TABLE_NAME=kcu.REFERENCED_TABLE_NAME AND parent.COLUMN_NAME=kcu.REFERENCED_COLUMN_NAME
WHERE kcu.TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND kcu.TABLE_NAME IN ('op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges',
                         'op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_audit',
                         'op_rh_v2_source_completeness_evaluations','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada',
                         'op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations')
  AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.ORDINAL_POSITION;

SELECT tc.TABLE_NAME,tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS tc
JOIN information_schema.CHECK_CONSTRAINTS cc
  ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA='bd_admongas_v2_preprod'
  AND tc.TABLE_NAME IN ('op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges',
                        'op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_audit',
                        'op_rh_v2_attendance_source_policy_versions','op_rh_v2_source_completeness_evaluations')
  AND tc.CONSTRAINT_TYPE='CHECK'
ORDER BY tc.TABLE_NAME,tc.CONSTRAINT_NAME;

-- Ocho triggers previos permanecen. Capture/source añade triggers append-only propios.
SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod'
  AND EVENT_OBJECT_TABLE IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada',
                             'op_rh_v2_calculos_jornada','op_rh_v2_marcaciones_intentos_auditoria',
                             'op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges',
                             'op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_audit',
                             'op_rh_v2_attendance_source_policy_versions','op_rh_v2_source_completeness_evaluations')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;

SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
                     'op_rh_v2_portal_remote_attendance_authorizations',
                     'op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX;

SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod'
  AND EVENT_OBJECT_TABLE IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
                             'op_rh_v2_portal_remote_attendance_authorizations',
                             'op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;

-- Comparar estos agregados con la salida PREPROD_PREFLIGHT_READ_ONLY.sql.
SELECT 'op_rh_v2_marcaciones_crudas' AS table_name,COUNT(*) AS row_count FROM `bd_admongas_v2_preprod`.`op_rh_v2_marcaciones_crudas`
UNION ALL SELECT 'op_rh_v2_pareos_jornada',COUNT(*) FROM `bd_admongas_v2_preprod`.`op_rh_v2_pareos_jornada`
UNION ALL SELECT 'op_rh_v2_calculos_jornada',COUNT(*) FROM `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada`;
