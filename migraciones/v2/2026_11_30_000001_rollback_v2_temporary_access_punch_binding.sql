-- Rollback de aplicación para 2026_11_30_000001_add_v2_temporary_access_punch_binding.sql
--
-- La reversión segura consiste en volver a desplegar una versión de aplicación
-- compatible con el esquema ampliado y CONSERVAR ambas columnas. La versión
-- anterior ignora estas columnas y puede operar con ellas presentes.
--
-- Intencionalmente no se incluye DROP COLUMN: podría destruir vínculos ya
-- confirmados o estados pendientes de recuperación. Nunca retirar columnas
-- pobladas como parte de una reversión de emergencia. Una eventual retirada
-- física requeriría autorización independiente, respaldo y conciliación previa.
--
-- Preflight de solo lectura para documentar la retención del estado:
SELECT `punch_binding_state`, COUNT(*) AS total,
       SUM(`linked_punch_event_uuid` IS NOT NULL) AS linked
FROM `op_rh_v2_solicitudes_acceso_temporal`
GROUP BY `punch_binding_state`;
