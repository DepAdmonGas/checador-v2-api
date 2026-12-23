CREATE TABLE `op_rh_v2_permission_grants` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `permission_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `principal_type` ENUM('POSITION', 'USER') NOT NULL,
  `principal_id` INT UNSIGNED NOT NULL,
  `granted` TINYINT(1) NOT NULL DEFAULT 1,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `reason` VARCHAR(255) NOT NULL,
  `source_task` VARCHAR(96) NOT NULL,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at_utc` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at_utc` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_v2_permission_principal` (`permission_key`, `principal_type`, `principal_id`),
  KEY `idx_v2_permission_active` (`permission_key`, `active`, `granted`),
  CONSTRAINT `chk_v2_permission_principal_positive` CHECK (`principal_id` > 0),
  CONSTRAINT `chk_v2_permission_boolean_values` CHECK (`granted` IN (0, 1) AND `active` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
