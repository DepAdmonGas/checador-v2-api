ALTER TABLE `op_rh_v2_solicitudes_acceso_temporal`
  ADD COLUMN `punch_binding_state`
    ENUM('LEGACY_REVIEW','PENDING','LINKED')
    NOT NULL DEFAULT 'LEGACY_REVIEW'
    AFTER `successful_validation_uuid`,
  ADD COLUMN `linked_punch_event_uuid`
    VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL
    AFTER `punch_binding_state`,
  ALGORITHM=INSTANT;
