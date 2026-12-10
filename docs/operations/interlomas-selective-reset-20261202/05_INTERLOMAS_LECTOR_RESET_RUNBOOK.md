# Reinicio coordinado del Lector piloto de Interlomas — borrador operativo

**Estado:** preparación; no ejecutado ni aprobado para operación.
**Base objetivo:** `bd_admongas_v2_preprod`.
**Límite:** no autoriza cambios en Plesk, API, Portal3, MariaDB, permisos o contratos.

## Hallazgo que limita un “reset desde cero”

La base de conocimiento del repositorio describe hechos raw append-only, sidecars Level 2, generaciones/continuidad de secuencias, historiales de cobertura/horario y resultados derivados versionados. Los triggers y FKs instalados en PREPROD no fueron consultados. No se debe borrar ni reescribir evidencia para conseguir una base vacía. Por ello este runbook conserva toda la historia del servidor y propone comenzar una nueva ronda sólo mediante el mecanismo vigente del Lector para iniciar una nueva generación, después de reconciliar su cola. La generación anterior no se reinicia ni se reutiliza.

## Gates previos

1. Ejecutar `01_INTERLOMAS_PREFLIGHT_READ_ONLY.sql` en phpMyAdmin conectado expresamente a `bd_admongas_v2_preprod`; guardar salida con fecha UTC, usuario ejecutor y hash del archivo SQL.
2. Confirmar un único `station_id` de Interlomas, mapping 1:1 con `workplace_id`, estado activo y lista completa de dispositivos. Comparar cada fila con la identidad institucional; si el nombre/mapping es ambiguo, detenerse.
3. Identificar todos los trabajadores por adscripción actual **y** memberships históricas, coberturas origen/destino, asignaciones, jornadas y relaciones de dispositivo. No usar sólo `op_rh_personal.id_estacion` para el histórico.
4. Revisar motores, PKs, FKs entrantes/salientes, triggers, índices únicos y rutinas/eventos. Cualquier objeto no transaccional o guard append-only requiere una decisión explícita; no se desactiva ni evita.
5. Revisar `03_INTERLOMAS_RESET_CANDIDATE.sql`: actualmente es NO-OP. El reset de tablas del servidor sigue bloqueado.

## Parada y coordinación

1. Identificar en el host el servicio/timer exactos del Lector y del Motor; registrar estado y última actividad. No inferir nombres de unidades. Coordinar con el propietario una ventana sin ingesta ni procesamiento.
2. Detener limpiamente el Lector y confirmar que ningún proceso lector queda activo. Pausar de forma temporal y coordinada el timer/servicio del Motor usando su mecanismo operativo aprobado. No editar unidades ni persistir cambios de activación en esta preparación.
3. Confirmar que no hay ejecuciones en curso, locks retenidos, solicitudes HTTP en curso ni escrituras. Si esto no puede probarse, no continuar.

## Cola local y evidencia

1. Respaldar los archivos de cola, manifiestos, configuración no secreta pertinente y logs necesarios en un directorio local privado (`0700`; ficheros `0600`). No copiar ni imprimir secretos.
2. Registrar SHA-256, tamaños, conteos por UUID/generación/secuencia y watermark local. Proteger el respaldo del acceso general; contiene identificadores de personal y eventos.
3. Comparar la cola con `op_rh_v2_marcaciones_crudas`/metadata mediante el read-only API autorizado o consultas aprobadas: separar ACK confirmado, pendiente, conflicto y estado desconocido. No re-enviar ni descartar filas para “limpiar”.
4. Si hay cualquier evento no confirmado, no iniciar generación nueva hasta que el propietario resuelva el estado conforme al contrato de ingesta. Evitar reintentos que creen 409; un replay sólo es seguro bajo el mismo UUID, payload y contexto originales.

## Identidad, generaciones y perfil

1. Comprobar el `device_id`, UUID de dispositivo, estación física, credencial vigente, perfiles y mapeo de identidad actual. No modificar personal, huellas, identidad externa ni credenciales.
2. Conservar las filas históricas de `op_rh_v2_dispositivo_generaciones`, secuencias, telemetría y asignación dispositivo-estación.
3. Si y sólo si la cola previa quedó completamente reconciliada y el Lector ofrece el mecanismo contractual existente de inicialización de cola, iniciar una **nueva** `device_generation`. No resetear `device_sequence` dentro de la generación previa ni reusar UUID de evento.
4. Confirmar que el servidor reconoce la nueva generación y que las secuencias empiezan conforme al contrato del Lector. Si la transición no está soportada por la versión instalada, detenerse y solicitar una intervención coordinada; no modificar API/DB para forzarla.

## Datos operativos de servidor

