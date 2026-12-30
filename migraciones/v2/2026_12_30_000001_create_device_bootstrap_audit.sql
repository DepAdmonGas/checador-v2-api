CREATE TABLE op_rh_v2_device_bootstrap_audit (
  id_dispositivo INT NOT NULL,
  device_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  station_id INT NOT NULL,
  workplace_id INT NOT NULL,
  actor_user_id INT NOT NULL,
  sql_principal VARCHAR(288) NOT NULL,
  change_ref VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at_utc DATETIME NOT NULL,
  PRIMARY KEY (id_dispositivo),
  UNIQUE KEY uk_device_bootstrap_uuid (device_uuid),
  UNIQUE KEY uk_device_bootstrap_change (change_ref),
  CONSTRAINT fk_device_bootstrap_device FOREIGN KEY (id_dispositivo)
    REFERENCES op_rh_v2_dispositivos (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
