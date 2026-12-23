SELECT DATABASE(),@@hostname,@@server_id,CURRENT_USER(),VERSION(),@@collation_database;

SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_KEY
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE()
  AND TABLE_NAME='op_rh_v2_m06_responsibility_rules'
  AND COLUMN_NAME IN ('id','id_rule')
ORDER BY COLUMN_NAME;

SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER,
       DEFINER,SQL_MODE,CHARACTER_SET_CLIENT,COLLATION_CONNECTION,DATABASE_COLLATION,
       SHA2(ACTION_STATEMENT,256) AS action_statement_sha256
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN (
  'trg_m06_resp_position_update_draft',
  'trg_m06_resp_user_delete_draft',
  'trg_m06_resp_user_update_draft')
ORDER BY TRIGGER_NAME;

SHOW CREATE TRIGGER trg_m06_resp_position_update_draft;
SHOW CREATE TRIGGER trg_m06_resp_user_delete_draft;
SHOW CREATE TRIGGER trg_m06_resp_user_update_draft;
