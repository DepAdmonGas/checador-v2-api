-- M11 versioned possible-absence threshold and temporal attendance snapshots.
-- Additive only. Historical policy/evaluation rows remain NULL; no backfill.
ALTER TABLE `op_rh_v2_attendance_policy_versions`
  ADD COLUMN `possible_absence_threshold_minutes` INT UNSIGNED NULL AFTER `retardo_tolerance_minutes`,
  ADD CONSTRAINT `chk_m11_possible_absence_after_tolerance`
    CHECK (`possible_absence_threshold_minutes` IS NULL OR `possible_absence_threshold_minutes` > `retardo_tolerance_minutes`);

ALTER TABLE `op_rh_v2_evaluaciones_administrativas`
  ADD COLUMN `estado_entrada_temporal` VARCHAR(24) NULL,
  ADD COLUMN `umbral_posible_falta_segundos` BIGINT UNSIGNED NULL;
