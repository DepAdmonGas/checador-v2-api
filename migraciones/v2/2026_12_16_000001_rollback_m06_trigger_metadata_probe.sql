-- Scoped rollback for 2026_12_16_000001_create_m06_trigger_metadata_probe.sql.
-- Run as the schema administrator; does not alter M06 tables or triggers.

REVOKE EXECUTE ON FUNCTION `bd_admongas_v2_preprod`.`m06_required_trigger_count`
  FROM 'checador_motor_preprod'@'localhost';
DROP FUNCTION `bd_admongas_v2_preprod`.`m06_required_trigger_count`;
