-- Doble de contrato relacional mínimo. Sin lógica de auditoría Portal3.
CREATE TABLE op_rh_v2_portal_worker_identity (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_usuario INT NOT NULL, id_personal INT NOT NULL,
 estado ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
 valido_desde_utc DATETIME(6) NOT NULL, valido_hasta_utc DATETIME(6),
 active_user_key INT AS (IF(estado='ACTIVE',id_usuario,NULL)) STORED UNIQUE,
 active_worker_key INT AS (IF(estado='ACTIVE',id_personal,NULL)) STORED UNIQUE,
 FOREIGN KEY(id_usuario) REFERENCES tb_usuarios(id), FOREIGN KEY(id_personal) REFERENCES op_rh_personal(id)
) ENGINE=InnoDB COLLATE utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_portal_worker_identity_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, identity_id BIGINT UNSIGNED NOT NULL,
 event_type VARCHAR(30) NOT NULL, created_at_utc DATETIME(6) NOT NULL,
 FOREIGN KEY(identity_id) REFERENCES op_rh_v2_portal_worker_identity(id)
) ENGINE=InnoDB COLLATE utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_portal_remote_attendance_authorizations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, identity_id BIGINT UNSIGNED NOT NULL,
 workplace_id INT NOT NULL, estado VARCHAR(20) NOT NULL, permission_key VARCHAR(100) NOT NULL,
 valido_desde_utc DATETIME(6) NOT NULL, valido_hasta_utc DATETIME(6),
 FOREIGN KEY(identity_id) REFERENCES op_rh_v2_portal_worker_identity(id),
 FOREIGN KEY(workplace_id) REFERENCES op_rh_localidades(id)
) ENGINE=InnoDB COLLATE utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_portal_remote_attendance_authorization_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, authorization_id BIGINT UNSIGNED NOT NULL,
 event_type VARCHAR(30) NOT NULL, created_at_utc DATETIME(6) NOT NULL,
 FOREIGN KEY(authorization_id) REFERENCES op_rh_v2_portal_remote_attendance_authorizations(id)
) ENGINE=InnoDB COLLATE utf8mb4_unicode_ci;
