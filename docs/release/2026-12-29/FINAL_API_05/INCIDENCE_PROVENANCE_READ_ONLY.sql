-- FINAL-API-05 — complement to the FINAL-API-04 read-only diagnostics.
-- MariaDB 10.11 compatible. SELECT/SET SESSION only; no application rows are
-- inserted, updated, locked, or deleted. Bind the three session parameters
-- below to one authorized diagnostic scope before execution.
SET @diag_worker_id := 0;       -- replace with the requested worker ID
SET @diag_workplace_id := 0;    -- canonical op_rh_localidades.id, not tb_estaciones.id
SET @diag_work_date := '2026-12-03';
START TRANSACTION READ ONLY;

SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @diag_worker_id AS requested_worker_id,
       @diag_workplace_id AS requested_canonical_workplace_id,
       @diag_work_date AS requested_local_work_date;

-- This is a partial table inventory for the optional query, not a substitute
-- for the FINAL-API-04 M06 preflight (which checks the complete column/trigger
-- signature). If that operational preflight is incomplete, stop and do not
-- infer the legacy branch from a NULL evidence reference.
SELECT 'TABLE' AS object_kind, required.table_name AS object_name,
       CASE WHEN actual.table_name IS NULL THEN 0 ELSE 1 END AS present
FROM (
    SELECT required.table_name
    FROM (
        SELECT 'op_rh_v2_m06_responsibility_workplace_control' AS table_name UNION ALL
        SELECT 'op_rh_v2_m06_responsibility_versions' UNION ALL
        SELECT 'op_rh_v2_m06_responsibility_publication_evidence' UNION ALL
        SELECT 'op_rh_v2_m06_authorization_evidence' UNION ALL
        SELECT 'op_rh_v2_m06_authorization_evidence_revisions'
    ) required
) required
LEFT JOIN information_schema.TABLES actual
  ON actual.TABLE_SCHEMA = DATABASE() AND actual.TABLE_NAME = required.table_name
ORDER BY required.table_name;

