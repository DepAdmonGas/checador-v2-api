-- Only safe before the first committed bootstrap. The FK prevents dropping the
-- device while evidence exists. This rollback intentionally refuses populated audit.
DELIMITER //
BEGIN NOT ATOMIC
  IF EXISTS (SELECT 1 FROM op_rh_v2_device_bootstrap_audit) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEVICE_BOOTSTRAP_AUDIT_NOT_EMPTY';
  END IF;
  DROP TABLE op_rh_v2_device_bootstrap_audit;
END//
DELIMITER ;