No ejecutar limpieza SQL con el paquete actual. Mantener personal activo/inactivo, documentos, usuarios, puestos, estaciones/localidades, memberships, huellas, políticas M11, grants, identidades, datos de otras estaciones y toda evidencia histórica. Solicitudes PIN, alertas, límites, intentos, logs, incidencias, horarios, jornadas y resultados se conservan salvo una aprobación posterior que especifique tablas/PKs, estados y mecanismo permitido por sus contratos y restricciones de inmutabilidad.

## Backup / restauración

1. Sólo después de obtener del preflight la lista de filas exactas candidatas, un operador autorizado construye y revisa un manifiesto `table<TAB>primary_key_column<TAB>comma_separated_positive_ids`; no incluir una condición SQL libre.
2. Usar un directorio de salida nuevo, privado y en almacenamiento cifrado; el script también cifra cada dump y manifiesto a un fingerprint público aprobado. El archivo de opciones MariaDB existente debe ser del usuario ejecutor y no tener permisos group/other. Definir `CHECADOR_EXPECTED_TARGET_IDENTITY` con la cadena tabulada exacta (`DATABASE`, `@@hostname`, `@@port`, `@@socket`, `@@datadir`, `CURRENT_USER`) obtenida del readback y `CHECADOR_BACKUP_RECIPIENT_FINGERPRINT` con una clave pública institucional verificada. Ejemplo con valores deliberadamente no completados:

   ```bash
   CHECADOR_EXPECTED_TARGET_IDENTITY=$'bd_admongas_v2_preprod\t<hostname>\t<port>\t<socket>\t<datadir>\t<sql_principal>' \\
   CHECADOR_BACKUP_RECIPIENT_FINGERPRINT='<fingerprint-aprobado>' \\
   bash docs/operations/interlomas-selective-reset-20261202/02_INTERLOMAS_BACKUP.sh \\
     '<archivo-opciones-privado>' '<manifiesto-revisado.tsv>' '<directorio-privado-vacio>'
   ```

3. Verificar `SHA256SUMS`, conteos/PKs del índice y permisos de archivos. El script no ejecuta ni prueba restauraciones.
4. Para comprobar restaurabilidad, descifrar/restaurar cada dump sólo en una instancia MariaDB **desechable y aislada**, con esquema compatible y vacío, en orden padre-primero. Ejemplo sujeto a sustitución por conexiones sintéticas locales verificadas:

   ```bash
   gpg --batch --decrypt '<dump-tabla.sql.gpg>' | \\
     mariadb --protocol=SOCKET --defaults-extra-file='<opciones-instancia-desechable>' '<base-desechable-vacia>'
   ```

   Revisar row counts y PKs contra el índice descifrado en entorno controlado. No usar PREPROD como banco de restore ni restaurar sobre filas existentes. No se probó restauración en esta tarea.
5. No hay rollback automático para datos ya eliminados. Para InnoDB, sólo una futura operación explícitamente aprobada, dentro de transacción y sin DDL, puede revertirse con `ROLLBACK` antes de `COMMIT`; la candidata actual no incluye `COMMIT` ni DML. Los triggers append-only pueden impedir el borrado/restauración y no se deben desactivar.

## Reanudación y aceptación

1. Ejecutar `04_INTERLOMAS_POSTCHECK_READ_ONLY.sql` y repetir las consultas de conteo del preflight. Comparar station/workplace mapping, personal total y set hash, huellas hash, otros lugares, filas históricas, secuencias, resultados y checkpoint.
2. Para la nueva generación, enviar una única marcación controlada autorizada mediante el Lector y confirmar HTTP/ACK, generación, UUID, secuencia, received/occurred timestamps y metadata según el protocolo de aceptación acordado. No fabricar marcaciones ni telemetría.
3. Reactivar sólo los servicios previamente pausados, conforme a la autorización del propietario; confirmar lock/checkpoint y que el Motor no repuebla datos de forma inesperada.
4. Detener la aceptación si aparece afectación de otra estación, pérdida de una fila, un 409 no explicado, duplicado o resultado J1/J2 no esperado. Conservar logs saneados sin tokens, PIN, secretos, biometría ni credenciales.

## Estado al preparar este borrador

No hubo conexión a Plesk. El intento de socket local para la base indicada falló con `ERROR 2002`; esto sólo significa que el entorno de trabajo no expone ese socket, no describe el estado de PREPROD. No se verificaron IDs, schema, row counts, triggers, backup ni restauración. No se ejecutó ninguna escritura, backup, limpieza, parada o cambio de generación.

## Apéndice A — inventario candidato por fuentes versionadas (NO es esquema desplegado)

