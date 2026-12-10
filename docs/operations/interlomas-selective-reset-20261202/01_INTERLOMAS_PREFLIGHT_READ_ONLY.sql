-- CHECADOR V2 / INTERLOMAS — PREFLIGHT EXCLUSIVAMENTE DE LECTURA
-- Base esperada: bd_admongas_v2_preprod
-- No ejecutar migraciones ni copiar IDs desde un entorno distinto.
-- El archivo no contiene DML/DDL. Verificar primero en phpMyAdmin que se seleccionó
-- bd_admongas_v2_preprod; detenerse si la primera salida indica otra DATABASE(),
-- si hay más de una coincidencia Interlomas o si el mapping locality/station no es 1:1.

START TRANSACTION READ ONLY;

-- 1. Acreditar servidor, principal y base. La salida de esta consulta no prueba
-- por sí sola que el servidor sea Plesk; contrastar hostname/socket/datadir con el propietario.
SELECT DATABASE() AS database_name,
       VERSION() AS server_version,
       CURRENT_USER() AS sql_principal,
       @@hostname AS server_hostname,
       @@port AS tcp_port,
       @@socket AS socket_path,
       @@datadir AS data_directory,
       @@read_only AS global_read_only,
       @@tx_read_only AS transaction_read_only,
       CASE WHEN DATABASE() = 'bd_admongas_v2_preprod' THEN 'EXPECTED_DATABASE'
            ELSE 'STOP_WRONG_DATABASE' END AS target_check;

-- 2. Inventario del esquema desplegado. TABLE_ROWS de InnoDB es aproximado;
-- no usarlo como conteo exacto de registros.
SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS AS estimated_rows,
       CREATE_TIME, UPDATE_TIME, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_TYPE, TABLE_NAME;

-- 3. Columnas reales, PK/FK candidate columns, nulabilidad y columnas generadas
-- de todas las tablas institucionales y V2 relacionadas.
SELECT c.TABLE_NAME, c.ORDINAL_POSITION, c.COLUMN_NAME, c.COLUMN_TYPE,
       c.IS_NULLABLE, c.COLUMN_DEFAULT, c.EXTRA, c.GENERATION_EXPRESSION,
       c.COLUMN_KEY, c.CHARACTER_SET_NAME, c.COLLATION_NAME
FROM information_schema.COLUMNS c
WHERE c.TABLE_SCHEMA = DATABASE()
  AND (c.TABLE_NAME LIKE 'op_rh_v2_%'
       OR c.TABLE_NAME LIKE 'op_rh_personal%'
       OR c.TABLE_NAME LIKE 'op_rh_localidades%'
       OR c.TABLE_NAME LIKE 'tb_%'
       OR c.TABLE_NAME LIKE 'modulos_%')
ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION;

-- 3a. Columnas que suelen establecer alcance directo o permitir navegación por FK.
-- Esta lista es un buscador, no una declaración de que cada columna exista en PREPROD.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (COLUMN_NAME IN ('id_estacion','id_estacion_resuelta','id_localidad',
       'workplace_id','id_dispositivo','id_personal','id_personal_resuelto',
       'worker_id','id_jornada_programada','id_pareo_jornada','id_calculo_jornada',
       'id_cobertura_version','id_home_workplace','id_coverage_workplace',
       'id_home_physical_station','id_coverage_physical_station',
       'id_asignacion_origen','id_plantilla_origen')
       OR COLUMN_NAME REGEXP '(^|_)(station|workplace|locality|worker|personal|device|dispositivo|jornada|coverage|cobertura)(_|$)')
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 4. Índices y restricciones únicas reales.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
       SUB_PART, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME LIKE 'op_rh_v2_%'
       OR TABLE_NAME LIKE 'op_rh_personal%'
       OR TABLE_NAME LIKE 'op_rh_localidades%'
       OR TABLE_NAME LIKE 'tb_%'
       OR TABLE_NAME LIKE 'modulos_%')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 5. Dependencias FK en ambas direcciones y reglas de borrado/actualización.
SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column,
       k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME AS parent_table,
       k.REFERENCED_COLUMN_NAME AS parent_column,
       r.DELETE_RULE, r.UPDATE_RULE, k.ORDINAL_POSITION
FROM information_schema.KEY_COLUMN_USAGE k
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
 AND r.TABLE_NAME = k.TABLE_NAME
WHERE k.CONSTRAINT_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND (k.TABLE_NAME LIKE 'op_rh_v2_%'
       OR k.TABLE_NAME LIKE 'op_rh_personal%'
       OR k.TABLE_NAME LIKE 'op_rh_localidades%'
       OR k.REFERENCED_TABLE_NAME LIKE 'op_rh_v2_%'
       OR k.REFERENCED_TABLE_NAME LIKE 'op_rh_personal%'
       OR k.REFERENCED_TABLE_NAME LIKE 'op_rh_localidades%'
       OR k.TABLE_NAME LIKE 'tb_%'
       OR k.REFERENCED_TABLE_NAME LIKE 'tb_%')
ORDER BY child_table, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;

-- 6. Triggers may prohibit UPDATE/DELETE even if no FK exists. Review each body;
-- never drop or disable it as part of this procedure.
SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE,
       ACTION_TIMING, ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND (EVENT_OBJECT_TABLE LIKE 'op_rh_v2_%'
       OR EVENT_OBJECT_TABLE LIKE 'op_rh_personal%'
       OR EVENT_OBJECT_TABLE LIKE 'op_rh_personal_acceso%'
       OR EVENT_OBJECT_TABLE LIKE 'op_rh_personal_asistencia%')
ORDER BY EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, TRIGGER_NAME;

-- 7. Procedimientos/eventos que podrían tener escrituras auxiliares.
-- Estas consultas leen metadatos; no ejecutan las rutinas.
SELECT ROUTINE_NAME, ROUTINE_TYPE, SECURITY_TYPE, SQL_DATA_ACCESS
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
ORDER BY ROUTINE_TYPE, ROUTINE_NAME;
SELECT EVENT_NAME, STATUS, EVENT_TYPE, EXECUTE_AT, INTERVAL_VALUE, INTERVAL_FIELD
FROM information_schema.EVENTS
WHERE EVENT_SCHEMA = DATABASE()
ORDER BY EVENT_NAME;

-- 8. Resolver Interlomas por nombre y probar la relación canónica por numlista.
-- No asumir que id_estacion = workplace_id. Se requiere una sola localidad y
-- una sola estación activa por numlista para que el mapeo físico sea inequívoco.
SELECT e.id AS station_id, e.numlista, e.nombre AS station_name,
       e.estatus AS station_status, l.id AS workplace_id,
       l.localidad AS locality_name,
       (SELECT COUNT(*) FROM tb_estaciones e2 WHERE e2.numlista = e.numlista)
          AS stations_for_numlista,
       (SELECT COUNT(*) FROM tb_estaciones e2
          WHERE e2.numlista = e.numlista AND e2.estatus = 0)
          AS active_stations_for_numlista,
       (SELECT COUNT(*) FROM op_rh_localidades l2 WHERE l2.numlista = e.numlista)
          AS localities_for_numlista
FROM tb_estaciones e
LEFT JOIN op_rh_localidades l ON l.numlista = e.numlista
WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
   OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
ORDER BY e.id, l.id;

-- 9. Relaciones actuales. Ejecutar estas consultas sólo si la sección 3 confirmó
-- la existencia/nombre de las columnas indicadas. Si falta una columna, no adaptar
-- por intuición: guardar SHOW CREATE TABLE y detenerse para revisión.
SELECT p.id AS worker_id, p.estado AS worker_status, p.id_estacion AS current_station_id
FROM op_rh_personal p
JOIN tb_estaciones e ON e.id = p.id_estacion
JOIN op_rh_localidades l ON l.numlista = e.numlista
WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
   OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
ORDER BY p.id;

SELECT d.id AS device_id, d.uuid_dispositivo, d.id_estacion,
       d.estado AS device_status, d.timezone