-- Active current revisions, whether or not an application exists. This fixes
-- the FINAL-API-04 blind spot caused by starting at APPLIED applications.
-- Result columns are flags/IDs only; motive text and names are never selected.
WITH target_shift AS (
    SELECT s.id, s.id_personal, s.id_estacion, s.fecha_jornada_local
    FROM op_rh_v2_jornadas_programadas s
    WHERE s.id_personal = @diag_worker_id
      AND s.id_estacion = @diag_workplace_id
      AND s.fecha_jornada_local = @diag_work_date
      AND s.tipo_jornada = 'SCHEDULED'
), app_presence AS (
    SELECT a.id_incidencia_revision, a.id_jornada_programada,
           COUNT(*) AS application_count,
           SUM(a.estado_aplicacion = 'APPLIED') AS applied_count,
           SUM(a.estado_aplicacion <> 'APPLIED') AS non_applied_count
    FROM op_rh_v2_incidencias_aplicaciones a
    JOIN target_shift s ON s.id = a.id_jornada_programada
    GROUP BY a.id_incidencia_revision, a.id_jornada_programada
), current_incidence AS (
    SELECT m.id AS master_id, m.id_personal, m.id_estacion AS master_locality_id,
           m.alcance_incidencia, m.tipo_incidencia, m.fecha_inicio_local,
           m.fecha_fin_local, m.estado_actual, m.revision_actual,
           r.id AS revision_id, r.revision_numero, r.estado_revision,
           r.creado_at_utc AS revision_created_at_utc,
           r.creado_por_usuario_id AS creator_id,
           r.aprobado_por_usuario_id AS approver_id,
           r.motivo,
           r.id_politica_m11 AS pinned_policy_id,
           (SELECT rq.creado_por_usuario_id
              FROM op_rh_v2_incidencias_revisiones rq
             WHERE rq.id_incidencia_maestro = m.id
               AND rq.revision_numero < r.revision_numero
               AND rq.estado_revision IN ('PENDING_APPROVAL','RESOLVED')
               AND rq.id_politica_m11 = r.id_politica_m11
             ORDER BY rq.revision_numero DESC LIMIT 1) AS legacy_request_actor_id
    FROM op_rh_v2_incidencias_maestro m
    JOIN op_rh_v2_incidencias_revisiones r
      ON r.id_incidencia_maestro = m.id AND r.revision_numero = m.revision_actual
    WHERE m.id_personal = @diag_worker_id
      AND m.estado_actual = 'ACTIVE'
      AND m.fecha_inicio_local <= @diag_work_date
      AND m.fecha_fin_local >= @diag_work_date
      AND r.estado_revision = 'ACTIVE'
      AND m.alcance_incidencia IN ('WORKER','WORKPLACE')
)
SELECT i.master_id, i.revision_id, s.id AS scheduled_shift_id,
       i.id_personal AS worker_id, i.master_locality_id,
       i.alcance_incidencia, i.tipo_incidencia,
       i.fecha_inicio_local, i.fecha_fin_local,
       i.estado_actual, i.revision_actual,
       i.revision_numero, i.estado_revision,
       i.revision_created_at_utc,
       i.creator_id, CASE WHEN COALESCE(i.creator_id,0) > 0 THEN 1 ELSE 0 END AS creator_valid,
       i.approver_id, CASE WHEN COALESCE(i.approver_id,0) > 0 THEN 1 ELSE 0 END AS approver_positive_legacy_check,
       CASE WHEN i.motivo IS NOT NULL AND CHAR_LENGTH(TRIM(i.motivo)) > 0 THEN 1 ELSE 0 END AS motive_nonempty_after_space_trim,
       CASE WHEN i.motivo IS NOT NULL AND OCTET_LENGTH(i.motivo) <= 2000 THEN 1 ELSE 0 END AS motive_at_most_2000_bytes,
       i.legacy_request_actor_id,
       i.pinned_policy_id, policy.id AS joined_policy_id,
       policy.workplace_id AS policy_workplace_id,
       policy.effective_from_local_date AS policy_effective_from_local_date,
       (SELECT p.id FROM op_rh_v2_attendance_policy_versions p
         WHERE p.workplace_id = policy.workplace_id
           AND p.effective_from_local_date <= i.fecha_inicio_local
         ORDER BY p.effective_from_local_date DESC, p.policy_version DESC LIMIT 1) AS expected_policy_at_incidence_start,
       (SELECT p.id FROM op_rh_v2_attendance_policy_versions p
         WHERE p.workplace_id = policy.workplace_id
           AND p.effective_from_local_date <= @diag_work_date
         ORDER BY p.effective_from_local_date DESC, p.policy_version DESC LIMIT 1) AS expected_policy_at_work_date,
       CASE WHEN policy.id IS NOT NULL AND policy.workplace_id = @diag_workplace_id THEN 1 ELSE 0 END AS policy_matches_requested_canonical_locality,
       CASE WHEN policy.id IS NOT NULL AND policy.effective_from_local_date <= i.fecha_inicio_local THEN 1 ELSE 0 END AS policy_effective_by_incidence_start,
       CASE WHEN i.alcance_incidencia = 'WORKER' THEN 1
            WHEN i.alcance_incidencia = 'WORKPLACE' AND i.master_locality_id = @diag_workplace_id THEN 1
            ELSE 0 END AS scope_matches_requested_locality,
       CASE WHEN policy.incidence_authorization_rules_json IS NULL THEN 0 ELSE 1 END AS rules_present,
       CASE WHEN policy.incidence_authorization_rules_json IS NOT NULL
              AND JSON_VALID(policy.incidence_authorization_rules_json) = 1 THEN 1 ELSE 0 END AS rules_json_valid,
       CASE WHEN policy.incidence_authorization_rules_json IS NOT NULL
              AND JSON_VALID(policy.incidence_authorization_rules_json) = 1
              AND JSON_TYPE(policy.incidence_authorization_rules_json) = 'OBJECT'
              AND JSON_LENGTH(policy.incidence_authorization_rules_json) IN (5,6)
              AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_LATENESS')) = 'BOOLEAN'
              AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_EARLY_DEPARTURE')) = 'BOOLEAN'
              AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.VACATION')) = 'BOOLEAN'
              AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.PERMISSION')) = 'BOOLEAN'
              AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.DISABILITY')) = 'BOOLEAN'
              AND ((JSON_LENGTH(policy.incidence_authorization_rules_json) = 5
                    AND JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION') IS NULL)
                OR (JSON_LENGTH(policy.incidence_authorization_rules_json) = 6
                    AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION')) = 'BOOLEAN'))
              AND CASE i.tipo_incidencia
                    WHEN 'AUTHORIZED_LATENESS' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_LATENESS')) = 'BOOLEAN'
                    WHEN 'AUTHORIZED_EARLY_DEPARTURE' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_EARLY_DEPARTURE')) = 'BOOLEAN'
                    WHEN 'VACATION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.VACATION')) = 'BOOLEAN'
                    WHEN 'PERMISSION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.PERMISSION')) = 'BOOLEAN'
                    WHEN 'DISABILITY' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.DISABILITY')) = 'BOOLEAN'
                    WHEN 'OFFICIAL_MISSION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION')) = 'BOOLEAN'
                    ELSE 0 END
            THEN 1 ELSE 0 END AS rules_shape_valid_for_incidence_type,
       COALESCE(a.application_count,0) AS application_count_for_target_shift,
       COALESCE(a.applied_count,0) AS applied_count_for_target_shift,
       COALESCE(a.non_applied_count,0) AS non_applied_count_for_target_shift,
       CASE
         WHEN s.id IS NULL THEN 'TARGET_SCHEDULED_SHIFT_NOT_FOUND'
         WHEN i.revision_numero <> i.revision_actual OR i.estado_revision <> 'ACTIVE' OR i.estado_actual <> 'ACTIVE'
           THEN 'INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID'
         WHEN i.alcance_incidencia = 'WORKPLACE' AND (i.master_locality_id IS NULL OR i.master_locality_id <> @diag_workplace_id)
           THEN 'INCIDENCE_WORKPLACE_SCOPE_INVALID'
         WHEN i.pinned_policy_id IS NULL AND COALESCE(a.application_count,0) = 0
           THEN 'INCIDENCE_POLICY_PROVENANCE_REQUIRED_IF_LEGACY_M06_BRANCH'
         WHEN i.pinned_policy_id IS NOT NULL AND policy.id IS NULL
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN i.tipo_incidencia NOT IN ('AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION')
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN COALESCE(i.creator_id,0) < 1
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN i.motivo IS NULL OR CHAR_LENGTH(TRIM(i.motivo)) = 0 OR OCTET_LENGTH(i.motivo) > 2000
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN policy.workplace_id <> @diag_workplace_id OR policy.effective_from_local_date > i.fecha_inicio_local
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN i.alcance_incidencia = 'WORKPLACE' AND i.master_locality_id <> policy.workplace_id
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN COALESCE(i.approver_id,0) < 1 AND COALESCE(a.application_count,0) = 0
           THEN 'INCIDENCE_POLICY_PROVENANCE_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN policy.incidence_authorization_rules_json IS NULL
           OR JSON_VALID(policy.incidence_authorization_rules_json) <> 1
           OR JSON_TYPE(policy.incidence_authorization_rules_json) <> 'OBJECT'
           OR JSON_LENGTH(policy.incidence_authorization_rules_json) NOT IN (5,6)
           OR JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_LATENESS')) <> 'BOOLEAN'
           OR JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_EARLY_DEPARTURE')) <> 'BOOLEAN'
           OR JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.VACATION')) <> 'BOOLEAN'
           OR JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.PERMISSION')) <> 'BOOLEAN'
           OR JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.DISABILITY')) <> 'BOOLEAN'
           OR (JSON_LENGTH(policy.incidence_authorization_rules_json) = 5
               AND JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION') IS NOT NULL)
           OR (JSON_LENGTH(policy.incidence_authorization_rules_json) = 6
               AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION')) <> 'BOOLEAN')
           OR CASE i.tipo_incidencia
                WHEN 'AUTHORIZED_LATENESS' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_LATENESS')) <> 'BOOLEAN'
                WHEN 'AUTHORIZED_EARLY_DEPARTURE' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_EARLY_DEPARTURE')) <> 'BOOLEAN'
                WHEN 'VACATION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.VACATION')) <> 'BOOLEAN'
                WHEN 'PERMISSION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.PERMISSION')) <> 'BOOLEAN'
                WHEN 'DISABILITY' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.DISABILITY')) <> 'BOOLEAN'
                WHEN 'OFFICIAL_MISSION' THEN JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION')) <> 'BOOLEAN'
                ELSE 1 END
           THEN 'INCIDENCE_AUTHORIZATION_RULES_INVALID_IF_LEGACY_M06_BRANCH'
         WHEN JSON_EXTRACT(policy.incidence_authorization_rules_json,
                    CONCAT('$.', i.tipo_incidencia)) = TRUE
              AND COALESCE(i.legacy_request_actor_id,i.creator_id) = i.approver_id
           THEN 'INCIDENCE_DIRECTION_SEPARATION_REQUIRED_IF_LEGACY_M06_BRANCH'
         ELSE 'NO_LEGACY_BRANCH_FAILURE_VISIBLE_IN_THIS_PROJECTION'
       END AS first_failure_if_legacy_m06_branch
FROM current_incidence i
LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = i.pinned_policy_id
LEFT JOIN target_shift s ON s.id_personal = i.id_personal
LEFT JOIN app_presence a ON a.id_incidencia_revision = i.revision_id AND a.id_jornada_programada = s.id
ORDER BY i.master_id, s.id;

-- Optional M06 record-level projection lives in the sibling file and is only
-- safe after its explicit schema preconditions are verified.
ROLLBACK;
