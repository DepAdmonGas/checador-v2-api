-- REMOTE-CAPTURE-P01. Additive capture workflow and nullable source fields for Portal-origin events.
-- No existing row is rewritten; biometric rows retain their original non-null values.
ALTER TABLE `op_rh_v2_marcaciones_crudas`
  MODIFY COLUMN `id_dispositivo` INT NULL,
  MODIFY COLUMN `referencia_externa_personal` VARCHAR(64) NULL,
  MODIFY COLUMN `source_timestamp_raw` VARCHAR(64) NULL;

CREATE TABLE `op_rh_v2_portal_capture_operations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `operation_uuid` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `id_usuario` INT NOT NULL,
  `id_personal` INT NOT NULL,
  `identity_id` BIGINT UNSIGNED NOT NULL,
  `telegram_binding_id` INT NOT NULL,
  `workplace_id` INT NOT NULL,
  `estado` ENUM('CHALLENGE_REQUIRED','CHALLENGE_PENDING','CONFIRMED','EXPIRED','CANCELLED') NOT NULL,
  `operation_key_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `active_worker_key` INT GENERATED ALWAYS AS (CASE WHEN `estado` IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING') THEN `id_personal` ELSE NULL END) STORED,
  `challenge_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `last_challenge_at_utc` DATETIME(6) NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  `expires_at_utc` DATETIME(6) NOT NULL,
  `confirmed_at_utc` DATETIME(6) NULL,
  `id_raw_punch` INT NULL,
  `receipt_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_portal_capture_uuid` (`operation_uuid`),
  UNIQUE KEY `uq_portal_capture_operation_idempotency` (`id_usuario`,`operation_key_hash`),
  UNIQUE KEY `uq_portal_capture_open_worker` (`active_worker_key`),
  KEY `ix_portal_capture_user_history` (`id_usuario`,`created_at_utc`),
  KEY `ix_portal_capture_worker_history` (`id_personal`,`created_at_utc`),
  KEY `ix_portal_capture_expiry` (`estado`,`expires_at_utc`),
  CONSTRAINT `fk_portal_capture_user` FOREIGN KEY (`id_usuario`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_worker` FOREIGN KEY (`id_personal`) REFERENCES `op_rh_personal` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_identity` FOREIGN KEY (`identity_id`) REFERENCES `op_rh_v2_portal_worker_identity` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_workplace` FOREIGN KEY (`workplace_id`) REFERENCES `op_rh_localidades` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_raw` FOREIGN KEY (`id_raw_punch`) REFERENCES `op_rh_v2_marcaciones_crudas` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_portal_capture_challenge_count` CHECK (`challenge_count` <= 5),
  CONSTRAINT `chk_portal_capture_window` CHECK (`expires_at_utc` > `created_at_utc`),
  CONSTRAINT `chk_portal_capture_receipt` CHECK (`receipt_json` IS NULL OR JSON_VALID(`receipt_json`)),
  CONSTRAINT `chk_portal_capture_confirmation` CHECK ((`estado`='CONFIRMED' AND `confirmed_at_utc` IS NOT NULL AND `id_raw_punch` IS NOT NULL AND JSON_VALID(`receipt_json`)) OR (`estado`<>'CONFIRMED' AND `confirmed_at_utc` IS NULL AND `id_raw_punch` IS NULL AND `receipt_json` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_portal_capture_challenges` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `operation_id` BIGINT UNSIGNED NOT NULL,
  `generation` TINYINT UNSIGNED NOT NULL,
  `idempotency_key_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `otp_verifier_hmac` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `hmac_key_id` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at_utc` DATETIME(6) NOT NULL,
  `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `estado` ENUM('ACTIVE','SUPERSEDED','CONSUMED','LOCKED','EXPIRED') NOT NULL,
  `disclosed_at_utc` DATETIME(6) NOT NULL,
  `consumed_at_utc` DATETIME(6) NULL,
  `active_operation_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `estado`='ACTIVE' THEN `operation_id` ELSE NULL END) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_portal_capture_challenge_idempotency` (`operation_id`,`idempotency_key_hash`),
  UNIQUE KEY `uq_portal_capture_challenge_generation` (`operation_id`,`generation`),
  UNIQUE KEY `uq_portal_capture_one_active_challenge` (`active_operation_id`),
  KEY `ix_portal_capture_challenge_state` (`operation_id`,`estado`,`expires_at_utc`),
  CONSTRAINT `fk_portal_capture_challenge_operation` FOREIGN KEY (`operation_id`) REFERENCES `op_rh_v2_portal_capture_operations` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_portal_capture_attempts` CHECK (`failed_attempts` <= 5),
  CONSTRAINT `chk_portal_capture_challenge_state` CHECK ((`estado`='CONSUMED' AND `consumed_at_utc` IS NOT NULL) OR (`estado`<>'CONSUMED' AND `consumed_at_utc` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_portal_capture_confirm_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `operation_id` BIGINT UNSIGNED NOT NULL,
  `challenge_id` BIGINT UNSIGNED NOT NULL,
  `idempotency_key_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_fingerprint_hmac` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `outcome_code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `remaining_attempts` TINYINT UNSIGNED NOT NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_portal_capture_confirm_idempotency` (`operation_id`,`idempotency_key_hash`),
  CONSTRAINT `fk_portal_capture_confirm_operation` FOREIGN KEY (`operation_id`) REFERENCES `op_rh_v2_portal_capture_operations` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_confirm_challenge` FOREIGN KEY (`challenge_id`) REFERENCES `op_rh_v2_portal_capture_challenges` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_portal_capture_confirm_attempts` CHECK (`remaining_attempts` <= 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_portal_capture_service_nonces` (
  `nonce_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at_utc` DATETIME(6) NOT NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`nonce_sha256`),
  KEY `ix_portal_capture_nonce_expiry` (`expires_at_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_portal_capture_audit` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `operation_id` BIGINT UNSIGNED NOT NULL,
  `actor_usuario_id` INT NOT NULL,
  `event_type` ENUM('OPERATION_CREATED','CHALLENGE_ISSUED','CHALLENGE_SUPERSEDED','CONFIRM_FAILED','CHALLENGE_LOCKED','PUNCH_CONFIRMED','OPERATION_EXPIRED') NOT NULL,
  `before_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `after_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_portal_capture_audit_operation` (`operation_id`,`id`),
  KEY `ix_portal_capture_audit_actor` (`actor_usuario_id`,`id`),
  CONSTRAINT `fk_portal_capture_audit_operation` FOREIGN KEY (`operation_id`) REFERENCES `op_rh_v2_portal_capture_operations` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_portal_capture_audit_actor` FOREIGN KEY (`actor_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_portal_capture_audit_before` CHECK (JSON_VALID(`before_json`)),
  CONSTRAINT `chk_portal_capture_audit_after` CHECK (JSON_VALID(`after_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_portal_capture_operation_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_capture_operations` FOR EACH ROW
BEGIN
  IF NOT (NEW.`id` <=> OLD.`id`) OR NOT (NEW.`operation_uuid` <=> OLD.`operation_uuid`)
    OR NOT (NEW.`id_usuario` <=> OLD.`id_usuario`) OR NOT (NEW.`id_personal` <=> OLD.`id_personal`)
    OR NOT (NEW.`identity_id` <=> OLD.`identity_id`) OR NOT (NEW.`telegram_binding_id` <=> OLD.`telegram_binding_id`)
    OR NOT (NEW.`workplace_id` <=> OLD.`workplace_id`) OR NOT (NEW.`operation_key_hash` <=> OLD.`operation_key_hash`)
    OR NOT (NEW.`request_fingerprint` <=> OLD.`request_fingerprint`) OR NOT (NEW.`created_at_utc` <=> OLD.`created_at_utc`)
    OR NEW.`challenge_count` < OLD.`challenge_count` OR NEW.`challenge_count` > OLD.`challenge_count` + 1 OR NEW.`challenge_count` > 5
    OR (OLD.`estado`='CONFIRMED' AND NEW.`estado`<>'CONFIRMED')
    OR (OLD.`estado` IN ('EXPIRED','CANCELLED') AND NEW.`estado`<>OLD.`estado`)
    OR NOT ((OLD.`estado`=NEW.`estado`) OR (OLD.`estado`='CHALLENGE_REQUIRED' AND NEW.`estado` IN ('CHALLENGE_PENDING','EXPIRED','CANCELLED'))
      OR (OLD.`estado`='CHALLENGE_PENDING' AND NEW.`estado` IN ('CONFIRMED','EXPIRED','CANCELLED'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: operación inmutable o transición inválida.';
  END IF;
  IF NEW.`challenge_count`=OLD.`challenge_count`+1 THEN
    IF NEW.`estado`<>'CHALLENGE_PENDING' OR NEW.`last_challenge_at_utc` IS NULL
      OR (OLD.`last_challenge_at_utc` IS NOT NULL AND NEW.`last_challenge_at_utc`<=OLD.`last_challenge_at_utc`) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: emisión de reto inválida.';
    END IF;
  ELSEIF NOT (NEW.`last_challenge_at_utc` <=> OLD.`last_challenge_at_utc`) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: fecha de reto inmutable.';
  END IF;
  IF NEW.`estado`='CONFIRMED' THEN
    IF OLD.`estado`<>'CHALLENGE_PENDING' OR NEW.`confirmed_at_utc` IS NULL
      OR NEW.`id_raw_punch` IS NULL OR NOT JSON_VALID(NEW.`receipt_json`) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: confirmación inválida.';
    END IF;
  ELSEIF NEW.`confirmed_at_utc` IS NOT NULL OR NEW.`id_raw_punch` IS NOT NULL OR NEW.`receipt_json` IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: recibo sólo permitido en confirmación.';
  END IF;
  IF OLD.`estado`='CONFIRMED' AND (
      NOT (NEW.`confirmed_at_utc` <=> OLD.`confirmed_at_utc`)
      OR NOT (NEW.`id_raw_punch` <=> OLD.`id_raw_punch`)
      OR NOT (NEW.`receipt_json` <=> OLD.`receipt_json`)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: recibo confirmado inmutable.';
  END IF;
END$$
CREATE TRIGGER `trg_portal_capture_operation_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_capture_operations` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: las operaciones no se eliminan.'; END$$
CREATE TRIGGER `trg_portal_capture_challenge_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_capture_challenges` FOR EACH ROW
BEGIN
  IF NOT (NEW.`id` <=> OLD.`id`) OR NOT (NEW.`operation_id` <=> OLD.`operation_id`)
    OR NOT (NEW.`generation` <=> OLD.`generation`) OR NOT (NEW.`idempotency_key_hash` <=> OLD.`idempotency_key_hash`)
    OR NOT (NEW.`request_fingerprint` <=> OLD.`request_fingerprint`) OR NOT (NEW.`otp_verifier_hmac` <=> OLD.`otp_verifier_hmac`)
    OR NOT (NEW.`hmac_key_id` <=> OLD.`hmac_key_id`) OR NOT (NEW.`expires_at_utc` <=> OLD.`expires_at_utc`)
    OR NOT (NEW.`disclosed_at_utc` <=> OLD.`disclosed_at_utc`) OR NEW.`failed_attempts` < OLD.`failed_attempts`
    OR NEW.`failed_attempts` > 5 OR (OLD.`estado`<>'ACTIVE' AND NEW.`estado`<>OLD.`estado`)
    OR (OLD.`estado`='ACTIVE' AND NEW.`estado` NOT IN ('ACTIVE','SUPERSEDED','CONSUMED','LOCKED','EXPIRED')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: reto inmutable o transición inválida.';
  END IF;
END$$
CREATE TRIGGER `trg_portal_capture_challenge_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_capture_challenges` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: los retos no se eliminan.'; END$$
CREATE TRIGGER `trg_portal_capture_confirm_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_capture_confirm_requests` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: las confirmaciones son inmutables.'; END$$
CREATE TRIGGER `trg_portal_capture_confirm_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_capture_confirm_requests` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: las confirmaciones no se eliminan.'; END$$
CREATE TRIGGER `trg_portal_capture_audit_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_capture_audit` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: la auditoría es inmutable.'; END$$
CREATE TRIGGER `trg_portal_capture_audit_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_capture_audit` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REMOTE-CAPTURE: la auditoría no se elimina.'; END$$
DELIMITER ;
