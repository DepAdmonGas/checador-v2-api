ALTER TABLE `op_rh_v2_marcaciones_crudas`
  ADD INDEX `idx_estacion_ocurrido` (`id_estacion_resuelta`, `ocurrido_at_utc`);
