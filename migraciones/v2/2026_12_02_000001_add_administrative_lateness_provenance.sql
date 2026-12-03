-- Checador V2: additive automatic lateness provenance.
-- Approved for implementation and isolated testing; operational application
-- requires a separate deployment decision and schema/grant preflight.
-- Existing evaluations remain NULL; no historical backfill is performed.
ALTER TABLE `op_rh_v2_evaluaciones_administrativas`
  ADD COLUMN `estado_retardo_automatico` VARCHAR(24) NULL,
  ADD COLUMN `id_politica_m11` BIGINT UNSIGNED NULL,
  ADD COLUMN `tolerancia_retardo_segundos` INT UNSIGNED NULL,
  ADD COLUMN `id_calculo_segmento_entrada` BIGINT UNSIGNED NULL,
  ADD COLUMN `id_marcacion_entrada` INT NULL,
  ADD KEY `idx_eval_retardo_politica` (`id_politica_m11`),
  ADD KEY `idx_eval_retardo_segmento` (`id_calculo_segmento_entrada`),
  ADD KEY `idx_eval_retardo_marcacion` (`id_marcacion_entrada`),
  ADD CONSTRAINT `fk_eval_retardo_politica` FOREIGN KEY (`id_politica_m11`) REFERENCES `op_rh_v2_attendance_policy_versions` (`id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_eval_retardo_segmento` FOREIGN KEY (`id_calculo_segmento_entrada`) REFERENCES `op_rh_v2_calculos_segmentos` (`id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_eval_retardo_marcacion` FOREIGN KEY (`id_marcacion_entrada`) REFERENCES `op_rh_v2_marcaciones_crudas` (`id`) ON DELETE RESTRICT;
