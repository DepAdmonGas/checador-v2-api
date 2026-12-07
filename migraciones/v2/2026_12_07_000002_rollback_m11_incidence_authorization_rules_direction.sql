DELETE FROM `op_rh_v2_permission_grants`
WHERE `permission_key` = 'checador.configuracion.incidencias_autorizacion.editar'
  AND `principal_type` = 'POSITION'
  AND `principal_id` = 13
  AND `source_task` = 'CHECADOR_V2_M11_INCIDENCE_AUTHORIZATION_V1';
