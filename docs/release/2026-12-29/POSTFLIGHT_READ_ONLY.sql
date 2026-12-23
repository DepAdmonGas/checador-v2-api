-- POSTFLIGHT de solo lectura. Ejecutar después de una instalación autorizada, en el esquema seleccionado.
-- No lee filas de aplicación; no cambia datos, estructura, variables ni sesiones.
-- Ejecutar una vez en cada ambiente y comparar los result sets localmente.
-- Fuente de objetos esperados: MIGRATION_MANIFEST.tsv; no reemplaza la revisión de DDL.
-- Dependencias externas Portal3 se marcan en la última consulta y se describen en PORTAL3_IDENTITY_SCHEMA_COMPATIBILITY_20261222.md.

SELECT DATABASE() AS selected_schema, VERSION() AS server_version, @@hostname AS server_hostname,
       @@port AS server_port, @@socket AS server_socket, CURRENT_USER() AS sql_account;

-- Tablas tocadas por el conjunto de migraciones candidatas (incluye ALTER de existentes).
SELECT e.table_name AS expected_table,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS schema_status,
       t.ENGINE AS engine, t.TABLE_COLLATION AS table_collation
FROM (
    SELECT 'op_rh_v2_ajustes_administrativos' AS table_name
    UNION ALL SELECT 'op_rh_v2_attendance_policy_versions' AS table_name
    UNION ALL SELECT 'op_rh_v2_attendance_source_policy_versions' AS table_name
    UNION ALL SELECT 'op_rh_v2_calculos_jornada' AS table_name
    UNION ALL SELECT 'op_rh_v2_calculos_segmentos' AS table_name
    UNION ALL SELECT 'op_rh_v2_comparaciones_discrepancias' AS table_name
    UNION ALL SELECT 'op_rh_v2_comparaciones_encabezado' AS table_name
    UNION ALL SELECT 'op_rh_v2_comparaciones_legacy_capturas' AS table_name
    UNION ALL SELECT 'op_rh_v2_comparaciones_legacy_incidencias' AS table_name
    UNION ALL SELECT 'op_rh_v2_coverage_policies' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivo_credenciales' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivo_estacion_historial' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivo_generaciones' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivo_identidad_personal' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivo_telemetria' AS table_name
    UNION ALL SELECT 'op_rh_v2_dispositivos' AS table_name
    UNION ALL SELECT 'op_rh_v2_durable_snapshot_manifests' AS table_name
    UNION ALL SELECT 'op_rh_v2_evaluaciones_administrativas' AS table_name
    UNION ALL SELECT 'op_rh_v2_evaluaciones_ajustes' AS table_name
    UNION ALL SELECT 'op_rh_v2_evaluaciones_incidencias' AS table_name
    UNION ALL SELECT 'op_rh_v2_incidencia_chequeos' AS table_name
    UNION ALL SELECT 'op_rh_v2_incidencias_aplicaciones' AS table_name
    UNION ALL SELECT 'op_rh_v2_incidencias_maestro' AS table_name
    UNION ALL SELECT 'op_rh_v2_incidencias_revisiones' AS table_name
    UNION ALL SELECT 'op_rh_v2_jornadas_programadas' AS table_name
    UNION ALL SELECT 'op_rh_v2_level2_window_evaluations' AS table_name
    UNION ALL SELECT 'op_rh_v2_localidades_zonas_horarias' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence_revisions' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_publication_evidence' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rule_positions' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rule_users' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rules' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_versions' AS table_name
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_workplace_control' AS table_name
    UNION ALL SELECT 'op_rh_v2_m11_configuration_audit' AS table_name
    UNION ALL SELECT 'op_rh_v2_marcaciones_crudas' AS table_name
    UNION ALL SELECT 'op_rh_v2_marcaciones_nivel2_metadata' AS table_name
    UNION ALL SELECT 'op_rh_v2_pareos_jornada' AS table_name
    UNION ALL SELECT 'op_rh_v2_pareos_marcaciones_asociadas' AS table_name
    UNION ALL SELECT 'op_rh_v2_pareos_segmentos' AS table_name
    UNION ALL SELECT 'op_rh_v2_permission_grants' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_capture_audit' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_capture_challenges' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_capture_confirm_requests' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_capture_operations' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_capture_service_nonces' AS table_name
    UNION ALL SELECT 'op_rh_v2_read_snapshot_members' AS table_name
    UNION ALL SELECT 'op_rh_v2_read_snapshots' AS table_name
    UNION ALL SELECT 'op_rh_v2_shift_assignment_read_snapshot_members' AS table_name
    UNION ALL SELECT 'op_rh_v2_shift_assignment_read_snapshots' AS table_name
    UNION ALL SELECT 'op_rh_v2_shift_template_station_lineage' AS table_name
    UNION ALL SELECT 'op_rh_v2_solicitudes_acceso_temporal' AS table_name
    UNION ALL SELECT 'op_rh_v2_source_completeness_evaluations' AS table_name
    UNION ALL SELECT 'op_rh_v2_temporary_access_biometric_alerts' AS table_name
    UNION ALL SELECT 'op_rh_v2_temporary_access_device_rate_events' AS table_name
    UNION ALL SELECT 'op_rh_v2_temporary_access_pin_attempts' AS table_name
    UNION ALL SELECT 'op_rh_v2_temporary_access_pin_device_limit' AS table_name
    UNION ALL SELECT 'op_rh_v2_turnos_asignaciones' AS table_name
    UNION ALL SELECT 'op_rh_v2_turnos_audit_log' AS table_name
    UNION ALL SELECT 'op_rh_v2_turnos_plantillas' AS table_name
    UNION ALL SELECT 'op_rh_v2_turnos_segmentos' AS table_name
) e
LEFT JOIN information_schema.TABLES t
  ON t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=e.table_name
ORDER BY e.table_name;

-- Forma real de todas las tablas V2: columnas, orden, tipos, nulabilidad, default y generación.
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
       COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_%'
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- Índices reales, columnas y orden.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_%'
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- Claves foráneas reales y reglas referenciales.
SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME,
       REFERENCED_COLUMN_NAME, POSITION_IN_UNIQUE_CONSTRAINT
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_%'
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION;

-- Checks visibles en esta versión de MariaDB.
SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS tc
JOIN information_schema.CHECK_CONSTRAINTS cc
  ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME LIKE 'op_rh_v2_%'
  AND tc.CONSTRAINT_TYPE='CHECK'
ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_NAME;

-- Triggers instalados sobre tablas V2. ACTION_STATEMENT solo muestra definición de código.
SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION,
       ACTION_ORIENTATION, ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE LIKE 'op_rh_v2_%'
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

-- Dependencias externas del API y marcador de tabla de auditoría SOLO preprod.
SELECT expected.table_name,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS schema_status
FROM (
    SELECT 'op_rh_v2_portal_worker_identity' AS table_name
    UNION ALL SELECT 'op_rh_v2_portal_worker_identity_audit'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorizations'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit'
    UNION ALL SELECT 'op_rh_personal'
    UNION ALL SELECT 'op_rh_localidades'
    UNION ALL SELECT 'tb_usuarios'
    UNION ALL SELECT 'op_rh_v2_marcaciones_intentos_auditoria'
) expected
LEFT JOIN information_schema.TABLES t
  ON t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=expected.table_name
ORDER BY expected.table_name;
