-- Solo lectura. No selecciona DB por defecto: todo objeto de aplicación está calificado.
-- Alcance reproducido desde la evidencia pegada: estación 1, fecha 2026-12-03.
-- Devuelve IDs internos y banderas, no nombres, motivos, tokens ni credenciales.

SELECT 'bd_admongas_v2_preprod' AS expected_schema,
       1 AS requested_station_id, '2026-12-03' AS requested_local_date,
       DATABASE() AS plesk_selected_schema, VERSION() AS server_version;

-- Aplicaciones de incidencias activas y vigentes de las jornadas con P2 actual.
-- Las banderas no presuponen que la rama M06 esté activa; use la consulta siguiente
-- para comparar locality evidence cuando sus columnas hayan sido confirmadas.
SELECT
  app.id AS application_id,
  app.id_incidencia_revision AS incidence_revision_id,
  rev.id_incidencia_maestro AS incidence_master_id,
  m.id_personal AS worker_id,
  c.id_estacion AS calculation_workplace_id,
  c.fecha_jornada_local AS calculation_local_date,
  app.fecha_jornada_local AS application_local_date,
  app.estado_aplicacion AS application_status,
  rev.revision_numero AS revision_number,
  m.revision_actual AS master_current_revision,
  rev.estado_revision AS revision_status,
  m.estado_actual AS master_status,
  m.tipo_incidencia,
  m.alcance_incidencia,
  m.id_estacion AS master_scope_locality_id,
  rev.id_politica_m11 AS pinned_m11_policy_id,
  policy.id AS joined_m11_policy_id,
  policy.workplace_id AS policy_workplace_id,
  policy.effective_from_local_date AS policy_effective_from_local_date,
  policy.retardo_tolerance_minutes AS policy_lateness_tolerance_minutes,
  policy.possible_absence_threshold_minutes AS policy_possible_absence_threshold_minutes,
  policy.incidence_deadline_days AS policy_incidence_deadline_days,
  rev.creado_por_usuario_id AS revision_creator_id,
  rev.aprobado_por_usuario_id AS revision_approver_id,
  CASE WHEN rev.motivo IS NULL OR CHAR_LENGTH(TRIM(rev.motivo))=0 THEN 1 ELSE 0 END AS motive_empty,
  CASE WHEN OCTET_LENGTH(rev.motivo)>2000 THEN 1 ELSE 0 END AS motive_over_2000_bytes,
  CASE WHEN policy.incidence_authorization_rules_json IS NULL THEN 0 ELSE 1 END AS m11_rules_present,
  CASE WHEN policy.incidence_authorization_rules_json IS NOT NULL
         AND JSON_VALID(policy.incidence_authorization_rules_json)=1 THEN 1 ELSE 0 END AS m11_rules_json_valid,
  JSON_LENGTH(policy.incidence_authorization_rules_json) AS m11_rules_item_count,
  CASE WHEN policy.incidence_authorization_rules_json IS NOT NULL
         AND JSON_VALID(policy.incidence_authorization_rules_json)=1
         AND JSON_LENGTH(policy.incidence_authorization_rules_json) IN (5,6)
         AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_LATENESS'))='BOOLEAN'
         AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.AUTHORIZED_EARLY_DEPARTURE'))='BOOLEAN'
         AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.VACATION'))='BOOLEAN'
         AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.PERMISSION'))='BOOLEAN'
         AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.DISABILITY'))='BOOLEAN'
         AND ((JSON_LENGTH(policy.incidence_authorization_rules_json)=5 AND JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION') IS NULL)
           OR (JSON_LENGTH(policy.incidence_authorization_rules_json)=6 AND JSON_TYPE(JSON_EXTRACT(policy.incidence_authorization_rules_json,'$.OFFICIAL_MISSION'))='BOOLEAN'))
       THEN 1 ELSE 0 END AS m11_rules_shape_valid,
  CASE WHEN policy.id IS NOT NULL AND policy.workplace_id=c.id_estacion THEN 1 ELSE 0 END AS policy_workplace_matches_shift,
  CASE WHEN policy.id IS NOT NULL AND policy.effective_from_local_date<=m.fecha_inicio_local THEN 1 ELSE 0 END AS policy_effective_by_incidence_start,
  (SELECT p2.id
     FROM `bd_admongas_v2_preprod`.`op_rh_v2_attendance_policy_versions` p2
    WHERE p2.workplace_id=policy.workplace_id
      AND p2.effective_from_local_date<=m.fecha_inicio_local
    ORDER BY p2.effective_from_local_date DESC,p2.policy_version DESC
    LIMIT 1) AS effective_m11_policy_for_scope,
  CASE
    WHEN rev.id_politica_m11 IS NULL THEN 'POLICY_PROVENANCE_REQUIRED_OR_LEGACY_REVIEW'
    WHEN policy.id IS NULL THEN 'PINNED_POLICY_ROW_MISSING'
    WHEN m.tipo_incidencia NOT IN ('AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION') THEN 'UNSUPPORTED_INCIDENCE_TYPE'
    WHEN rev.creado_por_usuario_id IS NULL OR rev.creado_por_usuario_id<1 THEN 'CREATOR_MISSING'
    WHEN rev.aprobado_por_usuario_id<1 THEN 'APPROVER_NONPOSITIVE_LEGACY_BRANCH_REVIEW'
    WHEN rev.motivo IS NULL OR CHAR_LENGTH(TRIM(rev.motivo))=0 THEN 'MOTIVE_EMPTY'
    WHEN OCTET_LENGTH(rev.motivo)>2000 THEN 'MOTIVE_TOO_LONG'
    WHEN policy.effective_from_local_date IS NULL OR policy.effective_from_local_date>m.fecha_inicio_local THEN 'POLICY_NOT_EFFECTIVE_AT_INCIDENCE_START'
    WHEN m.alcance_incidencia='WORKPLACE' AND m.id_estacion IS NOT NULL AND m.id_estacion<>policy.workplace_id THEN 'MASTER_POLICY_LOCALITY_MISMATCH_REVIEW'
    WHEN (SELECT p2.id
            FROM `bd_admongas_v2_preprod`.`op_rh_v2_attendance_policy_versions` p2
           WHERE p2.workplace_id=policy.workplace_id
             AND p2.effective_from_local_date<=m.fecha_inicio_local
           ORDER BY p2.effective_from_local_date DESC,p2.policy_version DESC LIMIT 1)<>rev.id_politica_m11 THEN 'PINNED_POLICY_NOT_EFFECTIVE_FOR_SCOPE_OTHER_DOMAIN_CODE'
    ELSE 'NO_COMMON_FAILURE_VISIBLE_REVIEW_M06_OR_APPROVER_BRANCH'
  END AS first_sql_review_finding
FROM `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_aplicaciones` app
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_revisiones` rev
  ON rev.id=app.id_incidencia_revision
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_maestro` m
  ON m.id=rev.id_incidencia_maestro
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada` c
  ON c.id=(SELECT c2.id
             FROM `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada` c2
            WHERE c2.id_jornada_programada=app.id_jornada_programada
            ORDER BY c2.revision_numero DESC,c2.id DESC LIMIT 1)
LEFT JOIN `bd_admongas_v2_preprod`.`op_rh_v2_attendance_policy_versions` policy
  ON policy.id=rev.id_politica_m11
WHERE app.fecha_jornada_local='2026-12-03'
  AND c.id_estacion=1
  AND app.estado_aplicacion='APPLIED'
  AND rev.estado_revision='ACTIVE'
  AND rev.revision_numero=m.revision_actual
  AND rev.aprobado_por_usuario_id IS NOT NULL
  AND m.estado_actual='ACTIVE'
  AND m.fecha_inicio_local<='2026-12-03'
  AND m.fecha_fin_local>='2026-12-03'
  AND m.alcance_incidencia IN ('WORKER','WORKPLACE')
ORDER BY app.id;
