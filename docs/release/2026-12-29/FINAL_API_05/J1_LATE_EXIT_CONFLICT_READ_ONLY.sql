-- FINAL-API-05 — narrow read-only evidence projection for J1 late-exit conflicts.
-- MariaDB 10.11 compatible. This query does not reassign, pair, update or delete RAW.
-- Replace the three session parameters with the exact authorized scope.
SET @diag_worker_id := 0;
SET @diag_workplace_id := 0; -- canonical op_rh_localidades.id
SET @diag_work_date := '2026-11-30';
START TRANSACTION READ ONLY;

SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @diag_worker_id AS requested_worker_id,
       @diag_workplace_id AS requested_canonical_workplace_id,
       @diag_work_date AS requested_local_work_date;

-- Latest persisted J1 by requested shift and its segments. The open candidate
-- test mirrors JourneyLateExitEligibility::openSegment; the eligible count
-- must be exactly one before later RAW events can be an authorized late exit.
WITH target_shift AS (
    SELECT s.*,
           COALESCE((SELECT MIN(e.id)
                       FROM op_rh_localidades l
                       JOIN tb_estaciones e ON e.numlista = l.numlista AND e.estatus = 0
                      WHERE l.id = s.id_estacion
                        AND (SELECT COUNT(*) FROM op_rh_localidades l2 WHERE l2.numlista = l.numlista) = 1
                        AND (SELECT COUNT(*) FROM tb_estaciones e2 WHERE e2.numlista = l.numlista) = 1),0) AS physical_station_id
    FROM op_rh_v2_jornadas_programadas s
    WHERE s.id_personal = @diag_worker_id
      AND s.id_estacion = @diag_workplace_id
      AND s.fecha_jornada_local = @diag_work_date
      AND s.tipo_jornada = 'SCHEDULED'
), latest_pair AS (
    SELECT p.* FROM op_rh_v2_pareos_jornada p
    JOIN target_shift s ON s.id = p.id_jornada_programada
    WHERE p.revision_numero = (SELECT MAX(p2.revision_numero)
                                 FROM op_rh_v2_pareos_jornada p2
                                WHERE p2.id_jornada_programada = p.id_jornada_programada)
), segment_evidence AS (
    SELECT s.id AS shift_id, s.id_estacion AS canonical_workplace_id,
           s.physical_station_id, s.payload_segmentos_json,
           p.id AS pairing_id, p.revision_numero, p.version_algoritmo,
           p.estado_pareo, p.estado_completitud_l2,
           ps.id AS pairing_segment_id, ps.ordinal_segmento,
           ps.estado_segmento, ps.id_marcacion_entrada, ps.id_marcacion_salida,
           entry.id AS entry_raw_id, entry.id_personal_resuelto AS entry_worker_id,
           entry.id_estacion_resuelta AS entry_physical_station_id,
           entry.ocurrido_at_utc AS entry_at_utc, entry.processing_status AS entry_status,
           entry.validation_flags AS entry_validation_flags, entry.event_uuid AS entry_uuid,
           exit_raw.id AS exit_raw_id, exit_raw.id_personal_resuelto AS exit_worker_id,
           exit_raw.id_estacion_resuelta AS exit_physical_station_id,
           exit_raw.ocurrido_at_utc AS exit_at_utc, exit_raw.processing_status AS exit_status,
           exit_raw.validation_flags AS exit_validation_flags,
           CAST(JSON_UNQUOTE(JSON_EXTRACT(s.payload_segmentos_json,
                CONCAT('$[', ps.ordinal_segmento - 1, '].scheduled_end_utc'))) AS DATETIME) AS segment_end_utc
    FROM target_shift s
    JOIN latest_pair p ON p.id_jornada_programada = s.id
    JOIN op_rh_v2_pareos_segmentos ps ON ps.id_pareo_jornada = p.id
    LEFT JOIN op_rh_v2_marcaciones_crudas entry ON entry.id = ps.id_marcacion_entrada
    LEFT JOIN op_rh_v2_marcaciones_crudas exit_raw ON exit_raw.id = ps.id_marcacion_salida
), open_test AS (
    SELECT e.*,
           CASE WHEN e.version_algoritmo = 'v2.5-p1-v11'
                  AND e.estado_pareo IN ('PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION')
                  AND e.estado_segmento = 'PARTIAL_MISSING_OUT'
                  AND e.physical_station_id > 0
                  AND COALESCE(e.id_marcacion_entrada,0) > 0
                  AND e.id_marcacion_salida IS NULL
                  AND e.entry_worker_id = @diag_worker_id
                  AND e.entry_physical_station_id = e.physical_station_id
                  AND e.entry_status = 'RECEIVED'
                  AND COALESCE(e.entry_validation_flags,'') IN ('','[]')
                  AND COALESCE(e.entry_uuid,'') <> ''
                THEN 1 ELSE 0 END AS eligible_open_segment
    FROM segment_evidence e
)
SELECT o.shift_id, o.canonical_workplace_id, o.physical_station_id,
       o.pairing_id, o.revision_numero, o.version_algoritmo,
       o.estado_pareo, o.estado_completitud_l2,
       o.pairing_segment_id, o.ordinal_segmento, o.estado_segmento,
       o.id_marcacion_entrada, o.id_marcacion_salida,
       o.entry_raw_id, o.entry_worker_id, o.entry_physical_station_id,
       o.entry_at_utc, o.entry_status, o.entry_validation_flags,
       o.exit_raw_id, o.exit_worker_id, o.exit_physical_station_id,
       o.exit_at_utc, o.exit_status, o.exit_validation_flags,
       o.segment_end_utc,
       CASE WHEN o.eligible_open_segment = 1 THEN 1 ELSE 0 END AS eligible_open_segment,
       (SELECT SUM(o2.eligible_open_segment) FROM open_test o2 WHERE o2.shift_id = o.shift_id) AS eligible_open_segments_for_shift,
       CASE WHEN o.payload_segmentos_json IS NULL OR JSON_VALID(o.payload_segmentos_json) <> 1 THEN 0 ELSE 1 END AS segment_payload_json_valid,
       CASE WHEN o.eligible_open_segment = 1 AND o.segment_end_utc IS NOT NULL
            THEN DATE_ADD(o.segment_end_utc, INTERVAL 4 HOUR) ELSE NULL END AS ordinary_j1_end_plus_4h_utc
