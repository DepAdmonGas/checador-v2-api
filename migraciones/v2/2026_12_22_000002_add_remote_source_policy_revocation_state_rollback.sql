-- Proposal rollback only. It refuses to discard any policy history or an
-- explicit REVOKED event. It is not for bd_admongas without separate approval.
DELIMITER $$
CREATE PROCEDURE `guard_remote_source_policy_state_rollback`()
BEGIN
  IF EXISTS (SELECT 1 FROM `op_rh_v2_attendance_source_policy_versions`) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-19C: policy history exists; retain revocation state.';
  END IF;
END$$
DELIMITER ;
CALL `guard_remote_source_policy_state_rollback`() ;
DROP PROCEDURE `guard_remote_source_policy_state_rollback`;
ALTER TABLE `op_rh_v2_attendance_source_policy_versions`
  DROP CHECK `chk_source_policy_state`,
  DROP COLUMN `policy_state`;
