-- Control adicional para el operador. El doble sintético no debe satisfacerlo.
SELECT 'Portal3 identity checks' AS blocker WHERE
 (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_portal_worker_identity'
    AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN (
      'chk_remote03_identity_validity','chk_remote03_identity_reason',
      'chk_remote03_identity_authorization_json','chk_remote03_identity_state')) <> 4
UNION ALL
SELECT 'Portal3 identity triggers' WHERE
 (SELECT COUNT(*) FROM information_schema.TRIGGERS
  WHERE TRIGGER_SCHEMA=DATABASE() AND (
    (EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity'
     AND TRIGGER_NAME=CONCAT('trg_remote03_identity_',LOWER(ACTION_TIMING),'_',LOWER(EVENT_MANIPULATION),
         IF(ACTION_TIMING='AFTER','_audit',''))
     AND (ACTION_TIMING='BEFORE' OR EVENT_MANIPULATION IN ('INSERT','UPDATE')))
    OR (EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity_audit'
     AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION IN ('UPDATE','DELETE')
     AND TRIGGER_NAME=CONCAT('trg_remote03_identity_audit_before_',LOWER(EVENT_MANIPULATION))))) <> 7;
