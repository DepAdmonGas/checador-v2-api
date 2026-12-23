ALTER TABLE `op_rh_v2_attendance_policy_versions`
  ADD COLUMN `incidence_authorization_rules_json` JSON NULL
  AFTER `incidence_deadline_days`;

ALTER TABLE `op_rh_v2_incidencias_revisiones`
  ADD COLUMN `id_politica_m11` BIGINT UNSIGNED NULL
  AFTER `aprobado_por_usuario_id`,
  ADD KEY `idx_v2_incid_rev_policy_m11` (`id_politica_m11`),
  ADD CONSTRAINT `fk_v2_incid_rev_policy_m11`
    FOREIGN KEY (`id_politica_m11`)
    REFERENCES `op_rh_v2_attendance_policy_versions` (`id`)
    ON DELETE RESTRICT;