FROM open_test o
ORDER BY o.shift_id, o.ordinal_segmento;

-- Candidate RAW punches and their active claims. Claims are active when they
-- belong to the newest J1 revision or the newest J2 row still references that
-- J1 revision, matching the runtime predicate. Review all rows; a candidate
-- count over one, an invalid event, or an active claim prevents attribution.
WITH target_shift AS (
    SELECT s.id, s.id_personal, s.id_estacion, s.payload_segmentos_json,
           COALESCE((SELECT MIN(e.id)
                       FROM op_rh_localidades l
                       JOIN tb_estaciones e ON e.numlista = l.numlista AND e.estatus = 0
                      WHERE l.id = s.id_estacion
                        AND (SELECT COUNT(*) FROM op_rh_localidades l2 WHERE l2.numlista = l.numlista) = 1
                        AND (SELECT COUNT(*) FROM tb_estaciones e2 WHERE e2.numlista = l.numlista) = 1),0) AS physical_station_id
    FROM op_rh_v2_jornadas_programadas s
    WHERE s.id_personal = @diag_worker_id AND s.id_estacion = @diag_workplace_id
      AND s.fecha_jornada_local = @diag_work_date AND s.tipo_jornada = 'SCHEDULED'
), open_segment AS (
    SELECT s.id AS shift_id, s.physical_station_id, ps.ordinal_segmento,
           CAST(JSON_UNQUOTE(JSON_EXTRACT(s.payload_segmentos_json,
                CONCAT('$[', ps.ordinal_segmento - 1, '].scheduled_end_utc'))) AS DATETIME) AS segment_end_utc,
           ps.id_marcacion_entrada, ps.id_marcacion_salida,
           exit_raw.id AS exit_raw_id, exit_raw.id_personal_resuelto AS exit_worker_id,
           exit_raw.id_estacion_resuelta AS exit_physical_station_id,
           exit_raw.ocurrido_at_utc AS exit_at_utc, exit_raw.processing_status AS exit_status,
           COALESCE(exit_raw.validation_flags,'') AS exit_validation_flags,
           p.estado_pareo, p.version_algoritmo, ps.estado_segmento,
           entry.id_personal_resuelto AS entry_worker_id,
           entry.id_estacion_resuelta AS entry_physical_station_id,
           entry.processing_status AS entry_status,
           COALESCE(entry.validation_flags,'') AS entry_validation_flags,
           COALESCE(entry.event_uuid,'') AS entry_uuid
    FROM target_shift s
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada = s.id
       AND p.revision_numero = (SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada = s.id)
    JOIN op_rh_v2_pareos_segmentos ps ON ps.id_pareo_jornada = p.id
    LEFT JOIN op_rh_v2_marcaciones_crudas entry ON entry.id = ps.id_marcacion_entrada
    LEFT JOIN op_rh_v2_marcaciones_crudas exit_raw ON exit_raw.id = ps.id_marcacion_salida
    WHERE p.version_algoritmo = 'v2.5-p1-v11'
      AND p.estado_pareo IN ('PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION')
      AND ps.estado_segmento = 'PARTIAL_MISSING_OUT'
      AND ps.id_marcacion_entrada IS NOT NULL AND ps.id_marcacion_salida IS NULL
      AND entry.id_personal_resuelto = @diag_worker_id
      AND entry.id_estacion_resuelta = s.physical_station_id
      AND s.physical_station_id > 0
      AND entry.processing_status = 'RECEIVED'
      AND COALESCE(entry.validation_flags,'') IN ('','[]')
      AND COALESCE(entry.event_uuid,'') <> ''
), unique_open AS (
    SELECT o.*, COUNT(*) OVER (PARTITION BY o.shift_id) AS eligible_open_count
    FROM open_segment o
), active_pair AS (
    SELECT p.id, p.id_jornada_programada
    FROM op_rh_v2_pareos_jornada p
    WHERE NOT EXISTS (SELECT 1 FROM op_rh_v2_pareos_jornada newer
                       WHERE newer.id_jornada_programada = p.id_jornada_programada
                         AND newer.revision_numero > p.revision_numero)
       OR EXISTS (SELECT 1 FROM op_rh_v2_calculos_jornada c
                   WHERE c.id_pareo_jornada = p.id
                     AND NOT EXISTS (SELECT 1 FROM op_rh_v2_calculos_jornada c2
                                      WHERE c2.id_jornada_programada = c.id_jornada_programada AND c2.id > c.id))
), claim_rows AS (
    SELECT m.id AS raw_id, p.id_jornada_programada AS claimed_shift_id
    FROM op_rh_v2_pareos_segmentos ps
    JOIN active_pair p ON p.id = ps.id_pareo_jornada
    JOIN op_rh_v2_marcaciones_crudas m
      ON m.id = ps.id_marcacion_entrada OR m.id = ps.id_marcacion_salida
    UNION
    SELECT m.id AS raw_id, p.id_jornada_programada AS claimed_shift_id
    FROM op_rh_v2_pareos_marcaciones_asociadas a
    JOIN active_pair p ON p.id = a.id_pareo_jornada
    JOIN op_rh_v2_marcaciones_crudas m ON m.id = a.id_marcacion_cruda
)
SELECT o.shift_id AS open_shift_id, o.ordinal_segmento,
       DATE_ADD(o.segment_end_utc, INTERVAL 4 HOUR) AS ordinary_j1_end_plus_4h_utc,
       raw.id AS candidate_raw_id, raw.ocurrido_at_utc,
       raw.id_personal_resuelto, raw.id_estacion_resuelta,
       raw.processing_status, raw.validation_flags,
       CASE WHEN raw.id_personal_resuelto = @diag_worker_id
                  AND raw.id_estacion_resuelta = o.physical_station_id
                  AND raw.processing_status = 'RECEIVED'
                  AND COALESCE(raw.validation_flags,'') IN ('','[]')
            THEN 1 ELSE 0 END AS raw_identity_and_integrity_valid,
       (SELECT COUNT(DISTINCT c.claimed_shift_id) FROM claim_rows c
         WHERE c.raw_id = raw.id AND c.claimed_shift_id <> o.shift_id) AS other_active_shift_claim_count,
       (SELECT COUNT(DISTINCT c.claimed_shift_id) FROM claim_rows c
         WHERE c.raw_id = raw.id AND c.claimed_shift_id = o.shift_id) AS same_shift_claim_count,
       o.eligible_open_count
