-- Specific M11 rule capability: Direction only; request handlers still recheck
-- active institutional identity and canonical locality scope on every request.
INSERT IGNORE INTO `op_rh_v2_permission_grants`
  (`permission_key`, `principal_type`, `principal_id`, `granted`, `active`, `reason`, `source_task`)
VALUES
  ('checador.configuracion.incidencias_autorizacion.editar', 'POSITION', 13, 1, 1,
   'Dirección configura prospectivamente reglas canónicas M06 por localidad autorizada.',
   'CHECADOR_V2_M11_INCIDENCE_AUTHORIZATION_V1');
