-- CHECADOR-REMOTE-19 rollback for isolated deployments only.
-- This removes all REMOTE-19 schema objects and their derived data. Never run
-- after source evidence has been accepted as part of an institutional record.

DROP TRIGGER IF EXISTS `trg_source_completeness_before_delete`;
DROP TRIGGER IF EXISTS `trg_source_completeness_before_update`;
DROP TRIGGER IF EXISTS `trg_source_policy_before_delete`;
DROP TRIGGER IF EXISTS `trg_source_policy_before_update`;

ALTER TABLE `op_rh_v2_calculos_jornada`
  DROP FOREIGN KEY `fk_calculo_source_completeness`,
  DROP KEY `ix_calculo_source_completeness`,
  DROP COLUMN `estado_finalidad`,
  DROP COLUMN `time_window_attribution`,
  DROP COLUMN `source_completeness_contract_version`,
  DROP COLUMN `source_completeness_status`,
  DROP COLUMN `source_completeness_ref`;

ALTER TABLE `op_rh_v2_pareos_jornada`
  DROP FOREIGN KEY `fk_pareo_source_completeness`,
  DROP KEY `ix_pareo_source_completeness`,
  DROP CONSTRAINT `chk_pareo_source_completeness_json`,
  DROP COLUMN `applicable_sources_json`,
  DROP COLUMN `time_window_attribution`,
  DROP COLUMN `source_completeness_contract_version`,
  DROP COLUMN `source_completeness_status`,
  DROP COLUMN `source_completeness_ref`;

DROP TABLE `op_rh_v2_source_completeness_evaluations`;
DROP TABLE `op_rh_v2_attendance_source_policy_versions`;
