-- Solo lectura opcional. Ejecutar solo si PREPROD_PREFLIGHT confirmó estas
-- columnas: revisiones.id_m06_authorization_evidence y evidence.id_localidad,
-- evidence.id_politica_m11. Si el contrato M06 no está instalado, no ejecutar.
SELECT
  app.id AS application_id,
  rev.id AS incidence_revision_id,
  m.id AS incidence_master_id,
  c.id_estacion AS calculation_workplace_id,
  rev.id_politica_m11 AS pinned_m11_policy_id,
  policy.workplace_id AS policy_workplace_id,
  rev.id_m06_authorization_evidence AS evidence_reference_id,
  evidence.id AS evidence_id,
  evidence.id_localidad AS canonical_evidence_locality_id,
  evidence.id_politica_m11 AS evidence_policy_id,
  rev.creado_por_usuario_id AS revision_creator_id,
  rev.aprobado_por_usuario_id AS revision_approver_id,
  CASE WHEN evidence.id IS NULL THEN 'M06_EVIDENCE_ABSENT_REVIEW_ACTIVATION_TIME'
       WHEN evidence.id_localidad<>policy.workplace_id THEN 'POLICY_LOCALITY_DIFFERS_FROM_CANONICAL_EVIDENCE'
       WHEN evidence.id_localidad<>c.id_estacion THEN 'CANONICAL_EVIDENCE_LOCALITY_DIFFERS_FROM_SHIFT_OTHER_DOMAIN_CODE'
       WHEN evidence.id_politica_m11<>rev.id_politica_m11 THEN 'POLICY_REFERENCE_DIFFERS_REVIEW_M06_EVIDENCE'
       ELSE 'LOCALITY_AND_POLICY_REFERENCES_MATCH' END AS m06_locality_review
FROM `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_aplicaciones` app
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_revisiones` rev ON rev.id=app.id_incidencia_revision
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_incidencias_maestro` m ON m.id=rev.id_incidencia_maestro
JOIN `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada` c
  ON c.id=(SELECT c2.id FROM `bd_admongas_v2_preprod`.`op_rh_v2_calculos_jornada` c2
            WHERE c2.id_jornada_programada=app.id_jornada_programada
            ORDER BY c2.revision_numero DESC,c2.id DESC LIMIT 1)
LEFT JOIN `bd_admongas_v2_preprod`.`op_rh_v2_attendance_policy_versions` policy ON policy.id=rev.id_politica_m11
LEFT JOIN `bd_admongas_v2_preprod`.`op_rh_v2_m06_authorization_evidence` evidence ON evidence.id=rev.id_m06_authorization_evidence
WHERE app.fecha_jornada_local='2026-12-03' AND c.id_estacion=1 AND app.estado_aplicacion='APPLIED'
  AND rev.estado_revision='ACTIVE' AND rev.revision_numero=m.revision_actual AND m.estado_actual='ACTIVE'
ORDER BY app.id;
