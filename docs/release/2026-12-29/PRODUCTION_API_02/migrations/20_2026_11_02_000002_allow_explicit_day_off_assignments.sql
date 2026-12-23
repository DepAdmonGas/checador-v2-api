ALTER TABLE `op_rh_v2_turnos_asignaciones`
  MODIFY COLUMN `id_plantilla` INT UNSIGNED NULL COMMENT 'NULL = explicit day off; otherwise FK to op_rh_v2_turnos_plantillas';
