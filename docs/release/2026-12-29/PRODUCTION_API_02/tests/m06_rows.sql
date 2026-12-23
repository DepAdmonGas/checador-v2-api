-- Contenedor únicamente. Referencia denegada e inactiva para probar las FK de evidencia.
INSERT INTO op_rh_v2_permission_grants
(id,permission_key,principal_type,principal_id,granted,active,reason,source_task)
VALUES(1,'fixture.denied','USER',1,0,0,'fixture','fixture');
INSERT INTO op_rh_v2_m06_responsibility_versions
(id,id_localidad,version_numero,efectiva_desde_utc,creado_por_usuario_id,motivo,idempotency_key_hash,payload_sha256,creado_at_utc)
VALUES(1,1,1,'2026-01-01',1,'fixture','fixture','fixture','2026-01-01');
INSERT INTO op_rh_v2_m06_responsibility_rules(id,id_version,accion,modalidad)
VALUES(1,1,'CREATE','POSITION_AND_USER'),(2,1,'REVISE','USER'),(3,1,'APPROVE','POSITION');
INSERT INTO op_rh_v2_m06_responsibility_rule_positions VALUES(1,1);
INSERT INTO op_rh_v2_m06_responsibility_rule_users VALUES(1,1);
INSERT INTO op_rh_v2_m06_responsibility_publication_evidence
VALUES(1,1,1,1,1,'fixture.denied','USER',1,'{}','{}','fixture','fixture','2026-01-01');
INSERT INTO op_rh_v2_m06_authorization_evidence
VALUES(1,1,1,NULL,'CREATE','VACATION','USER',1,1,'fixture.denied',1,'ALLOW','{}','{}',NULL,'fixture','fixture','2026-01-01');
INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,fecha_inicio_local,fecha_fin_local)
VALUES('fixture',1,'VACATION','2026-01-01','2026-01-01');
INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id)
VALUES(1,1,'ACTIVE',1);
INSERT INTO op_rh_v2_m06_authorization_evidence_revisions VALUES(1,1,'RESULT');
