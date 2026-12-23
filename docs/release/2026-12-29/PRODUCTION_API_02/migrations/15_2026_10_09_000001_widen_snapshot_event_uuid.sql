ALTER TABLE `op_rh_v2_read_snapshot_members`
  MODIFY COLUMN `event_uuid` VARCHAR(64)
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci
    NOT NULL;
