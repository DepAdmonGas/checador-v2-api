-- PROD-API-DEVICE-BOOTSTRAP-02. Select the approved API database in phpMyAdmin first.
-- Run the metadata block first; run the data block only if its tables and columns exist.
START TRANSACTION READ ONLY;
SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @@hostname AS server_host, @@server_id AS server_id, CURRENT_USER() AS sql_principal;

SELECT table_name, engine, table_collation
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND (table_name LIKE 'op!_rh!_v2!_%' ESCAPE '!'
       OR table_name IN ('tb_estaciones','op_rh_localidades','tb_usuarios',
                         'op_rh_personal','op_rh_personal_acceso','op_rh_personal_localidad_version'))
ORDER BY table_name;

SELECT table_name, ordinal_position, column_name, column_type, is_nullable, extra, collation_name
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name IN (
  'op_rh_v2_dispositivos','op_rh_v2_dispositivo_credenciales','op_rh_v2_dispositivo_identidad_personal',
  'op_rh_v2_device_link_tokens','op_rh_v2_device_biometric_grants','op_rh_v2_device_operation_requests',
  'op_rh_v2_admin_pin','op_rh_v2_admin_pin_limit','op_rh_v2_admin_session',
  'op_rh_v2_dispositivo_estacion_historial','op_rh_v2_dispositivo_generaciones',
  'op_rh_v2_dispositivo_telemetria','op_rh_v2_marcaciones_nivel2_metadata',
  'op_rh_v2_marcaciones_crudas','op_rh_v2_marcaciones_intentos_auditoria',
  'op_rh_v2_m11_configuration_audit','op_rh_v2_permission_grants','op_rh_v2_device_bootstrap_audit',
  'op_rh_v2_localidades_zonas_horarias','op_rh_v2_solicitudes_acceso_temporal',
  'op_rh_v2_temporary_access_pin_attempts','op_rh_v2_temporary_access_pin_device_limit',
  'op_rh_personal_localidad_version','op_rh_personal','op_rh_personal_acceso')
ORDER BY table_name, ordinal_position;

SELECT table_name, index_name, non_unique, seq_in_index, column_name, sub_part
FROM information_schema.statistics
WHERE table_schema = DATABASE() AND table_name LIKE 'op!_rh!_v2!_%' ESCAPE '!'
ORDER BY table_name, index_name, seq_in_index;

SELECT table_name, constraint_name, constraint_type
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE() AND table_name LIKE 'op!_rh!_v2!_%' ESCAPE '!'
ORDER BY table_name, constraint_name;

SELECT event_object_table, trigger_name, action_timing, event_manipulation
FROM information_schema.triggers
WHERE trigger_schema = DATABASE()
  AND event_object_table IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_marcaciones_intentos_auditoria')
ORDER BY event_object_table, trigger_name;
ROLLBACK;

-- Esmegas only. Confirm that 6 is the physical station before interpreting the counts.
START TRANSACTION READ ONLY;
SELECT e.id AS physical_station_id, e.nombre, e.estatus, e.numlista,
       (SELECT COUNT(*) FROM tb_estaciones s WHERE s.numlista = e.numlista) AS physical_matches,
       (SELECT COUNT(*) FROM op_rh_localidades l WHERE l.numlista = e.numlista) AS locality_matches,
       (SELECT MIN(l.id) FROM op_rh_localidades l WHERE l.numlista = e.numlista) AS candidate_locality_id
FROM tb_estaciones e WHERE e.id = 6;

SELECT COUNT(*) AS registered_devices, COUNT(CASE WHEN estado = 1 THEN 1 END) AS active_devices
FROM op_rh_v2_dispositivos WHERE id_estacion = 6;

SELECT d.id AS device_id, d.uuid_dispositivo, d.nombre, d.timezone, d.estado,
       (SELECT COUNT(*) FROM op_rh_v2_dispositivo_credenciales c
        WHERE c.id_dispositivo = d.id AND c.estado = 'ACTIVE' AND c.revocado_at IS NULL
          AND c.valido_desde <= UTC_TIMESTAMP() AND (c.valido_hasta IS NULL OR c.valido_hasta > UTC_TIMESTAMP())) AS active_credentials,
       (SELECT COUNT(*) FROM op_rh_v2_device_biometric_grants g
        JOIN op_rh_v2_dispositivo_credenciales c ON c.id = g.id_credencial AND c.id_dispositivo = d.id
        WHERE g.id_dispositivo = d.id AND g.id_estacion = d.id_estacion AND g.activo = 1 AND g.revocado_at_utc IS NULL
          AND g.valido_desde_utc <= UTC_TIMESTAMP(6) AND (g.valido_hasta_utc IS NULL OR g.valido_hasta_utc > UTC_TIMESTAMP(6))
          AND c.estado = 'ACTIVE' AND c.revocado_at IS NULL AND c.valido_desde <= UTC_TIMESTAMP()
          AND (c.valido_hasta IS NULL OR c.valido_hasta > UTC_TIMESTAMP())) AS effective_biometric_grants,
       (SELECT COUNT(*) FROM op_rh_v2_dispositivo_estacion_historial h
        WHERE h.id_dispositivo = d.id AND h.valido_desde_utc <= UTC_TIMESTAMP()
          AND (h.valido_hasta_utc IS NULL OR h.valido_hasta_utc > UTC_TIMESTAMP())) AS current_station_intervals,
       (SELECT MAX(h.id_estacion) FROM op_rh_v2_dispositivo_estacion_historial h
        WHERE h.id_dispositivo = d.id AND h.valido_desde_utc <= UTC_TIMESTAMP()
          AND (h.valido_hasta_utc IS NULL OR h.valido_hasta_utc > UTC_TIMESTAMP())) AS current_interval_station
