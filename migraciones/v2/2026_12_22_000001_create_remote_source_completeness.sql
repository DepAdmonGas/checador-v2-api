-- CHECADOR-REMOTE-19. Additive, versioned source expectations and evidence.
-- This migration is a proposal and isolated-test artifact only. Do not apply
-- it to bd_admongas, production, or preproduction without separate approval.

CREATE TABLE `op_rh_v2_attendance_source_policy_versions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `policy_ref` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `id_personal` INT NOT NULL,
  `workplace_id` INT NOT NULL,
  `policy_version` INT UNSIGNED NOT NULL,
  `effective_from_local_date` DATE NOT NULL,
  `source_mode` ENUM('BIOMETRIC_ONLY','REMOTE_ONLY','MIXED') NOT NULL,
  `approved_by_user_id` INT NOT NULL,
  `approval_ref` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `reason` VARCHAR(500) NOT NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_source_policy_ref` (`policy_ref`),
  UNIQUE KEY `uq_source_policy_version` (`id_personal`,`workplace_id`,`policy_version`),
  UNIQUE KEY `uq_source_policy_effective_date` (`id_personal`,`workplace_id`,`effective_from_local_date`),
  KEY `ix_source_policy_lookup` (`id_personal`,`workplace_id`,`effective_from_local_date`,`policy_version`),
  CONSTRAINT `fk_source_policy_worker` FOREIGN KEY (`id_personal`) REFERENCES `op_rh_personal` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_source_policy_workplace` FOREIGN KEY (`workplace_id`) REFERENCES `op_rh_localidades` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_source_policy_actor` FOREIGN KEY (`approved_by_user_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_source_policy_reason` CHECK (CHAR_LENGTH(TRIM(`reason`)) BETWEEN 5 AND 500),
  CONSTRAINT `chk_source_policy_approval_ref` CHECK (CHAR_LENGTH(TRIM(`approval_ref`)) BETWEEN 8 AND 80)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_source_completeness_evaluations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `source_completeness_ref` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `input_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `source_policy_id` BIGINT UNSIGNED NULL,
  `id_jornada_programada` BIGINT UNSIGNED NOT NULL,
  `id_personal` INT NOT NULL,
  `workplace_id` INT NOT NULL,
  `fecha_jornada_local` DATE NOT NULL,
  `window_from_utc` DATETIME NOT NULL,
  `window_to_utc` DATETIME NOT NULL,
  `source_completeness_status` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NOT NULL,
  `time_window_attribution` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NOT NULL,
  `applicable_sources_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `reason_codes_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `source_evidence_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `manifest_digest` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `evaluated_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_source_completeness_ref` (`source_completeness_ref`),
  UNIQUE KEY `uq_source_completeness_fingerprint` (`input_fingerprint`),
  KEY `ix_source_completeness_journey` (`id_personal`,`workplace_id`,`fecha_jornada_local`,`evaluated_at_utc`),
  CONSTRAINT `fk_source_completeness_policy` FOREIGN KEY (`source_policy_id`) REFERENCES `op_rh_v2_attendance_source_policy_versions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_source_completeness_shift` FOREIGN KEY (`id_jornada_programada`) REFERENCES `op_rh_v2_jornadas_programadas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_source_completeness_worker` FOREIGN KEY (`id_personal`) REFERENCES `op_rh_personal` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_source_completeness_workplace` FOREIGN KEY (`workplace_id`) REFERENCES `op_rh_localidades` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_source_completeness_window` CHECK (`window_to_utc` > `window_from_utc`),
  CONSTRAINT `chk_source_completeness_json` CHECK (JSON_VALID(`applicable_sources_json`) AND JSON_VALID(`reason_codes_json`) AND JSON_VALID(`source_evidence_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `op_rh_v2_pareos_jornada`
  ADD COLUMN `source_completeness_ref` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN `source_completeness_status` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NULL,
  ADD COLUMN `source_completeness_contract_version` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN `time_window_attribution` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NULL,
  ADD COLUMN `applicable_sources_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ADD KEY `ix_pareo_source_completeness` (`source_completeness_status`,`fecha_jornada_local`),
  ADD CONSTRAINT `fk_pareo_source_completeness` FOREIGN KEY (`source_completeness_ref`) REFERENCES `op_rh_v2_source_completeness_evaluations` (`source_completeness_ref`) ON DELETE RESTRICT,
  ADD CONSTRAINT `chk_pareo_source_completeness_json` CHECK (`applicable_sources_json` IS NULL OR JSON_VALID(`applicable_sources_json`));

ALTER TABLE `op_rh_v2_calculos_jornada`
  ADD COLUMN `source_completeness_ref` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN `source_completeness_status` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NULL,
  ADD COLUMN `source_completeness_contract_version` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN `time_window_attribution` ENUM('VERIFIED','INCOMPLETE','UNKNOWN') NULL,
  ADD COLUMN `estado_finalidad` ENUM('FINAL','REVIEW_REQUIRED','DATA_INCOMPLETE') NULL,
  ADD KEY `ix_calculo_source_completeness` (`source_completeness_status`,`estado_finalidad`),
  ADD CONSTRAINT `fk_calculo_source_completeness` FOREIGN KEY (`source_completeness_ref`) REFERENCES `op_rh_v2_source_completeness_evaluations` (`source_completeness_ref`) ON DELETE RESTRICT;

DELIMITER $$

CREATE TRIGGER `trg_source_policy_before_update`
BEFORE UPDATE ON `op_rh_v2_attendance_source_policy_versions` FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-19: source policy versions are append-only.';
END$$

CREATE TRIGGER `trg_source_policy_before_delete`
BEFORE DELETE ON `op_rh_v2_attendance_source_policy_versions` FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-19: source policy versions are append-only.';
END$$

CREATE TRIGGER `trg_source_completeness_before_update`
BEFORE UPDATE ON `op_rh_v2_source_completeness_evaluations` FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-19: source evidence evaluations are append-only.';
END$$

CREATE TRIGGER `trg_source_completeness_before_delete`
BEFORE DELETE ON `op_rh_v2_source_completeness_evaluations` FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-19: source evidence evaluations are append-only.';
END$$

DELIMITER ;