FROM op_rh_v2_dispositivos d
JOIN tb_estaciones e ON e.id = d.id_estacion
JOIN op_rh_localidades l ON l.numlista = e.numlista
WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
   OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
ORDER BY d.id;

-- Generaciones y asignación física histórica de los dispositivos seleccionados.
SELECT g.id AS generation_row_id, g.id_dispositivo, g.device_uuid,
       g.device_generation, g.estado, g.registrado_at_utc, g.cerrado_at_utc
FROM op_rh_v2_dispositivo_generaciones g
JOIN op_rh_v2_dispositivos d ON d.id = g.id_dispositivo
WHERE d.id_estacion IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR g.id_dispositivo IN (
        SELECT h.id_dispositivo FROM op_rh_v2_dispositivo_estacion_historial h
        JOIN tb_estaciones e ON e.id=h.id_estacion
        LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
ORDER BY g.id_dispositivo, g.registrado_at_utc, g.id;

SELECT h.id, h.id_dispositivo, h.id_estacion,
       h.valido_desde_utc, h.valido_hasta_utc
FROM op_rh_v2_dispositivo_estacion_historial h
JOIN tb_estaciones e ON e.id = h.id_estacion
JOIN op_rh_localidades l ON l.numlista = e.numlista
WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
   OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
ORDER BY h.id_dispositivo, h.valido_desde_utc, h.id;

-- Identidades por device/worker (no expone referencias externas del lector).
SELECT i.id, i.id_dispositivo, i.id_personal, i.valido_desde,
       i.valido_hasta, i.es_activo
FROM op_rh_v2_dispositivo_identidad_personal i
WHERE i.id_dispositivo IN (
  SELECT d.id FROM op_rh_v2_dispositivos d
  WHERE d.id_estacion IN (
    SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
  UNION
  SELECT h.id_dispositivo FROM op_rh_v2_dispositivo_estacion_historial h
  JOIN tb_estaciones e ON e.id=h.id_estacion
  LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY i.id_dispositivo, i.id_personal, i.valido_desde;

-- Membership histórico: ejecutar sólo si information_schema confirma estos campos.
SELECT worker_id, workplace_id, id, valid_from_utc, valid_to_utc, recorded_at_utc
FROM op_rh_personal_localidad_version
WHERE workplace_id IN (
  SELECT l.id FROM op_rh_localidades l
  JOIN tb_estaciones e ON e.numlista = l.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY worker_id, valid_from_utc, id;

-- Resumen de memberships históricas por trabajador/localidad; no reemplaza la
-- consulta individual anterior cuando se requiere identificar las versiones.
SELECT worker_id, workplace_id, COUNT(*) AS membership_versions,
       MIN(valid_from_utc) AS first_valid_from_utc,
       MAX(valid_to_utc) AS last_valid_to_utc
FROM op_rh_personal_localidad_version
WHERE workplace_id IN (
  SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY worker_id, workplace_id
ORDER BY worker_id, workplace_id;

-- Coberturas donde Interlomas aparece como origen, destino o estación física.
-- Este historial compartido se conserva; sólo se inventaría para evitar omitir
-- trabajadores que laboraron en la estación aunque su adscripción actual difiera.
-- EJECUTAR ESTE SELECT SÓLO SI information_schema confirma tabla y columnas exactas.
SELECT id, coverage_uuid, revision_no, id_personal, id_home_workplace,
       id_coverage_workplace, id_home_physical_station,
       id_coverage_physical_station, fecha_desde_local,
       fecha_hasta_local_exclusiva, status, transition_action
FROM op_rh_v2_worker_workplace_coverage_versions
WHERE id_home_workplace IN (
        SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR id_coverage_workplace IN (
        SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR id_home_physical_station IN (
        SELECT e.id FROM tb_estaciones e JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR id_coverage_physical_station IN (
        SELECT e.id FROM tb_estaciones e JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
ORDER BY coverage_uuid, revision_no;

-- 10. Relaciones de asignación/programación y resultados V2 por estación.
SELECT a.id, a.id_personal, a.id_estacion, a.id_plantilla,
       a.tipo_asignacion, a.dia_semana, a.valido_desde, a.valido_hasta,
       a.es_activo, a.id_cobertura_version
FROM op_rh_v2_turnos_asignaciones a
WHERE a.id_estacion IN (
  SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY a.id_estacion, a.id_personal, a.valido_desde, a.id;

-- Plantillas de estación asociadas a Interlomas. Las GLOBAL no se incluyen y
-- deben conservarse; las STATION también son compartidas por trabajadores/fechas
-- y no se eliminan sin una revisión de referencias.
SELECT p.id, p.version, p.scope, p.id_estacion, p.clave, p.es_activo
FROM op_rh_v2_turnos_plantillas p
WHERE p.scope='STATION'
  AND p.id_estacion IN (
    SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
ORDER BY p.id, p.version;

SELECT a.id, a.id_personal, a.id_estacion, a.id_plantilla, a.tipo_asignacion,
       a.valido_desde, a.valido_hasta, a.es_activo, a.id_cobertura_version,
       COUNT(DISTINCT j.id) AS materialized_journeys
FROM op_rh_v2_turnos_asignaciones a
LEFT JOIN op_rh_v2_jornadas_programadas j ON j.id_asignacion_origen=a.id
WHERE a.id_estacion IN (
  SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY a.id, a.id_personal, a.id_estacion, a.id_plantilla, a.tipo_asignacion,
         a.valido_desde, a.valido_hasta, a.es_activo, a.id_cobertura_version
ORDER BY a.id;

SELECT j.id, j.id_personal, j.id_estacion, j.fecha_jornada_local,
       j.tipo_jornada, j.id_asignacion_origen, j.id_plantilla_origen,
       j.scheduled_start_utc, j.scheduled_end_utc, j.timezone_local
FROM op_rh_v2_jornadas_programadas j
WHERE j.id_estacion IN (
  SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY j.fecha_jornada_local, j.id_personal, j.id;

SELECT j.id_estacion, j.fecha_jornada_local, j.tipo_jornada,
       COUNT(*) AS shift_count, COUNT(DISTINCT j.id_personal) AS worker_count,
       MIN(j.id) AS min_shift_id, MAX(j.id) AS max_shift_id
FROM op_rh_v2_jornadas_programadas j
WHERE j.id_estacion IN (
  SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY j.id_estacion, j.fecha_jornada_local, j.tipo_jornada
ORDER BY j.fecha_jornada_local, j.id_estacion, j.tipo_jornada;

SELECT j.id_estacion, j.fecha_jornada_local,
       COUNT(DISTINCT p.id) AS j1_revision_count,
       COUNT(DISTINCT c.id) AS j2_revision_count,
       COUNT(DISTINCT i.id) AS administrative_incidence_count
FROM op_rh_v2_jornadas_programadas j
LEFT JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id
LEFT JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id
LEFT JOIN op_rh_v2_incidencias_maestro i
       ON i.id_personal=j.id_personal
      AND (i.id_estacion=j.id_estacion OR i.id_estacion IS NULL)
      AND i.fecha_inicio_local<=j.fecha_jornada_local
      AND i.fecha_fin_local>=j.fecha_jornada_local
WHERE j.id_estacion IN (
  SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY j.id_estacion, j.fecha_jornada_local
ORDER BY j.fecha_jornada_local, j.id_estacion;

-- 11. Inventario de hechos crudos/sidecars/telemetría por estación, dispositivo
-- y trabajador conocido. Raw PunchEvent, sidecar Level 2 y telemetría se conservan
-- como evidencia; sus contadores no deben usarse como condición de DELETE.
SELECT m.id_estacion_resuelta, m.id_dispositivo, m.id_personal_resuelto,
       m.processing_status, m.metodo_captura,
       COUNT(*) AS raw_count, MIN(m.ocurrido_at_utc) AS first_occurred_utc,
       MAX(m.ocurrido_at_utc) AS last_occurred_utc,
       MIN(m.recibido_at_utc) AS first_received_utc,
       MAX(m.recibido_at_utc) AS last_received_utc,
       SUM(m.ocurrido_at_utc IS NULL) AS unresolved_occurrence_count
FROM op_rh_v2_marcaciones_crudas m
WHERE m.id_estacion_resuelta IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR m.id_dispositivo IN (
        SELECT d.id FROM op_rh_v2_dispositivos d
        WHERE d.id_estacion IN (
          SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
          WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
             OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
        )
        UNION
        SELECT h.id_dispositivo FROM op_rh_v2_dispositivo_estacion_historial h
        JOIN tb_estaciones e ON e.id=h.id_estacion
        LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR m.id_personal_resuelto IN (
        SELECT p.id FROM op_rh_personal p WHERE p.id_estacion IN (
          SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
          WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
             OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
        )
      )
GROUP BY m.id_estacion_resuelta, m.id_dispositivo,
         m.id_personal_resuelto, m.processing_status, m.metodo_captura
ORDER BY m.id_estacion_resuelta, m.id_dispositivo, m.id_personal_resuelto;

-- Evidencia asociada históricamente a trabajadores que tuvieron membership o
-- cobertura en Interlomas, incluso si el punch quedó resuelto en otra estación.
-- Requiere la membership y cobertura V1.1 ya confirmadas en el inventario.
-- Si la coverage version table no existe, detenerse y revisar el catálogo/contrato;
-- no eliminar el bloque y asumir que no hay historial de cobertura.
SELECT m.id_estacion_resuelta, m.id_dispositivo, m.id_personal_resuelto,
       COUNT(*) AS raw_rows, MIN(m.ocurrido_at_utc) AS first_occurred_utc,
       MAX(m.ocurrido_at_utc) AS last_occurred_utc,
       MIN(m.recibido_at_utc) AS first_received_utc,
       MAX(m.recibido_at_utc) AS last_received_utc,
       SUM(m.ocurrido_at_utc IS NULL) AS unresolved_occurrence_count
FROM op_rh_v2_marcaciones_crudas m
WHERE m.id_personal_resuelto IN (
  SELECT mv.worker_id FROM op_rh_personal_localidad_version mv
  WHERE mv.workplace_id IN (
    SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
  UNION
  SELECT cv.id_personal FROM op_rh_v2_worker_workplace_coverage_versions cv
  WHERE cv.id_home_workplace IN (
    SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
     OR cv.id_coverage_workplace IN (
       SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
       WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
          OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
     )
)
GROUP BY m.id_estacion_resuelta, m.id_dispositivo, m.id_personal_resuelto
ORDER BY m.id_personal_resuelto, m.id_estacion_resuelta, m.id_dispositivo;

SELECT n.id_dispositivo, n.device_generation, COUNT(*) AS metadata_rows,
       MIN(n.device_sequence) AS first_sequence,
       MAX(n.device_sequence) AS accepted_through_candidate
FROM op_rh_v2_marcaciones_nivel2_metadata n
WHERE n.id_dispositivo IN (
  SELECT d.id FROM op_rh_v2_dispositivos d
  WHERE d.id_estacion IN (
    SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
  UNION
  SELECT h.id_dispositivo FROM op_rh_v2_dispositivo_estacion_historial h
  JOIN tb_estaciones e ON e.id=h.id_estacion
  LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY n.id_dispositivo, n.device_generation
ORDER BY n.id_dispositivo, n.device_generation;

SELECT t.id_dispositivo, t.device_generation, COUNT(*) AS telemetry_rows,
       MIN(t.observado_at_utc) AS first_observed_utc,
       MAX(t.observado_at_utc) AS last_observed_utc
FROM op_rh_v2_dispositivo_telemetria t
WHERE t.id_dispositivo IN (
  SELECT d.id FROM op_rh_v2_dispositivos d
  WHERE d.id_estacion IN (
    SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
  UNION
  SELECT h.id_dispositivo FROM op_rh_v2_dispositivo_estacion_historial h
  JOIN tb_estaciones e ON e.id=h.id_estacion
  LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY t.id_dispositivo, t.device_generation
ORDER BY t.id_dispositivo, t.device_generation;

-- 12. Conservar vínculo legado/biométrico. Sólo devuelve existencia y conteos,
-- nunca plantilla, PIN ni credenciales. Ajustar únicamente después de confirmar
-- las columnas en la sección 3 si el esquema real difiere.
SELECT COUNT(*) AS access_rows_for_current_interlomas_workers,
       COUNT(DISTINCT a.id_personal) AS workers_with_access_rows,
       SUM(a.huella IS NOT NULL AND CHAR_LENGTH(a.huella) > 0) AS rows_with_biometric_template
FROM op_rh_personal_acceso a
WHERE a.id_personal IN (
  SELECT p.id FROM op_rh_personal p WHERE p.id_estacion IN (
    SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
    WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
       OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
  )
);

-- Acceso temporal y alertas: inventaría estados y conteos, nunca muestra PIN,
-- pin_hash, HMAC, Authorization, credenciales ni tokens. Ejecutar cada bloque sólo
-- si la sección de columnas confirma que la versión desplegada comparte los campos.
SELECT r.id_estacion, r.id_dispositivo, r.id_personal_resuelto, r.status,
       COUNT(*) AS request_count,
       MIN(r.requested_at_utc) AS first_requested_at_utc,
       MAX(r.requested_at_utc) AS last_requested_at_utc,
       SUM(r.used_at_utc IS NOT NULL) AS used_count,
       SUM(r.cancelled_at_utc IS NOT NULL) AS cancelled_count
FROM op_rh_v2_solicitudes_acceso_temporal r
WHERE r.id_estacion IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR r.id_dispositivo IN (
        SELECT d.id FROM op_rh_v2_dispositivos d JOIN tb_estaciones e ON e.id=d.id_estacion
        LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR r.id_personal_resuelto IN (
        SELECT mv.worker_id FROM op_rh_personal_localidad_version mv
        WHERE mv.workplace_id IN (
          SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
          WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
             OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
        )
        UNION
        SELECT cv.id_personal FROM op_rh_v2_worker_workplace_coverage_versions cv
        WHERE cv.id_home_workplace IN (
          SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
          WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
             OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
        ) OR cv.id_coverage_workplace IN (
          SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
          WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
             OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
        )
      )
GROUP BY r.id_estacion, r.id_dispositivo, r.id_personal_resuelto, r.status
ORDER BY r.id_estacion, r.id_dispositivo, r.id_personal_resuelto, r.status;

SELECT a.id_estacion, a.id_dispositivo, a.status, COUNT(*) AS alert_count,
       MIN(a.received_at_utc) AS first_received_utc,
       MAX(a.received_at_utc) AS last_received_utc,
       SUM(a.linked_request_uuid IS NOT NULL) AS linked_request_count
FROM op_rh_v2_temporary_access_biometric_alerts a
WHERE a.id_estacion IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR a.id_dispositivo IN (
        SELECT d.id FROM op_rh_v2_dispositivos d JOIN tb_estaciones e ON e.id=d.id_estacion
        LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
GROUP BY a.id_estacion, a.id_dispositivo, a.status
ORDER BY a.id_estacion, a.id_dispositivo, a.status;

SELECT x.id_estacion, x.id_dispositivo, x.outcome,
       COUNT(*) AS validation_attempt_count,
       MIN(x.received_at_utc) AS first_received_utc,
       MAX(x.received_at_utc) AS last_received_utc
FROM op_rh_v2_temporary_access_pin_attempts x
WHERE x.id_estacion IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
   OR x.id_dispositivo IN (
        SELECT d.id FROM op_rh_v2_dispositivos d JOIN tb_estaciones e ON e.id=d.id_estacion
        LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
GROUP BY x.id_estacion, x.id_dispositivo, x.outcome
ORDER BY x.id_estacion, x.id_dispositivo, x.outcome;

SELECT lim.id_estacion, lim.id_dispositivo, lim.blocked_until_utc, lim.updated_at_utc
FROM op_rh_v2_temporary_access_pin_device_limit lim
WHERE lim.id_estacion IN (
        SELECT e.id FROM tb_estaciones e LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
        WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
           OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
      )
ORDER BY lim.id_estacion, lim.id_dispositivo;

SELECT re.id_dispositivo, re.kind, COUNT(*) AS rate_event_count,
       MIN(re.recorded_at_utc) AS first_recorded_utc,
       MAX(re.recorded_at_utc) AS last_recorded_utc
FROM op_rh_v2_temporary_access_device_rate_events re
WHERE re.id_dispositivo IN (
  SELECT d.id FROM op_rh_v2_dispositivos d JOIN tb_estaciones e ON e.id=d.id_estacion
  LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
GROUP BY re.id_dispositivo, re.kind
ORDER BY re.id_dispositivo, re.kind;

-- Configuración y grants se inventarían, no se borran. No seleccionar datos
-- secreto/credencial desde tablas de configuración.
SELECT modulo_key, tipo, tipo_departamento, allow_all, activo, estaciones_soportadas
FROM tb_modulos_config
ORDER BY modulo_key;

SELECT permission_key, principal_type, principal_id, granted, active
FROM op_rh_v2_permission_grants
ORDER BY permission_key, principal_type, principal_id;

SELECT workplace_id, policy_version, effective_from_local_date,
       retardo_tolerance_minutes, incidence_deadline_days, source
FROM op_rh_v2_attendance_policy_versions
WHERE workplace_id IN (
  SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY workplace_id, effective_from_local_date, policy_version;

SELECT z.id_localidad, z.timezone_iana, z.valido_desde, z.valido_hasta,
       z.registrado_at_utc
FROM op_rh_v2_localidades_zonas_horarias z
WHERE z.id_localidad IN (
  SELECT l.id FROM op_rh_localidades l JOIN tb_estaciones e ON e.numlista=l.numlista
  WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
     OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
)
ORDER BY z.id_localidad, z.valido_desde, z.id;

-- 14. Generador de consultas SELECT de PKs para descubrir filas de TODAS las
-- tablas con una clave de alcance directa. Copiar/ejecutar sólo las sentencias
-- necesarias después de reemplazar el marcador con IDs numéricos ya verificados.
-- Para dependientes sin una clave de alcance directa, seguir las FKs del apartado 5.
SELECT c.TABLE_NAME, c.COLUMN_NAME,
       pk.primary_key_columns,
       CONCAT('SELECT ', pk.primary_key_columns, ' FROM `', REPLACE(c.TABLE_NAME,'`','``'),
              '` WHERE `', REPLACE(c.COLUMN_NAME,'`','``'),
              '` IN (/* verified numeric IDs only */);') AS review_query_to_complete
FROM information_schema.COLUMNS c
JOIN (
  SELECT TABLE_NAME,
         GROUP_CONCAT(CONCAT('`', REPLACE(COLUMN_NAME,'`','``'), '`')
                      ORDER BY ORDINAL_POSITION SEPARATOR ',') AS primary_key_columns
  FROM information_schema.KEY_COLUMN_USAGE
  WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='PRIMARY'
  GROUP BY TABLE_NAME
) pk ON pk.TABLE_NAME=c.TABLE_NAME
WHERE c.TABLE_SCHEMA=DATABASE()
  AND c.COLUMN_NAME IN ('id_estacion','id_estacion_resuelta','id_localidad',
    'workplace_id','id_dispositivo','id_personal','id_personal_resuelto',
    'worker_id','id_jornada_programada','id_pareo_jornada','id_calculo_jornada',
    'id_cobertura_version','id_home_workplace','id_coverage_workplace',
    'id_home_physical_station','id_coverage_physical_station',
    'id_asignacion_origen','id_plantilla_origen','station_id','locality_id',
    'device_id','worker_id')
ORDER BY c.TABLE_NAME,c.ORDINAL_POSITION;

-- 15. Estado de cierre transaccional de sólo lectura.
ROLLBACK;
