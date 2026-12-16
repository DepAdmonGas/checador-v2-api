-- AUTH-02B: additive shared M06 responsibility persistence.
-- Owner: checador-v2-api schema repository. Apply once after base M06, M11,
-- permission-grant, locality, position and user migrations. InnoDB required.
-- No grants, user, locality, configuration or historical data are seeded.
-- Never backfill old incidence revisions. Nullable provenance fields preserve them.
-- Locality snapshots use [effective_from_utc, effective_until_utc), capped by the next version.
-- A successor with general rules only is the explicit transition to general behavior.

CREATE TABLE op_rh_v2_m06_responsibility_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_localidad INT(11) NOT NULL,
  version_numero INT(10) UNSIGNED NOT NULL,
  id_version_anterior BIGINT UNSIGNED NULL,
  efectiva_desde_utc DATETIME(6) NOT NULL,
  efectiva_hasta_utc DATETIME(6) NULL,
  creado_por_usuario_id INT(11) NOT NULL,
  publicado_por_usuario_id INT(11) NULL,
  motivo VARCHAR(500) NOT NULL,
  idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  estado ENUM('DRAFT','PUBLISHED') NOT NULL DEFAULT 'DRAFT',
  creado_at_utc DATETIME(6) NOT NULL,
  publicado_at_utc DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_m06_resp_locality_version (id_localidad, version_numero),
  UNIQUE KEY uk_m06_resp_locality_id (id_localidad, id),
  UNIQUE KEY uk_m06_resp_idempotency (id_localidad, creado_por_usuario_id, idempotency_key_hash),
  UNIQUE KEY uk_m06_resp_locality_effective (id_localidad, efectiva_desde_utc),
  KEY idx_m06_resp_predecessor (id_version_anterior),
  KEY idx_m06_resp_effective (id_localidad, estado, efectiva_desde_utc),
  CONSTRAINT fk_m06_resp_version_localidad FOREIGN KEY (id_localidad)
    REFERENCES op_rh_localidades(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_version_actor FOREIGN KEY (creado_por_usuario_id)
    REFERENCES tb_usuarios(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_version_publisher FOREIGN KEY (publicado_por_usuario_id)
    REFERENCES tb_usuarios(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_version_predecessor FOREIGN KEY (id_version_anterior)
    REFERENCES op_rh_v2_m06_responsibility_versions(id) ON DELETE RESTRICT,
  CONSTRAINT chk_m06_resp_version_reason CHECK (CHAR_LENGTH(TRIM(motivo)) > 0),
  CONSTRAINT chk_m06_resp_version_interval CHECK (efectiva_hasta_utc IS NULL OR efectiva_hasta_utc > efectiva_desde_utc),
  CONSTRAINT chk_m06_resp_version_published CHECK (
    (estado='DRAFT' AND publicado_por_usuario_id IS NULL AND publicado_at_utc IS NULL)
    OR (estado='PUBLISHED' AND publicado_por_usuario_id IS NOT NULL AND publicado_at_utc IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_responsibility_workplace_control (
  id_localidad INT(11) NOT NULL,
  ultima_version_numero INT(10) UNSIGNED NOT NULL DEFAULT 0,
  ultima_version_id BIGINT UNSIGNED NULL,
  creado_at_utc DATETIME(6) NOT NULL,
  actualizado_at_utc DATETIME(6) NOT NULL,
  PRIMARY KEY (id_localidad),
  UNIQUE KEY uk_m06_resp_control_version (id_localidad, ultima_version_id),
  CONSTRAINT fk_m06_resp_control_localidad FOREIGN KEY (id_localidad)
    REFERENCES op_rh_localidades(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_control_latest FOREIGN KEY (id_localidad, ultima_version_id)
    REFERENCES op_rh_v2_m06_responsibility_versions(id_localidad, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_responsibility_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_version BIGINT UNSIGNED NOT NULL,
  accion ENUM('CREATE','REVISE','APPROVE','REJECT','REVOKE') NOT NULL,
  tipo_incidencia VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '*',
  modalidad ENUM('POSITION','USER','POSITION_AND_USER') NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_m06_resp_rule_version_action_type (id_version, accion, tipo_incidencia),
  UNIQUE KEY uk_m06_resp_rule_version_id (id_version, id),
  KEY idx_m06_resp_rule_lookup (id_version, accion, tipo_incidencia),
  CONSTRAINT fk_m06_resp_rule_version FOREIGN KEY (id_version)
    REFERENCES op_rh_v2_m06_responsibility_versions(id) ON DELETE RESTRICT,
  CONSTRAINT chk_m06_resp_rule_type CHECK (
    tipo_incidencia='*' OR tipo_incidencia IN
      ('VACATION','PERMISSION','DISABILITY','AUTHORIZED_LATENESS',
       'AUTHORIZED_EARLY_DEPARTURE','OFFICIAL_MISSION')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_responsibility_rule_positions (
  id_rule BIGINT UNSIGNED NOT NULL,
  id_puesto INT(11) NOT NULL,
  PRIMARY KEY (id_rule, id_puesto),
  CONSTRAINT fk_m06_resp_position_rule FOREIGN KEY (id_rule)
    REFERENCES op_rh_v2_m06_responsibility_rules(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_position_catalog FOREIGN KEY (id_puesto)
    REFERENCES op_rh_puestos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_responsibility_rule_users (
  id_rule BIGINT UNSIGNED NOT NULL,
  id_usuario INT(11) NOT NULL,
  PRIMARY KEY (id_rule, id_usuario),
  CONSTRAINT fk_m06_resp_user_rule FOREIGN KEY (id_rule)
    REFERENCES op_rh_v2_m06_responsibility_rules(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_user_account FOREIGN KEY (id_usuario)
    REFERENCES tb_usuarios(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_responsibility_publication_evidence (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_version BIGINT UNSIGNED NOT NULL,
  id_actor_usuario INT(11) NOT NULL,
  id_puesto_actor INT(11) NOT NULL,
  id_permission_grant BIGINT UNSIGNED NOT NULL,
  permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  permission_principal_type ENUM('POSITION','USER') NOT NULL,
  permission_principal_id INT(10) UNSIGNED NOT NULL,
  permission_grant_snapshot_json JSON NOT NULL,
  alcance_snapshot_json JSON NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  publicado_at_utc DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_m06_resp_publication_version (id_version),
  CONSTRAINT fk_m06_resp_publication_version FOREIGN KEY (id_version)
    REFERENCES op_rh_v2_m06_responsibility_versions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_publication_actor FOREIGN KEY (id_actor_usuario)
    REFERENCES tb_usuarios(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_publication_position FOREIGN KEY (id_puesto_actor)
    REFERENCES op_rh_puestos(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_resp_publication_grant FOREIGN KEY (id_permission_grant)
    REFERENCES op_rh_v2_permission_grants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_m06_resp_publication_json CHECK
    (JSON_VALID(permission_grant_snapshot_json) AND JSON_VALID(alcance_snapshot_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_authorization_evidence (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_localidad INT(11) NOT NULL,
  id_version_responsabilidad BIGINT UNSIGNED NOT NULL,
  id_politica_m11 BIGINT UNSIGNED NULL,
  accion ENUM('CREATE','REVISE','APPROVE','REJECT','REVOKE') NOT NULL,
  tipo_incidencia VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  modalidad ENUM('POSITION','USER','POSITION_AND_USER','DIRECT') NOT NULL,
  actor_usuario_id INT(11) NOT NULL,
  puesto_actor_id INT(11) NOT NULL,
  permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  permission_grant_id BIGINT UNSIGNED NOT NULL,
  permission_decision ENUM('ALLOW') NOT NULL,
  permission_grant_snapshot_json JSON NOT NULL,
  alcance_snapshot_json JSON NOT NULL,
  nota_autorizacion TEXT NULL,
  idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at_utc DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_m06_auth_evidence_idempotency (id_localidad, idempotency_key_hash),
  KEY idx_m06_auth_evidence_version (id_version_responsabilidad),
  KEY idx_m06_auth_evidence_policy (id_politica_m11),
  KEY idx_m06_auth_evidence_actor (actor_usuario_id, created_at_utc),
  CONSTRAINT fk_m06_auth_evidence_localidad FOREIGN KEY (id_localidad)
    REFERENCES op_rh_localidades(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_evidence_version FOREIGN KEY (id_version_responsabilidad)
    REFERENCES op_rh_v2_m06_responsibility_versions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_evidence_policy FOREIGN KEY (id_politica_m11)
    REFERENCES op_rh_v2_attendance_policy_versions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_evidence_actor FOREIGN KEY (actor_usuario_id)
    REFERENCES tb_usuarios(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_evidence_position FOREIGN KEY (puesto_actor_id)
    REFERENCES op_rh_puestos(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_evidence_grant FOREIGN KEY (permission_grant_id)
    REFERENCES op_rh_v2_permission_grants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_m06_auth_evidence_json CHECK
    (JSON_VALID(permission_grant_snapshot_json) AND JSON_VALID(alcance_snapshot_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE op_rh_v2_m06_authorization_evidence_revisions (
  id_evidence BIGINT UNSIGNED NOT NULL,
  id_incidencia_revision BIGINT UNSIGNED NOT NULL,
  relacion ENUM('REQUEST','RESULT') NOT NULL,
  PRIMARY KEY (id_evidence, relacion),
  UNIQUE KEY uk_m06_auth_evidence_revision (id_evidence, id_incidencia_revision, relacion),
  KEY idx_m06_auth_revision (id_incidencia_revision),
  CONSTRAINT fk_m06_auth_link_evidence FOREIGN KEY (id_evidence)
    REFERENCES op_rh_v2_m06_authorization_evidence(id) ON DELETE RESTRICT,
  CONSTRAINT fk_m06_auth_link_revision FOREIGN KEY (id_incidencia_revision)
    REFERENCES op_rh_v2_incidencias_revisiones(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE op_rh_v2_incidencias_revisiones
  ADD COLUMN id_m06_responsibility_version BIGINT UNSIGNED NULL,
  ADD COLUMN modalidad_autorizacion_m06 ENUM('POSITION','USER','POSITION_AND_USER','DIRECT') NULL,
  ADD COLUMN id_m06_authorization_evidence BIGINT UNSIGNED NULL,
  ADD KEY idx_m06_revision_responsibility_version (id_m06_responsibility_version),
  ADD KEY idx_m06_revision_authorization_evidence (id_m06_authorization_evidence),
  ADD CONSTRAINT fk_m06_revision_responsibility_version FOREIGN KEY (id_m06_responsibility_version)
    REFERENCES op_rh_v2_m06_responsibility_versions(id) ON DELETE RESTRICT,
  ADD CONSTRAINT fk_m06_revision_authorization_evidence FOREIGN KEY (id_m06_authorization_evidence)
    REFERENCES op_rh_v2_m06_authorization_evidence(id) ON DELETE RESTRICT;

DELIMITER $$
CREATE TRIGGER trg_m06_resp_version_insert_sequence
BEFORE INSERT ON op_rh_v2_m06_responsibility_versions
FOR EACH ROW
BEGIN
  DECLARE v_count INT DEFAULT 0;
  DECLARE v_number INT UNSIGNED DEFAULT 0;
  DECLARE v_last_id BIGINT UNSIGNED DEFAULT NULL;
  DECLARE v_last_start DATETIME(6) DEFAULT NULL;
  DECLARE v_last_end DATETIME(6) DEFAULT NULL;
  SELECT COUNT(*), COALESCE(MAX(ultima_version_numero),0), MAX(ultima_version_id)
    INTO v_count, v_number, v_last_id
    FROM op_rh_v2_m06_responsibility_workplace_control
    WHERE id_localidad=NEW.id_localidad;
  IF v_count <> 1 OR NEW.version_numero <> v_number + 1
    OR NOT (NEW.id_version_anterior <=> v_last_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 version must follow the locked locality control row';
  END IF;
  IF v_last_id IS NOT NULL THEN
    SELECT efectiva_desde_utc, efectiva_hasta_utc INTO v_last_start, v_last_end
      FROM op_rh_v2_m06_responsibility_versions
      WHERE id=v_last_id AND estado='PUBLISHED';
    IF v_last_start IS NULL OR NEW.efectiva_desde_utc <= v_last_start
      OR (v_last_end IS NOT NULL AND NEW.efectiva_desde_utc < v_last_end) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 version effective dates overlap the published predecessor';
    END IF;
  END IF;
END$$

CREATE TRIGGER trg_m06_resp_control_insert_initial
BEFORE INSERT ON op_rh_v2_m06_responsibility_workplace_control
FOR EACH ROW
BEGIN
  IF NEW.ultima_version_numero <> 0 OR NEW.ultima_version_id IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 locality control must begin empty';
  END IF;
END$$

CREATE TRIGGER trg_m06_resp_control_update_successor
BEFORE UPDATE ON op_rh_v2_m06_responsibility_workplace_control
FOR EACH ROW
BEGIN
  DECLARE v_count INT DEFAULT 0;
  IF NEW.id_localidad <> OLD.id_localidad
    OR NEW.ultima_version_numero <> OLD.ultima_version_numero + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 locality control only advances one published version';
  END IF;
  SELECT COUNT(*) INTO v_count
    FROM op_rh_v2_m06_responsibility_versions
    WHERE id=NEW.ultima_version_id
      AND id_localidad=NEW.id_localidad
      AND version_numero=NEW.ultima_version_numero
      AND estado='PUBLISHED';
  IF v_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 locality control must point to its published successor';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_control_no_delete
BEFORE DELETE ON op_rh_v2_m06_responsibility_workplace_control
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 locality control lock row cannot be deleted'; END$$

CREATE TRIGGER trg_m06_resp_version_publish_only
BEFORE UPDATE ON op_rh_v2_m06_responsibility_versions
FOR EACH ROW
BEGIN
  DECLARE v_general_count INT DEFAULT 0;
  DECLARE v_invalid_count INT DEFAULT 0;
  DECLARE v_publication_count INT DEFAULT 0;
  IF OLD.estado <> 'DRAFT' OR NEW.estado <> 'PUBLISHED'
    OR NOT (OLD.id <=> NEW.id)
    OR NOT (OLD.id_localidad <=> NEW.id_localidad)
    OR NOT (OLD.version_numero <=> NEW.version_numero)
    OR NOT (OLD.id_version_anterior <=> NEW.id_version_anterior)
    OR NOT (OLD.efectiva_desde_utc <=> NEW.efectiva_desde_utc)
    OR NOT (OLD.efectiva_hasta_utc <=> NEW.efectiva_hasta_utc)
    OR NOT (OLD.creado_por_usuario_id <=> NEW.creado_por_usuario_id)
    OR NOT (OLD.creado_por_usuario_id <=> NEW.publicado_por_usuario_id)
    OR NOT (OLD.motivo <=> NEW.motivo)
    OR NOT (OLD.idempotency_key_hash <=> NEW.idempotency_key_hash)
    OR NOT (OLD.payload_sha256 <=> NEW.payload_sha256)
    OR NOT (OLD.creado_at_utc <=> NEW.creado_at_utc)
    OR NEW.publicado_at_utc IS NULL OR NEW.publicado_at_utc < NEW.creado_at_utc THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 version is immutable; only complete draft publication is allowed';
  END IF;
  SELECT COUNT(*) INTO v_general_count FROM op_rh_v2_m06_responsibility_rules
    WHERE id_version=OLD.id AND tipo_incidencia='*';
  IF v_general_count <> 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 publication requires all five general rules';
  END IF;
  SELECT COUNT(*) INTO v_invalid_count
    FROM op_rh_v2_m06_responsibility_rules r
    WHERE r.id_version=OLD.id AND (
      (r.modalidad='POSITION' AND (
        NOT EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_positions p WHERE p.id_rule=r.id)
        OR EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_users u WHERE u.id_rule=r.id)
      ))
      OR (r.modalidad='USER' AND (
        NOT EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_users u WHERE u.id_rule=r.id)
        OR EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_positions p WHERE p.id_rule=r.id)
      ))
      OR (r.modalidad='POSITION_AND_USER' AND (
        NOT EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_positions p WHERE p.id_rule=r.id)
        OR NOT EXISTS (SELECT 1 FROM op_rh_v2_m06_responsibility_rule_users u WHERE u.id_rule=r.id)
      ))
    );
  IF v_invalid_count <> 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 publication contains incomplete selections';
  END IF;
  SELECT COUNT(*) INTO v_publication_count
    FROM op_rh_v2_m06_responsibility_publication_evidence e
    JOIN op_rh_v2_permission_grants g ON g.id=e.id_permission_grant
    WHERE e.id_version=OLD.id
      AND e.id_actor_usuario=NEW.publicado_por_usuario_id
      AND e.payload_sha256=NEW.payload_sha256
      AND e.idempotency_key_hash=NEW.idempotency_key_hash
      AND e.permission_key='checador.incidencias.configurar'
      AND g.permission_key=e.permission_key AND g.active=1 AND g.granted=1
      AND g.principal_type=e.permission_principal_type
      AND g.principal_id=e.permission_principal_id
      AND ((e.permission_principal_type='USER' AND e.permission_principal_id=e.id_actor_usuario)
        OR (e.permission_principal_type='POSITION' AND e.permission_principal_id=e.id_puesto_actor));
  IF v_publication_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 publication evidence is required';
  END IF;
END$$

CREATE TRIGGER trg_m06_resp_version_no_delete
BEFORE DELETE ON op_rh_v2_m06_responsibility_versions
FOR EACH ROW
BEGIN
  IF OLD.estado='PUBLISHED' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published M06 responsibility versions cannot be deleted';
  END IF;
END$$

CREATE TRIGGER trg_m06_resp_rule_insert_draft
BEFORE INSERT ON op_rh_v2_m06_responsibility_rules
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16);
  SELECT estado INTO v_state FROM op_rh_v2_m06_responsibility_versions WHERE id=NEW.id_version;
  IF v_state <> 'DRAFT' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 rules may only be added to drafts'; END IF;
END$$
CREATE TRIGGER trg_m06_resp_rule_update_draft
BEFORE UPDATE ON op_rh_v2_m06_responsibility_rules
FOR EACH ROW
BEGIN
  DECLARE v_count INT DEFAULT 0;
  SELECT COUNT(*) INTO v_count FROM op_rh_v2_m06_responsibility_versions
    WHERE id IN (OLD.id_version,NEW.id_version) AND estado='DRAFT';
  IF v_count <> IF(OLD.id_version=NEW.id_version,1,2) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 rules of published versions cannot be changed';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_rule_delete_draft
BEFORE DELETE ON op_rh_v2_m06_responsibility_rules
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16);
  SELECT estado INTO v_state FROM op_rh_v2_m06_responsibility_versions WHERE id=OLD.id_version;
  IF v_state <> 'DRAFT' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 rules of published versions cannot be deleted'; END IF;
END$$

CREATE TRIGGER trg_m06_resp_position_insert_draft
BEFORE INSERT ON op_rh_v2_m06_responsibility_rule_positions
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16); DECLARE v_mode VARCHAR(32);
  SELECT v.estado,r.modalidad INTO v_state,v_mode FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version WHERE r.id=NEW.id_rule;
  IF v_state <> 'DRAFT' OR v_mode NOT IN ('POSITION','POSITION_AND_USER') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 position selection is incompatible or published';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_position_update_draft
BEFORE UPDATE ON op_rh_v2_m06_responsibility_rule_positions
FOR EACH ROW
BEGIN
  DECLARE v_count INT DEFAULT 0;
  SELECT COUNT(*) INTO v_count FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version
    WHERE r.id_rule IN (OLD.id_rule,NEW.id_rule) AND v.estado='DRAFT';
  IF v_count <> IF(OLD.id_rule=NEW.id_rule,1,2) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 published position selections cannot be updated';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_position_delete_draft
BEFORE DELETE ON op_rh_v2_m06_responsibility_rule_positions
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16);
  SELECT v.estado INTO v_state FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version WHERE r.id=OLD.id_rule;
  IF v_state <> 'DRAFT' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 published position selections cannot be deleted'; END IF;
END$$

CREATE TRIGGER trg_m06_resp_user_insert_draft
BEFORE INSERT ON op_rh_v2_m06_responsibility_rule_users
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16); DECLARE v_mode VARCHAR(32);
  SELECT v.estado,r.modalidad INTO v_state,v_mode FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version WHERE r.id=NEW.id_rule;
  IF v_state <> 'DRAFT' OR v_mode NOT IN ('USER','POSITION_AND_USER') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 user selection is incompatible or published';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_user_update_draft
BEFORE UPDATE ON op_rh_v2_m06_responsibility_rule_users
FOR EACH ROW
BEGIN
  DECLARE v_count INT DEFAULT 0;
  SELECT COUNT(*) INTO v_count FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version
    WHERE r.id_rule IN (OLD.id_rule,NEW.id_rule) AND v.estado='DRAFT';
  IF v_count <> IF(OLD.id_rule=NEW.id_rule,1,2) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 published user selections cannot be updated';
  END IF;
END$$
CREATE TRIGGER trg_m06_resp_user_delete_draft
BEFORE DELETE ON op_rh_v2_m06_responsibility_rule_users
FOR EACH ROW
BEGIN
  DECLARE v_state VARCHAR(16);
  SELECT v.estado INTO v_state FROM op_rh_v2_m06_responsibility_rules r
    JOIN op_rh_v2_m06_responsibility_versions v ON v.id=r.id_version WHERE r.id_rule=OLD.id_rule;
  IF v_state <> 'DRAFT' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 published user selections cannot be deleted'; END IF;
END$$

CREATE TRIGGER trg_m06_resp_publication_no_update
BEFORE UPDATE ON op_rh_v2_m06_responsibility_publication_evidence
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 publication evidence is immutable'; END$$
CREATE TRIGGER trg_m06_resp_publication_no_delete
BEFORE DELETE ON op_rh_v2_m06_responsibility_publication_evidence
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 publication evidence is immutable'; END$$
CREATE TRIGGER trg_m06_auth_evidence_no_update
BEFORE UPDATE ON op_rh_v2_m06_authorization_evidence
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 authorization evidence is immutable'; END$$
CREATE TRIGGER trg_m06_auth_evidence_no_delete
BEFORE DELETE ON op_rh_v2_m06_authorization_evidence
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 authorization evidence is immutable'; END$$
CREATE TRIGGER trg_m06_auth_link_no_update
BEFORE UPDATE ON op_rh_v2_m06_authorization_evidence_revisions
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 evidence links are immutable'; END$$
CREATE TRIGGER trg_m06_auth_link_no_delete
BEFORE DELETE ON op_rh_v2_m06_authorization_evidence_revisions
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 evidence links are immutable'; END$$
DELIMITER ;
