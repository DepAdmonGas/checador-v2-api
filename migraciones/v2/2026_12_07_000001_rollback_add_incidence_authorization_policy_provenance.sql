-- Rollback only when no deployed revision depends on this association.
ALTER TABLE `op_rh_v2_incidencias_revisiones`
  DROP FOREIGN KEY `fk_v2_incid_rev_policy_m11`,
  DROP INDEX `idx_v2_incid_rev_policy_m11`,
  DROP COLUMN `id_politica_m11`;

ALTER TABLE `op_rh_v2_attendance_policy_versions`
  DROP COLUMN `incidence_authorization_rules_json`;
