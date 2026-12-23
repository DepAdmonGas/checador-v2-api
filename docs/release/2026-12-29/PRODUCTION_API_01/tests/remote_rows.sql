-- Doble de identidad y autorización. Todos los valores son ficticios.
INSERT INTO op_rh_v2_portal_worker_identity(id,id_usuario,id_personal,valido_desde_utc) VALUES(1,1,1,'2026-01-01');
INSERT INTO op_rh_v2_portal_remote_attendance_authorizations(identity_id,workplace_id,estado,permission_key,valido_desde_utc)
 VALUES(1,1,'ACTIVE','checador.asistencia.remota.administrar','2026-01-01');
INSERT INTO op_rh_v2_portal_capture_operations(operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc)
 VALUES('fixture',1,1,1,1,1,'CHALLENGE_REQUIRED',REPEAT('a',64),REPEAT('b',64),'2026-01-02','2026-01-03');
INSERT INTO op_rh_v2_portal_capture_challenges(operation_id,generation,idempotency_key_hash,request_fingerprint,otp_verifier_hmac,hmac_key_id,expires_at_utc,estado,disclosed_at_utc)
 VALUES(1,1,'synthetic','synthetic','synthetic','synthetic','2026-01-03','ACTIVE','2026-01-02');
INSERT INTO op_rh_v2_portal_capture_confirm_requests(operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc)
 VALUES(1,1,'synthetic','synthetic','FAILED',4,'2026-01-02');
INSERT INTO op_rh_v2_portal_capture_audit(operation_id,actor_usuario_id,event_type,before_json,after_json,created_at_utc)
 VALUES(1,1,'OPERATION_CREATED','{}','{}','2026-01-02');
INSERT INTO op_rh_v2_attendance_source_policy_versions(policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc)
 VALUES('fixture',1,1,1,'2026-01-01','MIXED',2,'fixture1','synthetic','2026-01-01');
INSERT INTO op_rh_v2_source_completeness_evaluations(source_completeness_ref,input_fingerprint,source_policy_id,id_jornada_programada,id_personal,workplace_id,fecha_jornada_local,window_from_utc,window_to_utc,source_completeness_status,time_window_attribution,applicable_sources_json,reason_codes_json,source_evidence_json,manifest_digest,evaluated_at_utc)
 VALUES('fixture','fixture',1,1,1,1,'2026-01-01','2026-01-01','2026-01-02','UNKNOWN','UNKNOWN','[]','[]','{}','fixture','2026-01-03');