FROM unique_open o
JOIN op_rh_v2_marcaciones_crudas raw
  ON raw.id_personal_resuelto = @diag_worker_id
 AND raw.ocurrido_at_utc > DATE_ADD(o.segment_end_utc, INTERVAL 4 HOUR)
 AND raw.ocurrido_at_utc <= UTC_TIMESTAMP()
WHERE o.eligible_open_count = 1
ORDER BY raw.ocurrido_at_utc, raw.id
LIMIT 32;

-- Cross-shift candidates near the after-hours events. This deliberately shows
-- the full neighboring schedule interval and M11 early-entry allowance; for a
-- split shift, compare the exact per-segment boundaries in payload_segmentos_json
-- and require a unique active physical-station mapping before calling it a hit.
WITH target_shift AS (
    SELECT s.id, s.id_personal, s.id_estacion, s.scheduled_end_utc
    FROM op_rh_v2_jornadas_programadas s
    WHERE s.id_personal = @diag_worker_id AND s.id_estacion = @diag_workplace_id
      AND s.fecha_jornada_local = @diag_work_date AND s.tipo_jornada = 'SCHEDULED'
), candidates AS (
    SELECT s.id AS target_shift_id,
           raw.id AS candidate_raw_id, raw.ocurrido_at_utc,
           raw.id_personal_resuelto, raw.id_estacion_resuelta,
           DATE_ADD(s.scheduled_end_utc, INTERVAL 4 HOUR) AS ordinary_end_plus_4h_utc
    FROM target_shift s
    JOIN op_rh_v2_marcaciones_crudas raw
      ON raw.id_personal_resuelto = @diag_worker_id
     AND raw.ocurrido_at_utc > DATE_ADD(s.scheduled_end_utc, INTERVAL 4 HOUR)
     AND raw.ocurrido_at_utc <= UTC_TIMESTAMP()
), other_shift AS (
    SELECT c.*, other.id AS competing_shift_id,
           other.id_estacion AS competing_canonical_workplace_id,
           other.fecha_jornada_local AS competing_local_date,
           other.scheduled_start_utc, other.scheduled_end_utc,
           other.payload_segmentos_json,
           COALESCE((SELECT p.early_entry_allowed_minutes
                       FROM op_rh_v2_attendance_policy_versions p
                      WHERE p.workplace_id = other.id_estacion
                        AND p.effective_from_local_date <= other.fecha_jornada_local
                      ORDER BY p.effective_from_local_date DESC, p.policy_version DESC LIMIT 1),10) AS early_entry_minutes,
           (SELECT COUNT(*) FROM op_rh_localidades l WHERE l.id = other.id_estacion) AS canonical_locality_count,
           (SELECT COUNT(*) FROM tb_estaciones e
             WHERE e.numlista = (SELECT l.numlista FROM op_rh_localidades l WHERE l.id = other.id_estacion)) AS station_numlista_count,
           (SELECT COUNT(*) FROM tb_estaciones e
             WHERE e.numlista = (SELECT l.numlista FROM op_rh_localidades l WHERE l.id = other.id_estacion)
               AND e.estatus = 0) AS active_physical_mapping_count,
           (SELECT MIN(e.id) FROM tb_estaciones e
             WHERE e.numlista = (SELECT l.numlista FROM op_rh_localidades l WHERE l.id = other.id_estacion)
               AND e.estatus = 0) AS competing_physical_station_id
    FROM candidates c
    JOIN op_rh_v2_jornadas_programadas other
      ON other.id_personal = @diag_worker_id
     AND other.id <> c.target_shift_id
     AND other.tipo_jornada = 'SCHEDULED'
     AND other.scheduled_start_utc <= DATE_ADD(c.ocurrido_at_utc, INTERVAL 10 MINUTE)
     AND other.scheduled_end_utc >= c.ocurrido_at_utc
)
SELECT candidate_raw_id, ocurrido_at_utc, id_estacion_resuelta AS raw_physical_station_id,
       target_shift_id, ordinary_end_plus_4h_utc,
       competing_shift_id, competing_canonical_workplace_id, competing_local_date,
       scheduled_start_utc, scheduled_end_utc, early_entry_minutes,
       DATE_SUB(scheduled_start_utc, INTERVAL early_entry_minutes MINUTE) AS broad_earliest_entry_utc,
       canonical_locality_count, station_numlista_count,
       active_physical_mapping_count, competing_physical_station_id,
       CASE WHEN canonical_locality_count = 1 AND station_numlista_count = 1
                  AND active_physical_mapping_count = 1
                  AND competing_physical_station_id = id_estacion_resuelta
                  AND ocurrido_at_utc >= DATE_SUB(scheduled_start_utc, INTERVAL early_entry_minutes MINUTE)
                  AND ocurrido_at_utc <= scheduled_end_utc
            THEN 1 ELSE 0 END AS broad_competing_entry_window_hit,
       CASE WHEN payload_segmentos_json IS NULL OR JSON_VALID(payload_segmentos_json) <> 1 THEN 0 ELSE 1 END AS competing_segment_payload_valid
