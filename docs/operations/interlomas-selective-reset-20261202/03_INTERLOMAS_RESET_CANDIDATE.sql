-- CHECADOR V2 / INTERLOMAS — CANDIDATO DE RESET (BLOQUEADO / NO EJECUTABLE)
--
-- Esta revisión deliberadamente NO contiene DELETE/UPDATE/INSERT/ALTER/DROP/
-- TRUNCATE, START TRANSACTION ni COMMIT. No se verificó el esquema desplegado:
-- el socket local bd_admongas_v2_preprod no estaba disponible y Plesk no fue consultado.
-- No agregar DML a este archivo hasta recibir el preflight real, ordenar las FKs,
-- revisar triggers y obtener una autorización separada para el reset exacto.

SELECT 'BLOCKED_NO_DEPLOYED_SCHEMA_READBACK_NO_MUTATIONS_APPROVED' AS reset_candidate_status,
       'No records are currently authorized for deletion or update.' AS disposition;

-- Invariantes de retención que este procedimiento no debe vulnerar:
--   * op_rh_personal y datos/identidad documental del personal: CONSERVAR.
--   * PunchEvent raw, metadata Level 2, telemetría, secuencias y generaciones:
--     CONSERVAR; no reiniciar secuencias ni borrar evidencia append-only.
--   * Historial de asignación dispositivo-estación e identidades de dispositivo:
--     CONSERVAR.
--   * Solicitudes/PIN, intentos, límites, alertas y decisiones auditadas:
--     CONSERVAR; no reiniciar controles de seguridad.
--   * Plantillas/asignaciones versionadas, auditorías, políticas M11, zonas horarias,
--     grants y configuración institucional/global: CONSERVAR.
--   * Jornadas, pareos, cálculos, incidencias, revisiones, comparaciones y snapshots:
--     CONSERVAR hasta identificar retención/immutability y mecanismo canónico de corrección.
--   * Datos de cualquier otra estación, catálogos, usuarios, puestos, roles y permisos:
--     CONSERVAR.
--
-- No se ha preparado orden DELETE dependiente de FK porque las relaciones y triggers
-- desplegados no fueron leídos. La migración del repositorio no prueba la estructura
-- de la base objetivo. El reset seguro actualmente preparado es una operación NO-OP.
