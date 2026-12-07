-- Separate least-privilege capability for administrative rest-day exceptions.
-- Route handlers still require authenticated Direction identity and station scope.
INSERT IGNORE INTO `op_rh_v2_permission_grants`
  (`permission_key`, `principal_type`, `principal_id`, `granted`, `active`, `reason`, `source_task`)
VALUES
  ('checador.programacion.excepcion_descanso.editar', 'POSITION', 13, 1, 1,
   'Dirección autoriza excepciones retrospectivas de descanso/programación con motivo y auditoría append-only.',
   'CHECADOR_V2_REST_DAY_EXCEPTION_AUTHORITY_V1');
