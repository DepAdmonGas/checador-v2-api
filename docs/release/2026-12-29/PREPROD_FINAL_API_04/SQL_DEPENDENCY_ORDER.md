# Dependencias y orden SQL

## Orden

| Orden | Propietario | Archivo/condición | Acción |
|---:|---|---|---|
| 0 | API/DBA | `tb_usuarios`, `op_rh_personal`, `op_rh_localidades`, `op_rh_v2_marcaciones_crudas`, `op_rh_v2_jornadas_programadas`, `op_rh_v2_pareos_jornada`, `op_rh_v2_calculos_jornada` | Ya visibles en el inventario. Comparar tipos, índices, charset, FKs y triggers con el preflight. No volver a ejecutar sus migraciones base. |
| 1 | Portal3 | `database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql` | Debe instalar identidad `id BIGINT UNSIGNED`, `id_usuario INT`, `id_personal INT`, estados, claves activas, auditoría, FKs y triggers según su definición versionada. No se copia ni reconstruye en este paquete. |
| 2 | Portal3 | `database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql` | Debe crear autorizaciones/auditoría con FK al mismo `identity.id BIGINT UNSIGNED`. La API lee `identity_id`, `workplace_id`, `estado`, `permission_key`, `valido_desde_utc`, `valido_hasta_utc`. No es una FK de la migración API, pero sí dependencia de ejecución. |
| 3 | API | `migrations/2026_12_18_000001_create_portal_capture_remote.sql` | Requerida cuando la tabla API de captura esté ausente y la compatibilidad de padres coincida. El archivo primero vuelve nullable el origen RAW y luego crea 5 tablas y 8 triggers. |
| 4 | API | `migrations/2026_12_22_000001_create_remote_source_completeness.sql` | Requerida para persistir políticas de modalidad y evidencia de completitud. Crea 2 tablas, agrega campos nullable a P1/P2 y 4 triggers append-only. |
| 5 | API, opcional | `migrations/2026_12_22_000002_add_remote_source_policy_revocation_state.sql` | Aplicar solo si se activará la revocación versionada. Agrega `policy_state ACTIVE/REVOKED` con default `ACTIVE`; versiones existentes se interpretarán activas. Antes, ejecutar `REVOCATION_PRECHECK_READ_ONLY.sql` y aprobar el efecto si ya hay filas. No la necesita la captura inicial. |

## Tipos e integridad

- La identidad referenciada por captura es `BIGINT UNSIGNED` en Portal3 y API. `id_usuario`, `id_personal`, `workplace_id` son `INT` firmado y deben coincidir con los padres reales. Una diferencia de signo, ancho, motor o collation de una FK es bloqueo.
- El esquema Plesk predeterminado observado es `utf8mb3_general_ci`; no se cambia el esquema global. Las tablas de captura/completitud declaran `utf8mb4_unicode_ci`; los hashes/refs declaran `ascii_bin`; JSON usa `utf8mb4_bin`. Las tres columnas textuales que la migración modifica en RAW deben coincidir con el contrato físico existente. El preflight debe revisar sus charsets y collations reales antes de DDL.
- No se reescribe fila RAW ni evaluación existente. Las nuevas columnas P1/P2 son `NULL` y no tienen backfill.
- Las migraciones requeridas no contienen `INSERT`, `UPDATE` ni backfill de políticas o evaluaciones. El addendum opcional no ejecuta DML, pero su default `ACTIVE` aporta estado lógico a políticas preexistentes; contabilizarlas y aprobar el efecto antes.
- El índice RAW `(id_dispositivo,event_uuid)` permanece. Las claves `UNIQUE` de MariaDB permiten varias filas con `id_dispositivo=NULL`; la deduplicación remota reside en la operación por usuario/hash y la confirmación transaccional, no en ese índice.
- La ruta física sigue exigiendo `X-DEVICE-ID`, `X-CREDENTIAL-KEY` y Bearer válido. El ID persistido se toma del dispositivo autenticado, y campos opcionales del body que no coinciden se rechazan. Hacer nullable la columna permite el origen remoto; no abre la ruta física.
- Los triggers anteriores de inmutabilidad no se reemplazan. En el inventario Plesk aparecen ocho BEFORE UPDATE/DELETE distribuidos en RAW, P1, P2 y auditoría de intentos. Comprobar que continúen con el mismo nombre/definición.

## Alcance requerido según la evidencia

El inventario adjunto muestra ausentes las dos dependencias Portal3 y las siete tablas de las migraciones API de captura/completitud. Esa evidencia hace necesarias las secuencias 1–4, pero no autoriza aplicarlas. Si una preflight actual devuelve alguno de esos objetos presente, detenerse y reconciliar su definición; no inferir que el archivo está totalmente aplicado por el nombre de tabla.

`op_rh_v2_portal_limited_account`, su auditoría y `tb_usuarios.portal_access_profile` no son dependencias SQL de estos tres archivos ni de la ruta de captura Portal3 verificada. No añadirlos como una alteración de oportunidad. Las políticas de fuente permanecen sin filas iniciales y las gates permanecen apagadas.
