-- M06 runtime schema-gate support for MariaDB 10.11.16+ metadata visibility.
-- Apply once as the schema administrator after all 21 M06 triggers exist.
-- The routine exposes only a count of a fixed trigger-name allowlist. It has no
-- parameters, dynamic SQL, data-table reads, or mutation statements.
-- The creating account becomes the implicit DEFINER and must have visibility of M06
-- trigger metadata. The runtime receives EXECUTE on this routine only.

USE `bd_admongas_v2_preprod`;

DELIMITER //
CREATE FUNCTION `m06_required_trigger_count`()
RETURNS SMALLINT UNSIGNED
READS SQL DATA
SQL SECURITY DEFINER
COMMENT 'Returns only the number of required M06 integrity triggers visible to its trusted definer.'
BEGIN
  DECLARE required_trigger_count SMALLINT UNSIGNED DEFAULT 0;
  SELECT COUNT(DISTINCT TRIGGER_NAME) INTO required_trigger_count
  FROM INFORMATION_SCHEMA.TRIGGERS
  WHERE TRIGGER_SCHEMA=DATABASE()
    AND TRIGGER_NAME IN (
      'trg_m06_resp_version_insert_sequence',
      'trg_m06_resp_control_insert_initial',
      'trg_m06_resp_control_update_successor',
      'trg_m06_resp_control_no_delete',
      'trg_m06_resp_version_publish_only',
      'trg_m06_resp_version_no_delete',
      'trg_m06_resp_rule_insert_draft',
      'trg_m06_resp_rule_update_draft',
      'trg_m06_resp_rule_delete_draft',
      'trg_m06_resp_position_insert_draft',
      'trg_m06_resp_position_update_draft',
      'trg_m06_resp_position_delete_draft',
      'trg_m06_resp_user_insert_draft',
      'trg_m06_resp_user_update_draft',
      'trg_m06_resp_user_delete_draft',
      'trg_m06_resp_publication_no_update',
      'trg_m06_resp_publication_no_delete',
      'trg_m06_auth_evidence_no_update',
      'trg_m06_auth_evidence_no_delete',
      'trg_m06_auth_link_no_update',
      'trg_m06_auth_link_no_delete'
    );
  RETURN required_trigger_count;
END//
DELIMITER ;

GRANT EXECUTE ON FUNCTION `bd_admongas_v2_preprod`.`m06_required_trigger_count`
  TO 'checador_motor_preprod'@'localhost';
