-- CHECADOR-CONFIG-02B reconciliation migration (owner approval required).
-- This records the currently required shape; it does not claim when/originally
-- how these nullable columns were installed. It never writes or backfills grants.
-- Run with the target schema selected as the current database.
-- Successful repeat is a no-op. Partial/incompatible shapes raise SQLSTATE 45000.

DROP PROCEDURE IF EXISTS checador_cfg02b_reconcile_grant_validity_20261215;
DELIMITER $$
CREATE PROCEDURE checador_cfg02b_reconcile_grant_validity_20261215()
BEGIN
  DECLARE v_table_count INT DEFAULT 0;
  DECLARE v_from_count INT DEFAULT 0;
  DECLARE v_until_count INT DEFAULT 0;
  DECLARE v_valid_count INT DEFAULT 0;

  IF DATABASE() IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the target schema before CONFIG-02B grant reconciliation.';
  END IF;

  SELECT COUNT(*) INTO v_table_count
    FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_permission_grants'
     AND TABLE_TYPE = 'BASE TABLE';
  IF v_table_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B grant reconciliation requires op_rh_v2_permission_grants.';
  END IF;

  SELECT COUNT(*) INTO v_from_count
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_permission_grants'
     AND COLUMN_NAME = 'valid_from_utc';
  SELECT COUNT(*) INTO v_until_count
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_permission_grants'
     AND COLUMN_NAME = 'valid_until_utc';

  IF v_from_count = 0 AND v_until_count = 0 THEN
    SET @checador_cfg02b_grant_ddl =
      'ALTER TABLE op_rh_v2_permission_grants ADD COLUMN valid_from_utc DATETIME(6) NULL, ADD COLUMN valid_until_utc DATETIME(6) NULL';
    PREPARE checador_cfg02b_grant_stmt FROM @checador_cfg02b_grant_ddl;
    EXECUTE checador_cfg02b_grant_stmt;
    DEALLOCATE PREPARE checador_cfg02b_grant_stmt;
  ELSEIF v_from_count = 1 AND v_until_count = 1 THEN
    SELECT COUNT(*) INTO v_valid_count
      FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'op_rh_v2_permission_grants'
       AND ((COLUMN_NAME = 'valid_from_utc'
             AND DATA_TYPE = 'datetime'
             AND COLUMN_TYPE = 'datetime(6)'
             AND DATETIME_PRECISION = 6
             AND IS_NULLABLE = 'YES'
             AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL')
         OR (COLUMN_NAME = 'valid_until_utc'
             AND DATA_TYPE = 'datetime'
             AND COLUMN_TYPE = 'datetime(6)'
             AND DATETIME_PRECISION = 6
             AND IS_NULLABLE = 'YES'
             AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL'));
    IF v_valid_count <> 2 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B grant validity columns exist with incompatible types or nullability.';
    END IF;
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B grant validity columns are partially installed; manual reconciliation is required.';
  END IF;

  SELECT COUNT(*) INTO v_valid_count
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_permission_grants'
     AND ((COLUMN_NAME = 'valid_from_utc'
           AND DATA_TYPE = 'datetime'
           AND COLUMN_TYPE = 'datetime(6)'
           AND DATETIME_PRECISION = 6
           AND IS_NULLABLE = 'YES'
           AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL')
       OR (COLUMN_NAME = 'valid_until_utc'
           AND DATA_TYPE = 'datetime'
           AND COLUMN_TYPE = 'datetime(6)'
           AND DATETIME_PRECISION = 6
           AND IS_NULLABLE = 'YES'
           AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL'));
  IF v_valid_count <> 2 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B grant validity reconciliation postcondition failed.';
  END IF;
END$$
CALL checador_cfg02b_reconcile_grant_validity_20261215()$$
DROP PROCEDURE checador_cfg02b_reconcile_grant_validity_20261215$$
DELIMITER ;
