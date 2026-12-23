CREATE TABLE `op_rh_v2_admin_pin` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `authorization_uuid` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `device_id` int(11) NOT NULL,
  `credential_id` int(11) NOT NULL,
  `station_id` int(11) NOT NULL,
  `locality_id` int(11) NOT NULL,
  `actor_user_id` int(11) NOT NULL,
  `pin_hash` varchar(255) NOT NULL,
  `state` varchar(16) NOT NULL,
  `failed_attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `issued_at_utc` datetime(6) NOT NULL,
  `expires_at_utc` datetime(6) NOT NULL,
  `consumed_at_utc` datetime(6) DEFAULT NULL,
  `revoked_at_utc` datetime(6) DEFAULT NULL,
  `pending_device_id` int(11) GENERATED ALWAYS AS (if(`state` = 'PENDING',`device_id`,NULL)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_pin_uuid` (`authorization_uuid`),
  UNIQUE KEY `uk_admin_pin_pending` (`pending_device_id`),
  KEY `idx_admin_pin_scope` (`device_id`,`station_id`,`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_admin_pin_limit` (
  `device_id` int(11) NOT NULL,
  `window_started_at_utc` datetime(6) NOT NULL,
  `failed_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `blocked_until_utc` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_admin_session` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `session_uuid` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `pin_id` bigint(20) unsigned NOT NULL,
  `device_id` int(11) NOT NULL,
  `credential_id` int(11) NOT NULL,
  `station_id` int(11) NOT NULL,
  `locality_id` int(11) NOT NULL,
  `actor_user_id` int(11) NOT NULL,
  `session_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `state` varchar(16) NOT NULL,
  `created_at_utc` datetime(6) NOT NULL,
  `expires_at_utc` datetime(6) NOT NULL,
  `last_activity_at_utc` datetime(6) NOT NULL,
  `ended_at_utc` datetime(6) DEFAULT NULL,
  `active_device_id` int(11) GENERATED ALWAYS AS (if(`state` = 'ACTIVE',`device_id`,NULL)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_session_uuid` (`session_uuid`),
  UNIQUE KEY `uk_admin_session_hash` (`session_hash`),
  UNIQUE KEY `uk_admin_session_pin` (`pin_id`),
  UNIQUE KEY `uk_admin_session_device` (`active_device_id`),
  CONSTRAINT `fk_admin_session_pin` FOREIGN KEY (`pin_id`) REFERENCES `op_rh_v2_admin_pin` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
