-- Sólo en la preproducción inventariada. Sin filas de negocio.
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_device_link_tokens`;
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_device_biometric_grants`;
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_device_operation_requests`;
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_admin_pin`;
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_admin_session`;
SHOW CREATE TABLE `bd_admongas_v2_preprod`.`op_rh_v2_admin_pin_limit`;
SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER,
       ACTION_STATEMENT,SQL_MODE,CHARACTER_SET_CLIENT,COLLATION_CONNECTION,DATABASE_COLLATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod' AND EVENT_OBJECT_TABLE IN (
  'op_rh_v2_admin_pin',
  'op_rh_v2_admin_pin_limit',
  'op_rh_v2_admin_session',
  'op_rh_v2_device_biometric_grants',
  'op_rh_v2_device_link_tokens',
  'op_rh_v2_device_operation_requests')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;