FROM other_shift
ORDER BY candidate_raw_id, scheduled_start_utc, competing_shift_id;

-- Co-occurrence view only: incidences are not read by JourneyLateExitEligibility.
-- This allows the operator to prove date overlap without implying causation.
SELECT m.id AS incidence_master_id, r.id AS current_revision_id,
       m.tipo_incidencia, m.alcance_incidencia, m.estado_actual,
       m.fecha_inicio_local, m.fecha_fin_local,
       CASE WHEN m.fecha_inicio_local <= @diag_work_date AND m.fecha_fin_local >= @diag_work_date THEN 1 ELSE 0 END AS overlaps_requested_work_date,
       (SELECT COUNT(*) FROM op_rh_v2_incidencias_aplicaciones a
         JOIN op_rh_v2_jornadas_programadas s ON s.id = a.id_jornada_programada
        WHERE a.id_incidencia_revision = r.id AND s.id_personal = m.id_personal
          AND s.id_estacion = @diag_workplace_id AND s.fecha_jornada_local = @diag_work_date) AS applications_on_requested_shift
FROM op_rh_v2_incidencias_maestro m
JOIN op_rh_v2_incidencias_revisiones r
  ON r.id_incidencia_maestro = m.id AND r.revision_numero = m.revision_actual
WHERE m.id_personal = @diag_worker_id AND m.estado_actual = 'ACTIVE'
  AND m.fecha_inicio_local <= @diag_work_date AND m.fecha_fin_local >= @diag_work_date
ORDER BY m.id;
ROLLBACK;
