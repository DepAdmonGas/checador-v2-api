CREATE TABLE op_rh_v2_worker_workplace_coverage_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    coverage_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    supersedes_id BIGINT UNSIGNED NULL,
    id_personal INT NOT NULL,
    id_home_workplace INT NOT NULL,
    id_home_membership_version INT UNSIGNED NOT NULL,
    id_coverage_workplace INT NOT NULL,
    id_home_physical_station INT NULL,
    id_coverage_physical_station INT NULL,
    fecha_desde_local DATE NOT NULL,
    fecha_hasta_local_exclusiva DATE NOT NULL,
    timezone_iana VARCHAR(64) CHARACTER SET ascii NOT NULL,
    proposed_schedule_json JSON NOT NULL,
    status ENUM('REQUESTED','AUTHORIZED','REJECTED','CANCELLED') NOT NULL,
    requested_by_usuario_id INT NOT NULL,
    requested_at_utc DATETIME(6) NOT NULL,
    approved_by_usuario_id INT NULL,
    approved_at_utc DATETIME(6) NULL,
    transition_actor_usuario_id INT NOT NULL,
    transition_action ENUM('REQUEST','AUTHORIZE','REJECT','CANCEL','REVISE') NOT NULL,
    motivo_solicitud VARCHAR(500) NOT NULL,
    motivo_transicion VARCHAR(500) NULL,
    idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recorded_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_coverage_uuid_revision (coverage_uuid, revision_no),
    UNIQUE KEY uk_coverage_idempotency (idempotency_key_hash),
    KEY idx_coverage_worker_window (id_personal, status, fecha_desde_local, fecha_hasta_local_exclusiva),
    KEY idx_coverage_home_target (id_home_workplace, id_coverage_workplace, status),
    KEY idx_coverage_target_scope (id_coverage_workplace, status, fecha_desde_local, fecha_hasta_local_exclusiva),
    KEY idx_coverage_supersedes (supersedes_id),
    KEY idx_coverage_home_membership (id_home_membership_version),
    KEY idx_coverage_home_physical_station (id_home_physical_station),
    KEY idx_coverage_target_physical_station (id_coverage_physical_station),
    KEY idx_coverage_requested_by (requested_by_usuario_id),
    KEY idx_coverage_approved_by (approved_by_usuario_id),
    KEY idx_coverage_transition_actor (transition_actor_usuario_id),
    KEY idx_coverage_recorded (recorded_at_utc),
    CONSTRAINT chk_coverage_valid_range CHECK (fecha_hasta_local_exclusiva > fecha_desde_local),
    CONSTRAINT chk_coverage_distinct_workplaces CHECK (id_home_workplace <> id_coverage_workplace),
    CONSTRAINT fk_coverage_supersedes FOREIGN KEY (supersedes_id)
      REFERENCES op_rh_v2_worker_workplace_coverage_versions (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_worker FOREIGN KEY (id_personal)
      REFERENCES op_rh_personal (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_home_workplace FOREIGN KEY (id_home_workplace)
      REFERENCES op_rh_localidades (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_home_membership FOREIGN KEY (id_home_membership_version)
      REFERENCES op_rh_personal_localidad_version (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_target_workplace FOREIGN KEY (id_coverage_workplace)
      REFERENCES op_rh_localidades (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_home_station FOREIGN KEY (id_home_physical_station)
      REFERENCES tb_estaciones (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_target_station FOREIGN KEY (id_coverage_physical_station)
      REFERENCES tb_estaciones (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_request_actor FOREIGN KEY (requested_by_usuario_id)
      REFERENCES tb_usuarios (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_approve_actor FOREIGN KEY (approved_by_usuario_id)
      REFERENCES tb_usuarios (id) ON DELETE RESTRICT,
    CONSTRAINT fk_coverage_transition_actor FOREIGN KEY (transition_actor_usuario_id)
      REFERENCES tb_usuarios (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE op_rh_v2_turnos_asignaciones
    ADD COLUMN id_cobertura_version BIGINT UNSIGNED NULL,
    ADD KEY idx_shift_assignment_coverage (id_cobertura_version),
    ADD CONSTRAINT fk_shift_assignment_coverage FOREIGN KEY (id_cobertura_version)
      REFERENCES op_rh_v2_worker_workplace_coverage_versions (id) ON DELETE RESTRICT;

ALTER TABLE op_rh_v2_turnos_audit_log
    MODIFY COLUMN entity_type ENUM('TEMPLATE','ASSIGNMENT','WORKPLACE_COVERAGE') NOT NULL;
