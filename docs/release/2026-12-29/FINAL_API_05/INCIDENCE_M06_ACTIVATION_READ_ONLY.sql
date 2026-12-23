-- Optional M06 projection. Run only after the schema inventory and the official
-- M06 operational preflight confirm all listed tables/columns/triggers exist.
-- MariaDB 10.11 compatible; SELECT only; no motive text, names or credentials.
-- Reuse the three @diag_* session parameters from INCIDENCE_PROVENANCE_READ_ONLY.sql.
START TRANSACTION READ ONLY;
SELECT m.id AS master_id, r.id AS revision_id,
       r.creado_at_utc AS revision_created_at_utc,
       r.id_m06_responsibility_version AS responsibility_version_id,
       r.modalidad_autorizacion_m06 AS revision_authorization_modality,
       r.id_m06_authorization_evidence AS revision_evidence_reference_id,
       evidence.id AS evidence_id,
       evidence.id_localidad AS evidence_canonical_locality_id,
       evidence.id_politica_m11 AS evidence_policy_id,
       evidence.accion AS evidence_action,
       evidence.modalidad AS evidence_modality,
       evidence.permission_decision,
       evidence.created_at_utc AS evidence_created_at_utc,
       auth_version.estado AS responsibility_version_state,
       auth_version.efectiva_desde_utc AS responsibility_effective_from_utc,
       auth_version.efectiva_hasta_utc AS responsibility_effective_until_utc,
       auth_version.publicado_at_utc AS responsibility_published_at_utc,
       first_version.publicado_at_utc AS first_m06_activation_at_utc,
       request_revision.id AS request_revision_id,
       request_revision.estado_revision AS request_revision_state,
       request_revision.creado_por_usuario_id AS request_actor_id,
       result_link.id_incidencia_revision AS linked_result_revision_id,
       CASE
         WHEN control.id_localidad IS NULL AND evidence.id IS NULL
           THEN 'NO_M06_ACTIVATION_OR_EVIDENCE_ROW_FOUND_CHECK_SCHEMA_PREFLIGHT'
         WHEN control.ultima_version_numero IS NULL OR control.ultima_version_numero = 0
           THEN 'NEVER_ACTIVATED_ONLY_IF_ALL_M06_COUNTS_AND_PUBLICATION_EVIDENCE_ARE_ZERO'
         WHEN first_version.id IS NULL OR first_version.estado <> 'PUBLISHED'
           THEN 'M06_ACTIVATION_STATE_INVALID_OR_INCOMPLETE'
         WHEN evidence.id IS NULL AND r.creado_at_utc >= first_version.publicado_at_utc
           THEN 'INCIDENCE_AUTHORIZATION_EVIDENCE_REQUIRED'
         WHEN evidence.id IS NULL AND r.creado_at_utc < first_version.publicado_at_utc
           THEN 'PRE_ACTIVATION_LEGACY_PROVENANCE_BRANCH'
         WHEN evidence.id <> r.id_m06_authorization_evidence
           THEN 'INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID'
         WHEN evidence.id_localidad <> COALESCE(policy.workplace_id, s.id_estacion)
           THEN 'INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID'
         WHEN evidence.id_politica_m11 <> r.id_politica_m11
           THEN 'INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID'
         ELSE 'M06_EVIDENCE_PRESENT_CONTINUE_FULL_EVIDENCE_AND_M11_VALIDATION'
       END AS m06_first_branch_candidate
FROM op_rh_v2_incidencias_maestro m
JOIN op_rh_v2_incidencias_revisiones r
  ON r.id_incidencia_maestro = m.id AND r.revision_numero = m.revision_actual
LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = r.id_politica_m11
LEFT JOIN op_rh_v2_jornadas_programadas s
  ON s.id_personal = m.id_personal AND s.id_estacion = @diag_workplace_id
 AND s.fecha_jornada_local = @diag_work_date AND s.tipo_jornada = 'SCHEDULED'
LEFT JOIN op_rh_v2_m06_authorization_evidence evidence
  ON evidence.id = r.id_m06_authorization_evidence
LEFT JOIN op_rh_v2_m06_responsibility_versions auth_version
  ON auth_version.id = r.id_m06_responsibility_version
LEFT JOIN op_rh_v2_m06_responsibility_workplace_control control
  ON control.id_localidad = COALESCE(evidence.id_localidad,policy.workplace_id,@diag_workplace_id)
LEFT JOIN op_rh_v2_m06_responsibility_versions first_version
  ON first_version.id_localidad = control.id_localidad AND first_version.version_numero = 1
LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions request_link
  ON request_link.id_evidence = evidence.id AND request_link.relacion = 'REQUEST'
LEFT JOIN op_rh_v2_incidencias_revisiones request_revision
  ON request_revision.id = request_link.id_incidencia_revision
LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions result_link
  ON result_link.id_evidence = evidence.id AND result_link.relacion = 'RESULT'
 AND result_link.id_incidencia_revision = r.id
WHERE m.id_personal = @diag_worker_id
  AND m.estado_actual = 'ACTIVE'
  AND m.fecha_inicio_local <= @diag_work_date
  AND m.fecha_fin_local >= @diag_work_date
  AND r.estado_revision = 'ACTIVE'
ORDER BY m.id, s.id;
ROLLBACK;
