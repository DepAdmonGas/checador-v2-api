-- Contenedor exclusivamente. Segundo ámbito sintético para una versión publicada.
INSERT INTO op_rh_v2_m06_responsibility_workplace_control
(id_localidad, ultima_version_numero, creado_at_utc, actualizado_at_utc)
VALUES (2,0,'2026-01-01','2026-01-01');

INSERT INTO op_rh_v2_m06_responsibility_versions
(id,id_localidad,version_numero,efectiva_desde_utc,creado_por_usuario_id,motivo,idempotency_key_hash,payload_sha256,creado_at_utc)
VALUES (2,2,1,'2026-01-01',1,'fixture','fixture_publish','fixture_publish','2026-01-01');

INSERT INTO op_rh_v2_m06_responsibility_rules (id,id_version,accion,modalidad)
VALUES (4,2,'CREATE','POSITION_AND_USER'),(5,2,'REVISE','USER'),(6,2,'APPROVE','USER'),
       (7,2,'REJECT','USER'),(8,2,'REVOKE','USER');
INSERT INTO op_rh_v2_m06_responsibility_rule_positions VALUES (4,1);
INSERT INTO op_rh_v2_m06_responsibility_rule_users VALUES (4,1),(5,1),(6,1),(7,1),(8,1);

INSERT INTO op_rh_v2_permission_grants
(id,permission_key,principal_type,principal_id,granted,active,reason,source_task)
VALUES (2,'checador.incidencias.configurar','USER',1,1,1,'fixture','fixture');
INSERT INTO op_rh_v2_m06_responsibility_publication_evidence
VALUES (2,2,1,1,2,'checador.incidencias.configurar','USER',1,'{}','{}',
        'fixture_publish','fixture_publish','2026-01-02');

UPDATE op_rh_v2_m06_responsibility_versions
SET estado='PUBLISHED', publicado_por_usuario_id=1, publicado_at_utc='2026-01-02' WHERE id=2;
UPDATE op_rh_v2_m06_responsibility_workplace_control
SET ultima_version_numero=1, ultima_version_id=2 WHERE id_localidad=2;
