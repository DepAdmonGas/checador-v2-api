# Contrato SQL para el ensayo conjunto

El paquete API requiere cinco tablas propietarias: la tabla de adscripción histórica más identidad/auditoría y autorización/auditoría. Portal3 las instala antes de BASE (adscripción) o entre BASE y REMOTE (identidad y autorizaciones), de acuerdo con las guardas explícitas del instalador. Los preflight comprueban la interfaz y una parte de la estructura. El equipo propietario coteja las definiciones completas con sus propias migraciones.

| Tabla | Columnas de la interfaz API | Claves y dependencias |
|---|---|---|
| `op_rh_personal_localidad_version` | `id INT UNSIGNED`, `worker_id INT`, `workplace_id INT`, `valid_from_utc DATETIME(6)`, `recorded_at_utc DATETIME(6)`, los tres últimos no anulables, `valid_to_utc DATETIME(6) NULL`, `recorded_by INT NULL`, `reason VARCHAR(500) NULL`, `supersedes_id INT UNSIGNED NULL` | PK `id` autoincremental. Índices `(worker_id,workplace_id,valid_from_utc,valid_to_utc)`, `(worker_id,recorded_at_utc)` y `(workplace_id)`. Únicos `(worker_id,id)` y `(worker_id,supersedes_id)`. FK a personal, localidad y antecesor del mismo trabajador. Cobertura API referencia `id`. El fixture histórico reproduce la interfaz del handoff anterior. |
| `op_rh_v2_portal_worker_identity` | `id BIGINT UNSIGNED`, `id_usuario INT NOT NULL`, `id_personal INT NOT NULL`, `valido_desde_utc DATETIME(6) NOT NULL`, `valido_hasta_utc DATETIME(6) NULL`, `estado ENUM('ACTIVE','REVOKED')` | PK autoincremental, FK a usuarios y personal. `active_user_key` y `active_worker_key` generadas STORED con índices únicos. Índices de historial `(id_usuario,id)` y `(id_personal,id)`. Triggers y CHECK del handoff de identidad. |
| `op_rh_v2_portal_worker_identity_audit` | `id BIGINT UNSIGNED`, `identity_id BIGINT UNSIGNED NOT NULL`, `event_type ENUM('LINK','REVOKE')`, `created_at_utc DATETIME(6)` | PK autoincremental, FK a identidad y actor ERP. Índice de historial `(identity_id,id)`. Comprobar JSON de auditoría y protección de UPDATE y DELETE. |
| `op_rh_v2_portal_remote_attendance_authorizations` | `id BIGINT UNSIGNED`, `identity_id BIGINT UNSIGNED NOT NULL`, `workplace_id INT NOT NULL`, `estado`, `permission_key`, `valido_desde_utc DATETIME(6) NOT NULL` y `valido_hasta_utc DATETIME(6) NULL` | PK autoincremental, FK a identidad y localidad. El filtro operativo usa `identity_id,workplace_id,permission_key,estado` y el intervalo. El propietario debe entregar el índice compuesto efectivo, tipos de columnas de estado y permiso y reglas de vigencia de su migración `2026_12_17_000002`. |
| `op_rh_v2_portal_remote_attendance_authorization_audit` | `id BIGINT UNSIGNED`, `authorization_id BIGINT UNSIGNED`, `event_type` con evento `AUTHORIZE`, `created_at_utc DATETIME(6)` | PK autoincremental, vínculo a autorización. La evaluación lee historial por autorización hasta el instante del evento, en orden de ID. El propietario debe aportar el índice efectivo, reglas de FK y protección de auditoría de `2026_12_17_000002`. |

La tabla de identidad debe mantener las restricciones de vigencia y estado y los siete triggers descritos en `PORTAL3_OWNER_READ_ONLY.sql`. El fixture relacional del runner carece de lógica propietaria de Portal3. Su finalidad es comprobar el tipo de enlace, el orden y los rechazos del API.

`PortalCaptureV2Controller` valida pertenencia, identidad, autorización efectiva y vínculo Telegram. `RemoteSourceCompletenessService::identityValidAt()` y `authorizationValidAt()` consultan los dos historiales con fecha de corte. La única FK directa de captura hacia las cuatro tablas remotas es `op_rh_v2_portal_capture_operations.identity_id`. Las demás referencias son dependencias de consulta y de evidencia.

Periodicidad `op_rh_checador_periodicidad_version` y confirmaciones `op_rh_v2_turnos_confirmaciones_periodo` quedan fuera de SQL API. Se encontraron en el inventario anterior con seis triggers y el candidato API carece de referencias a ambos objetos. El responsable de Portal3 debe confirmar la propiedad de Roles y aportar su instalación si forma parte de su ensayo.

## Aceptación

La lista exacta de columnas, tipos, nulabilidad, claves, dependencias consultadas y lógica de lectura por fecha efectiva está en las tablas siguientes. El paquete de API no define ni crea los objetos Portal3; Portal3 conserva su propiedad. La aceptación es conjunta y se realiza en el entorno de ensayo aprobado, con datos sintéticos.

1. Verificar ERP y paquete propietario de adscripción. Aplicar BASE y comprobar firmas.
2. Aplicar las dos migraciones propietarias de identidad y autorización. Comparar columnas, índices, restricciones y triggers con el origen aprobado por Portal3.
3. Ejecutar las guardas REMOTE, aplicar captura y completitud y comparar firmas finales.
4. Verificar capturas sintéticas autorizadas y rechazadas, cambios de alcance y trazabilidad temporal desde ambos componentes. Registrar la salida del ensayo conjunto por separado de este runner.
