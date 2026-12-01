-- L11.3.2 REV2: PENDIENTE DE VALIDACION AISLADA Y AUTORIZACION OPERATIVA.
-- MariaDB DDL ejecuta commits implicitos; detener escritores y verificar respaldos.
-- No ejecutar en PREPROD ni produccion con esta preparacion sin validar.

CREATE TABLE op_rh_v2_temporary_access_biometric_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  alert_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempt_group_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_dispositivo INT NOT NULL,
  id_estacion INT NOT NULL,
  id_credencial INT NULL,
  failed_capture_count TINYINT UNSIGNED NOT NULL,
  elapsed_monotonic_ms INT UNSIGNED NOT NULL,
  payload_hmac BINARY(32) NOT NULL,
  payload_hmac_key_id VARCHAR(32) NOT NULL,
  status VARCHAR(24) NOT NULL,
  linked_request_uuid VARCHAR(64) NULL,
  received_at_utc DATETIME(6) NOT NULL,
  expires_at_utc DATETIME(6) NOT NULL,
  resolved_by_user_id INT NULL,
  resolved_at_utc DATETIME(6) NULL,
  terminal_reason VARCHAR(40) NULL,
  UNIQUE KEY uq_ta_alert_uuid_device (id_dispositivo, alert_uuid),
  UNIQUE KEY uq_ta_alert_attempt_group (id_dispositivo, attempt_group_uuid),
  UNIQUE KEY uq_ta_alert_request (linked_request_uuid),
  KEY ix_ta_alert_station_status (id_estacion, status, expires_at_utc),
  KEY ix_ta_alert_device_received (id_dispositivo, received_at_utc)
) ENGINE=InnoDB;

ALTER TABLE op_rh_v2_solicitudes_acceso_temporal
  ADD COLUMN request_origin VARCHAR(24) NOT NULL DEFAULT 'LEGACY_V1',
  ADD COLUMN pin_lookup_key_id VARCHAR(32) NULL,
  ADD COLUMN pin_lookup_hmac BINARY(32) NULL,
  ADD UNIQUE KEY uq_ta_device_pin_lookup
    (id_dispositivo, id_estacion, pin_lookup_key_id, pin_lookup_hmac);

CREATE TABLE op_rh_v2_temporary_access_pin_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_dispositivo INT NOT NULL,
  id_estacion INT NOT NULL,
  validation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_fingerprint_key_id VARCHAR(32) NOT NULL,
  request_fingerprint BINARY(32) NOT NULL,
  outcome VARCHAR(24) NOT NULL,
  received_at_utc DATETIME(6) NOT NULL,
  UNIQUE KEY uq_ta_pin_attempt (id_dispositivo, validation_uuid),
  KEY ix_ta_pin_attempt_window (id_dispositivo, id_estacion, received_at_utc, outcome)
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_temporary_access_pin_device_limit (
 id_dispositivo INT NOT NULL PRIMARY KEY,
 id_estacion INT NOT NULL,
 blocked_until_utc DATETIME(6) NULL,
 updated_at_utc DATETIME(6) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_temporary_access_device_rate_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_dispositivo INT NOT NULL,
  operation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind VARCHAR(24) NOT NULL,
  recorded_at_utc DATETIME(6) NOT NULL,
  UNIQUE KEY uq_rate_operation (id_dispositivo, kind, operation_uuid),
  KEY ix_rate_window (id_dispositivo, kind, recorded_at_utc)
) ENGINE=InnoDB;
