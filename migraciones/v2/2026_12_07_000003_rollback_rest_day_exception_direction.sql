DELETE FROM `op_rh_v2_permission_grants`
WHERE `permission_key` = 'checador.programacion.excepcion_descanso.editar'
  AND `principal_type` = 'POSITION'
  AND `principal_id` = 13
  AND `source_task` = 'CHECADOR_V2_REST_DAY_EXCEPTION_AUTHORITY_V1';
