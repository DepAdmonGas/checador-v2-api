CREATE TABLE `op_rh_v2_m11_configuration_audit` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_portal_user_id` INT UNSIGNED NOT NULL,
  `permission_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `workplace_id` INT UNSIGNED NULL,
  `entity_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `entity_id` BIGINT UNSIGNED NULL,
  `action` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at_utc` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_m11_configuration_audit_scope` (`workplace_id`, `created_at_utc`),
  KEY `idx_m11_configuration_audit_entity` (`entity_type`, `entity_id`, `created_at_utc`),
  KEY `idx_m11_configuration_audit_actor` (`actor_portal_user_id`, `created_at_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
