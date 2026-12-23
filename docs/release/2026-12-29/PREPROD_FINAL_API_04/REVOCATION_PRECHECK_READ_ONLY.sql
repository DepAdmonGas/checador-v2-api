-- Solo lectura. Ejecutar únicamente después de que la migración base 12-22-000001
-- esté instalada y antes de decidir si se necesita el addendum opcional.
SELECT 'bd_admongas_v2_preprod' AS expected_schema,DATABASE() AS plesk_selected_schema,
       COUNT(*) AS existing_source_policy_versions,
       COUNT(DISTINCT policy_ref) AS distinct_policy_refs,
       MIN(effective_from_local_date) AS earliest_effective_date,
       MAX(effective_from_local_date) AS latest_effective_date
FROM `bd_admongas_v2_preprod`.`op_rh_v2_attendance_source_policy_versions`;

-- Si el conteo es mayor que cero, el DEFAULT ACTIVE del addendum hace que las
-- versiones existentes se interpreten ACTIVE al consultar policy_state. Registrar
-- y revisar ese efecto con el propietario de políticas antes de habilitar REVOKE.
