-- CHECADOR-CONFIG-02B reconciliation of the existing Portal3 M11 audit contract.
-- Owner approval required. The API owns this audit table and its original DDL.
-- This records the current required JSON-validated shape; it is not evidence of
-- the original installation. No audit rows or grant rows are modified/backfilled.
-- Run with the target schema selected. A successful repeat is a no-op.
-- Partial/incompatible shapes raise SQLSTATE 45000.

DROP PROCEDURE IF EXISTS checador_cfg02b_reconcile_m11_audit_json_20261215;
DELIMITER $$
CREATE PROCEDURE checador_cfg02b_reconcile_m11_audit_json_20261215()
BEGIN
  DECLARE v_table_count INT DEFAULT 0;
  DECLARE v_column_count INT DEFAULT 0;
  DECLARE v_valid_column_count INT DEFAULT 0;
  DECLARE v_json_check_count INT DEFAULT 0;
  DECLARE v_exact_json_check_count INT DEFAULT 0;

  IF DATABASE() IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the target schema before CONFIG-02B M11 audit reconciliation.';
  END IF;

  SELECT COUNT(*) INTO v_table_count
    FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
     AND TABLE_TYPE = 'BASE TABLE';
  IF v_table_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B M11 audit reconciliation requires op_rh_v2_m11_configuration_audit.';
  END IF;

  SELECT COUNT(*) INTO v_column_count
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
     AND COLUMN_NAME = 'permission_change_json';

  IF v_column_count = 0 THEN
    SET @checador_cfg02b_audit_ddl =
      'ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json JSON NULL AFTER action';
    PREPARE checador_cfg02b_audit_stmt FROM @checador_cfg02b_audit_ddl;
    EXECUTE checador_cfg02b_audit_stmt;
    DEALLOCATE PREPARE checador_cfg02b_audit_stmt;
  ELSE
    SELECT COUNT(*) INTO v_valid_column_count
      FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
       AND COLUMN_NAME = 'permission_change_json'
       AND DATA_TYPE = 'longtext'
       AND COLUMN_TYPE = 'longtext'
       AND IS_NULLABLE = 'YES'
       AND CHARACTER_SET_NAME = 'utf8mb4'
       AND COLLATION_NAME = 'utf8mb4_bin'
       AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL';
    SELECT COUNT(*) INTO v_json_check_count
      FROM information_schema.TABLE_CONSTRAINTS tc
      JOIN information_schema.CHECK_CONSTRAINTS cc
        ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
       AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
     WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
       AND tc.TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
       AND tc.CONSTRAINT_TYPE = 'CHECK'
       AND REPLACE(LOWER(cc.CHECK_CLAUSE), '`', '')
           LIKE '%permission_change_json%';
    SELECT COUNT(*) INTO v_exact_json_check_count
      FROM information_schema.TABLE_CONSTRAINTS tc
      JOIN information_schema.CHECK_CONSTRAINTS cc
        ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
       AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
     WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
       AND tc.TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
       AND tc.CONSTRAINT_TYPE = 'CHECK'
       AND REPLACE(REPLACE(REPLACE(REPLACE(LOWER(cc.CHECK_CLAUSE), '`', ''), ' ', ''), '(', ''), ')', '')
           = 'json_validpermission_change_json';
    IF v_valid_column_count <> 1 OR v_json_check_count <> 1 OR v_exact_json_check_count <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B M11 audit JSON column is partially installed or incompatible.';
    END IF;
  END IF;

  SELECT COUNT(*) INTO v_valid_column_count
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
     AND COLUMN_NAME = 'permission_change_json'
     AND DATA_TYPE = 'longtext'
     AND COLUMN_TYPE = 'longtext'
     AND IS_NULLABLE = 'YES'
     AND CHARACTER_SET_NAME = 'utf8mb4'
     AND COLLATION_NAME = 'utf8mb4_bin'
     AND COALESCE(COLUMN_DEFAULT, 'NULL') = 'NULL';
  SELECT COUNT(*) INTO v_json_check_count
    FROM information_schema.TABLE_CONSTRAINTS tc
    JOIN information_schema.CHECK_CONSTRAINTS cc
      ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
     AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
   WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
     AND tc.TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
     AND tc.CONSTRAINT_TYPE = 'CHECK'
     AND REPLACE(LOWER(cc.CHECK_CLAUSE), '`', '')
         LIKE '%permission_change_json%';
  SELECT COUNT(*) INTO v_exact_json_check_count
    FROM information_schema.TABLE_CONSTRAINTS tc
    JOIN information_schema.CHECK_CONSTRAINTS cc
      ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
     AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
   WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
     AND tc.TABLE_NAME = 'op_rh_v2_m11_configuration_audit'
     AND tc.CONSTRAINT_TYPE = 'CHECK'
     AND REPLACE(REPLACE(REPLACE(REPLACE(LOWER(cc.CHECK_CLAUSE), '`', ''), ' ', ''), '(', ''), ')', '')
         = 'json_validpermission_change_json';
  IF v_valid_column_count <> 1 OR v_json_check_count <> 1 OR v_exact_json_check_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CONFIG-02B M11 audit JSON reconciliation postcondition failed.';
  END IF;
END$$
CALL checador_cfg02b_reconcile_m11_audit_json_20261215()$$
DROP PROCEDURE checador_cfg02b_reconcile_m11_audit_json_20261215$$
DELIMITER ;
