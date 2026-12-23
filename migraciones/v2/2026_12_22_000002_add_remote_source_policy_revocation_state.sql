-- CHECADOR-REMOTE-19C proposal. This migration is NOT authorized for bd_admongas.
-- Additive only: makes an explicit future revocation an append-only version,
-- without adding a fourth source modality to REMOTE-SOURCE-P01/V1.0.
ALTER TABLE `op_rh_v2_attendance_source_policy_versions`
  ADD COLUMN `policy_state` ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE' AFTER `source_mode`,
  ADD CONSTRAINT `chk_source_policy_state` CHECK (`policy_state` IN ('ACTIVE','REVOKED'));