FROM op_rh_v2_dispositivos d WHERE d.id_estacion = 6 ORDER BY d.id;
ROLLBACK;

-- Worker readiness. No biometric value leaves the database. Identify the expected
-- workers from active physical-station records and verify their canonical leaves.
START TRANSACTION READ ONLY;
WITH
  clock AS (SELECT UTC_TIMESTAMP(6) AS utc),
  site AS (
    SELECT l.id AS workplace_id
    FROM tb_estaciones e JOIN op_rh_localidades l ON l.numlista = e.numlista
    WHERE e.id = 6 AND e.estatus = 0 AND LOWER(TRIM(e.nombre)) = 'esmegas' AND e.numlista > 0
      AND (SELECT COUNT(*) FROM tb_estaciones m WHERE m.numlista = e.numlista) = 1
      AND (SELECT COUNT(*) FROM op_rh_localidades m WHERE m.numlista = e.numlista) = 1
  ),
  reader AS (
    SELECT MIN(id) AS device_id FROM op_rh_v2_dispositivos WHERE id_estacion = 6
    HAVING COUNT(*) = 1 AND MIN(estado) = 1
  ),
  workers AS (SELECT id FROM op_rh_personal WHERE estado = 1 AND id_estacion = 6),
  active_membership AS (
    SELECT h.worker_id, COUNT(*) AS current_rows,
           SUM(CASE WHEN h.workplace_id = s.workplace_id THEN 1 ELSE 0 END) AS canonical_rows
    FROM op_rh_personal_localidad_version h JOIN workers w ON w.id = h.worker_id
    CROSS JOIN clock c LEFT JOIN site s ON TRUE
    WHERE h.recorded_at_utc <= c.utc AND h.valid_from_utc <= c.utc
      AND (h.valid_to_utc IS NULL OR c.utc < h.valid_to_utc)
      AND NOT EXISTS (
        SELECT 1 FROM op_rh_personal_localidad_version successor
        WHERE successor.worker_id = h.worker_id AND successor.supersedes_id = h.id
          AND successor.recorded_at_utc <= c.utc
      )
    GROUP BY h.worker_id
  ),
  access_counts AS (
    SELECT a.id_personal, COUNT(*) AS access_rows,
           MAX(CASE WHEN a.huella IS NOT NULL AND OCTET_LENGTH(a.huella) > 0 THEN 1 ELSE 0 END) AS has_stored_template
    FROM op_rh_personal_acceso a JOIN workers w ON w.id = a.id_personal
    GROUP BY a.id_personal
  ),
  identities AS (
    SELECT i.id_personal, COUNT(*) AS all_history,
           SUM(CASE WHEN i.id_dispositivo = r.device_id AND i.es_activo = 1 AND i.valido_desde <= c.utc
                    AND (i.valido_hasta IS NULL OR c.utc < i.valido_hasta) THEN 1 ELSE 0 END) AS current_reader_rows
    FROM op_rh_v2_dispositivo_identidad_personal i JOIN workers w ON w.id = i.id_personal
    CROSS JOIN clock c LEFT JOIN reader r ON TRUE
    GROUP BY i.id_personal
  ),
  readiness AS (
    SELECT w.id AS worker_id, COALESCE(m.current_rows,0) AS current_memberships,
           COALESCE(m.canonical_rows,0) AS esmegas_memberships,
           COALESCE(a.access_rows,0) AS access_rows, COALESCE(a.has_stored_template,0) AS has_template,
           COALESCE(i.current_reader_rows,0) AS current_reader_identities,
           COALESCE(i.all_history,0) AS identity_history
    FROM workers w LEFT JOIN active_membership m ON m.worker_id = w.id
    LEFT JOIN access_counts a ON a.id_personal = w.id
    LEFT JOIN identities i ON i.id_personal = w.id
  )
SELECT 'TOTAL' AS row_type, NULL AS worker_id, COUNT(*) AS active_workers,
       COALESCE(SUM(current_memberships = 1 AND esmegas_memberships = 1),0) AS canonical_current,
       COALESCE(SUM(access_rows = 1),0) AS one_access, COALESCE(SUM(access_rows = 0),0) AS no_access,
       COALESCE(SUM(access_rows > 1),0) AS duplicate_access, COALESCE(SUM(has_template),0) AS with_template,
       COALESCE(SUM(current_reader_identities = 1),0) AS one_reader_identity,
       COALESCE(SUM(current_reader_identities = 0),0) AS no_reader_identity,
       COALESCE(SUM(current_reader_identities > 1),0) AS duplicate_reader_identity,
       COALESCE(SUM(identity_history > 0 AND current_reader_identities = 0),0) AS history_without_current
FROM readiness
UNION ALL
SELECT 'WORKER', worker_id, 1, current_memberships = 1 AND esmegas_memberships = 1,
       access_rows = 1, access_rows = 0, access_rows > 1, has_template,
       current_reader_identities = 1, current_reader_identities = 0, current_reader_identities > 1,
       identity_history > 0 AND current_reader_identities = 0
FROM readiness ORDER BY row_type, worker_id;
ROLLBACK;