La PK exacta, todas las FKs, los triggers, columnas, motor y row counts de cada fila siguiente deben tomarse de las salidas 2–7 de `01_INTERLOMAS_PREFLIGHT_READ_ONLY.sql`. `condition` describe cómo rastrear el vínculo; no es autorización de borrado. Orden SQL de borrado: **ninguno preparado**; si se autoriza una futura operación, calcular topología child-first desde las FKs reales y detenerse ante append-only/RESTRICT/no-InnoDB.

| Tabla(s) encontrada(s) en código/migraciones | Propósito y relación/condición de alcance a investigar | Dependencias a verificar en PREPROD | Acción actual |
|---|---|---|---|
| `op_rh_personal` | Registro canónico; adscripción actual `id_estacion`, además de todo vínculo histórico | Membership, punches, schedules, access, incidencias, identities | CONSERVAR siempre |
| `op_rh_personal_acceso` | Huellas/PIN legacy por `id_personal`; incluye personal histórico, no sólo adscripción actual | PK, escritores legacy, triggers, referencias | CONSERVAR biometría y PIN |
| `op_rh_personal_asistencia`, `op_rh_personal_asistencia_incidencia` | Asistencia/incidencias legacy por personal, estación y fecha (columnas reales por preflight) | Consumidores legacy/nómina, FK/trigger real | CONSERVAR; no tocar nómina |
| `op_rh_personal_localidad_version` | Historial de membership por `workplace_id` y `worker_id` | Coverage versions y FK a locality/personal | CONSERVAR historial compartido |
| `op_rh_localidades`, `tb_estaciones` | Catálogos y puente canónico `numlista`; identifica workplace físico sólo si el mapping es único | Dispositivos, jornadas, policies/timezones, usuarios | CONSERVAR |
| `tb_usuarios`, `modulos_dpto_operativo`, `modulos_puestos_do`, `modulos_usuarios_do` | Usuarios y permisos institucionales de Portal3 | Relaciones con módulos/puestos/personas | CONSERVAR permisos generales |
| `tb_modulos_config`, `tb_multiestacion_puesto`, `tb_multiestacion_usuario` | Alcance/configuración institucional, generalmente compartida/global | Arrays de estaciones, usuarios/puestos | CONSERVAR; no limpiar configs globales |
| `op_rh_v2_permission_grants` | Permisos efectivos específicos de Checador | Actor, puesto/usuario/service, alcance/versionado | CONSERVAR; no confundir con RBAC Portal3 |
| `op_rh_v2_dispositivos` | Registro de dispositivo; estación actual, UUID no se debe reutilizar | Credenciales, identities, generations, punch events | CONSERVAR |
| `op_rh_v2_dispositivo_credenciales` | Credenciales autenticadoras con vigencia/estado | Device FK; custodias externas | CONSERVAR; no imprimir hashes/secretos |
| `op_rh_v2_dispositivo_identidad_personal` | Identidad externa→personal por dispositivo/vigencia | Device y worker; raw punches | CONSERVAR mappings históricos |
| `op_rh_v2_dispositivo_generaciones` | Epoch de cola/secuencias | Device FK; metadata/telemetry | CONSERVAR; no resetear secuencias |
| `op_rh_v2_dispositivo_estacion_historial` | Estación física histórica por dispositivo e intervalo UTC | Device/station | CONSERVAR |
| `op_rh_v2_marcaciones_crudas` | PunchEvent original, búsqueda por station/device/worker y tiempo de ocurrencia/recepción | Sidecar, J1 segments/associations, identities | CONSERVAR; append-only según contrato/triggers |
| `op_rh_v2_marcaciones_nivel2_metadata` | Secuencia/generación e integridad asociados al raw id | Raw FK; unique generation+sequence | CONSERVAR; no reset de watermark |
| `op_rh_v2_dispositivo_telemetria` | Evidencia Level 2 por device/generation/window | Device FK; coverage policy | CONSERVAR evidencia |
| `op_rh_v2_coverage_policies`, `op_rh_v2_level2_window_evaluations` | Políticas globales e historial de evaluaciones por estación/ventana | Generations, telemetry, punches | CONSERVAR; historial |
| `op_rh_v2_marcaciones_intentos_auditoria` (si está instalada) | Intentos rechazados de ingesta por device/station/worker/receipt | Device/personnel; posible trigger append-only | CONSERVAR auditoría |
| `op_rh_v2_worker_workplace_coverage_versions` (si existe) | Historial compartido de cobertura por hogar/destino, worker y fechas | Membership, locality, station, user, assignments | CONSERVAR; puede involucrar dos estaciones |
| `op_rh_v2_turnos_plantillas`, `op_rh_v2_turnos_segmentos` | Versiones de horarios globales o station-scoped; globales compartidas | Assignment, station lineage, segments | CONSERVAR historial y globales |
| `op_rh_v2_turnos_asignaciones` | Programación efectiva por worker/station/fechas/día/tipo | Worker, station, template, coverage version, journeys | REQUIERE AUTORIZACIÓN; no borrar historial por preparación |
| `op_rh_v2_turnos_audit_log` | Auditoría de horarios/coberturas con actor, worker, estación | Referencias lógicas a assignment/coverage | CONSERVAR |
| `op_rh_v2_shift_template_station_lineage` | Linaje de template/estación | Template/station FKs reales | CONSERVAR |
| `op_rh_v2_jornadas_programadas` | Materialización diaria e instantánea de horario, por worker/station/local date | Assignment/template, pairings, incidents, admin results | CONSERVAR; no borrar consolidadas |
| `op_rh_v2_pareos_jornada`, `op_rh_v2_pareos_segmentos`, `op_rh_v2_pareos_marcaciones_asociadas` | Revisiones J1 y referencias de punches/segments | Shift, raw, parent J1 | CONSERVAR historia inmutable |
| `op_rh_v2_calculos_jornada`, `op_rh_v2_calculos_segmentos` | Revisiones J2 enlazadas con J1/segmentos | Pairing header/segments | CONSERVAR historia inmutable |
| `op_rh_v2_incidencias_maestro`, `op_rh_v2_incidencias_revisiones`, `op_rh_v2_incidencias_aplicaciones` | Incidencia administrativa, historial y vínculo diario a shift | Worker, station, shift, revision | CONSERVAR historial/decisiones |
| `op_rh_v2_evaluaciones_administrativas`, `op_rh_v2_evaluaciones_incidencias`, `op_rh_v2_evaluaciones_ajustes` | Evaluaciones administrativas append-only y asociaciones | Shift, J2, applications, adjustments | CONSERVAR historia |
| `op_rh_v2_ajustes_administrativos` | Ajustes administrativos versionados por journey/calculation | Shift, J2, prior adjustment, actor | CONSERVAR |
| `op_rh_v2_comparaciones_encabezado`, `op_rh_v2_comparaciones_legacy_capturas`, `op_rh_v2_comparaciones_legacy_incidencias`, `op_rh_v2_comparaciones_discrepancias` | Snapshots y comparaciones derivadas por worker/station/date | Admin evaluations and child rows; append-only triggers | CONSERVAR |
| `op_rh_v2_solicitudes_acceso_temporal` | Solicitud/PIN/status por device/station/worker | Device, raw event binding, alert/validation UUID | CONSERVAR; no limpiar intentos/estados |
| `op_rh_v2_temporary_access_biometric_alerts` | Alertas por device/station, status y linked request | Device, request; revisión administrativa | CONSERVAR historial |
| `op_rh_v2_temporary_access_pin_attempts`, `op_rh_v2_temporary_access_pin_device_limit`, `op_rh_v2_temporary_access_device_rate_events` | Intentos, límites y rate events de seguridad por device/station | Device and access requests | CONSERVAR; no resetear límites |
| `op_rh_v2_admin_pin`, `op_rh_v2_admin_session`, `op_rh_v2_admin_pin_limit` (sólo si existen) | PIN/sesiones administrativas reportadas en documentación/propuestas | Device, actor, station, locality | PRESERVAR/REVISIÓN; no asumir que existen |
| `op_rh_v2_read_snapshots`, `op_rh_v2_read_snapshot_members`, `op_rh_v2_durable_snapshot_manifests` | Proyecciones/read snapshots y manifests; scope depende columnas reales | Snapshot parent/member y raw references | CONSERVAR hasta revisar expiración/consumidores |
| `op_rh_v2_shift_assignment_read_snapshots`, `op_rh_v2_shift_assignment_read_snapshot_members` | Snapshots de consultas de programación por ámbito | Snapshot parent/member y schedule IDs | CONSERVAR hasta confirmar expiración canónica |
| `op_rh_v2_m11_configuration_audit` | Auditoría de configuración por workplace/actor/entidad | M11 policy/grants | CONSERVAR |
| `op_rh_v2_access_audit*` (si hay objetos con ese prefijo en la base) | Auditoría de lecturas/autorizaciones según migración instalada | Usuario/workplace/estación según columnas reales | CONSERVAR; descubrir por catálogo |
| Perfil, cola, recibos e idempotencia locales del Lector | Persistencia local fuera de MariaDB/API | Device UUID, generación, secuencia y ACK | BACKUP LOCAL; no borrar antes de conciliación |

**PK/FK y relaciones desplegadas por tabla:** no verificadas; el SQL de preflight devuelve `PRIMARY`, índices, FKs entrantes/salientes, motores y triggers de la base consultada. La lista anterior sólo es una guía de dónde buscar en el esquema real, no autoriza ninguna fila/condición de `DELETE`.
