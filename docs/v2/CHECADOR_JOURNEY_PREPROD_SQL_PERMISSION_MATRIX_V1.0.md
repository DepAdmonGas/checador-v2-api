# Matriz SQL J1/J2 PREPROD V1.0 — revisión

**Estado:** referencia técnica de revisión, conciliada con el código en `85e62b76037831d64e56780a38ee11d41f1ad1a0`; no es autorización de instalación ni evidencia actual de grants. Alcance: CLI individual y batch; SERVICE/Comodines solo cuando su gate esté autorizado. El Architecture Freeze y los contratos J1/J2, Level 2 y Comodines siguen siendo las fuentes de autoridad. No se consultaron bases de datos en esta conciliación.

## Evidencia y límites

- **Requerido por el código:** la tabla siguiente describe operaciones observadas en los recorridos indicados, no garantiza un grafo exhaustivo de privilegios efectivos ni constituye una orden GRANT. Las consultas de Level 2 usan intervalos temporales de generación y asignación; las evaluaciones nuevas son append-only y las filas históricas permanecen intactas.
- **Verificado directamente en esta conciliación:** código y archivos de HEAD; no se verificaron grants, cuenta, triggers ni conexión MariaDB operativa.
- **Reportado por el propietario:** en PREPROD se creó `checador_motor_preprod@localhost`, se verificó SELECT sobre 26 tablas y posteriormente se informó la primera persistencia real J1/J2 y SELECT FOR UPDATE satisfactorio, con INSERT sobre siete tablas. También informó que la cuenta se bloqueó posteriormente. Son resultados comunicados para ese momento, no una lectura actual de `SHOW GRANTS` ni una acreditación independiente de cada fila de esta matriz.
- **Pendiente de comprobación:** correspondencia exacta entre esas 26/7 tablas y las filas de esta matriz; grants efectivos actuales, visibilidad de metadatos y definidores, triggers/rutinas instalados, privilegios de bloqueo y autorización SERVICE de Comodines. La validación integral aislada del CLI no prueba esos permisos en PREPROD. La fecha de vencimiento del grant informado debe comprobarse en el momento de uso.
- **Límite operativo:** el CLI requiere perfil, cuenta, identidad del servidor, alcance institucional y gates autorizados. No se autoriza ejecutar el motor, activar cron ni cambiar permisos mediante este documento. El endpoint HTTP puede persistir Level 2 antes del rechazo de J1 V1.1; no se considera resuelto por esta matriz.

| Tabla | Dry-run | Ejecución adicional | Consulta y método en código |
|---|---|---|---|
| `op_rh_personal` | SELECT | — | `ScheduleResolutionService::resolveSchedule`, `SELECT id ... WHERE id=?`; `WorkplaceCoverageService::resolveHomeMembershipAtDate`, trabajador activo |
| `op_rh_personal_localidad_version` | SELECT | — | `ShiftWorkerMembershipService::readCurrentMembershipRows`; `WorkplaceCoverageService::resolveHomeMembershipAtDate` historial vigente |
| `op_rh_localidades` | SELECT | — | `WorkplacePhysicalStationResolver::resolve/resolveCanonicalLocality`, mapeo por numlista |
| `tb_estaciones` | SELECT | — | `WorkplacePhysicalStationResolver::resolve/resolveCanonicalLocality`, estación activa y unicidad |
| `op_rh_v2_localidades_zonas_horarias` | SELECT | — | `WorkplaceTimezoneAuthorityService::resolve`, zona efectiva; `ShiftWorkerMembershipService::resolveUtcInterval` |
| `op_rh_v2_turnos_asignaciones` | SELECT | — | `journeyBatchWorkers/journeyBatchBounds` asignaciones históricas; `ScheduleResolutionService::resolveSchedule`; `JourneyV11OperationalContext::previewCompetingJourneys` |
| `op_rh_v2_turnos_plantillas` | SELECT | — | `ScheduleResolutionService::resolveSchedule`, plantilla por ID; `WorkplaceCoverageService::readLinkedAssignments` |
| `op_rh_v2_turnos_segmentos` | SELECT | — | `ScheduleResolutionService::resolveSchedule`, segmentos ordenados; `JourneyV11OperationalContext::previewCompetingJourneys` |
| `op_rh_v2_attendance_policy_versions` | SELECT | — | `JourneyV11OperationalContext::policy`, política efectiva por localidad/fecha |
| `op_rh_v2_worker_workplace_coverage_versions` | SELECT condicional | — | `WorkplaceCoverageService::resolveLatestForDate`, versión vigente por cobertura; `readById` |
| `op_rh_v2_turnos_audit_log` | SELECT condicional | — | `WorkplaceCoverageService::readCancellationEffectiveFrom`, fecha de cancelación |
| `op_rh_v2_permission_grants` | SELECT condicional | — | `WorkplaceCoverageAuthorizationService::authorizeService`, permiso SERVICE y vigencia |
| `tb_modulos_config` | SELECT condicional | — | `WorkplaceCoverageAuthorizationService::resolveInstitutionalWorkplaceScope`, scope dedicado |
| `op_rh_v2_jornadas_programadas` | SELECT | INSERT; SELECT FOR UPDATE | `journeyBatchTarget`; `ScheduledShiftMaterializationService::materializeSingleDayWithinLock`, SELECT por trabajador/localidad/fecha y posterior INSERT |
| `op_rh_v2_marcaciones_crudas` | SELECT | — | `JourneyV11OperationalContext::previewPunches` por trabajador/intervalo; `JourneyPairingService::fetchCandidatePunches` |
| `op_rh_v2_marcaciones_nivel2_metadata` | — | SELECT | `journeyBatchEvaluateLevel2` MAX recepción y `Level2ServerService::evaluarVentanaNivel2` secuencias y conteo |
| `op_rh_v2_dispositivo_telemetria` | — | SELECT | `journeyBatchEvaluateLevel2` MAX recepción; `Level2ServerService::evaluarVentanaNivel2` muestras de ventana |
| `op_rh_v2_dispositivo_estacion_historial` | — | SELECT | `journeyBatchEvaluateLevel2` JOIN de estación; `Level2ServerService::obtenerGeneracionesYDispositivosRelevantes` |
| `op_rh_v2_dispositivo_generaciones` | — | SELECT | `Level2ServerService::obtenerGeneracionesYDispositivosRelevantes`, JOIN de generaciones |
| `op_rh_v2_coverage_policies` | — | SELECT | `Level2ServerService::evaluarVentanaNivel2`, política por referencia |
| `op_rh_v2_level2_window_evaluations` | SELECT | INSERT | `JourneyV11OperationalContext::level2Evidence`; `journeyBatchEvaluateLevel2` readback y `Level2ServerService::evaluarVentanaNivel2` INSERT |
| `op_rh_v2_pareos_jornada` | SELECT | INSERT; SELECT FOR UPDATE | `JourneyV11OperationalContext::preparePairingEvaluation`; `JourneyPairingService::persistScheduledResult` SELECT MAX revisión y INSERT |
| `op_rh_v2_pareos_segmentos` | SELECT | INSERT | `JourneyV11OperationalContext::activeClaims`; `JourneyPairingService::persistScheduledResult` INSERT segmentos |
| `op_rh_v2_pareos_marcaciones_asociadas` | SELECT | INSERT | `JourneyV11OperationalContext::activeClaims`; `JourneyPairingService::persistScheduledResult` INSERT asociaciones |
| `op_rh_v2_calculos_jornada` | SELECT | INSERT; SELECT FOR UPDATE | `journeyProcessorDryRun`; `JourneyCalculationService::calculatePairingRevision` fingerprint, revisión e INSERT |
| `op_rh_v2_calculos_segmentos` | — | SELECT, INSERT | `JourneyCalculationService::calculatePairingRevision` INSERT; `getCalculationResult` readback |

Las filas condicionales requieren el gate de coberturas; la implementación comprueba además `information_schema.COLUMNS`, `TABLES`, `STATISTICS` y `KEY_COLUMN_USAGE` en `WorkplaceCoverageFeatureGate::assertReady`. La visibilidad de metadatos depende de privilegios y versión; comprobar con la cuenta propuesta, sin conceder privilegios globales por suposición. La ruta sin cobertura no autoriza automáticamente SERVICE ni verifica sus grants.

## Bloqueos, triggers y rutinas

`JourneyMariaDbLock` ejecuta `GET_LOCK(?,0)`, `IS_USED_LOCK(?)=CONNECTION_ID()` y `RELEASE_LOCK(?)`, vinculados a la conexión; no usa tabla ni se ha identificado permiso DML adicional. `JourneySharedExecutionService::evaluate` combina este lock con transacciones y snapshots. Materialización y escritores J1/J2 usan SELECT FOR UPDATE en las tablas indicadas. No se concede UPDATE solo por suponer que es necesario: el propietario reportó SELECT FOR UPDATE satisfactorio en la prueba real; identificar tablas y grants exactos antes de aprobar cualquier cambio de privilegios. No se identificó DELETE o CALL de procedimiento almacenado en estas rutas; no se solicita DELETE, EXECUTE, DDL, permisos globales ni INSERT de telemetría, marcaciones o coberturas.

Las migraciones `2026_10_07_000001_create_v2_journey_pairing_tables.sql` y `2026_10_07_000002_create_v2_journey_calculation_tables.sql` definen triggers BEFORE UPDATE/DELETE que impiden alterar cabeceras; no disparan en INSERT. Las claves foráneas citan jornadas, pareos, segmentos y raw. No se identificaron procedimientos en las migraciones inspeccionadas. Esto no prueba que PREPROD no tenga triggers INSERT, rutinas o definidores adicionales. Consultar metadatos con una cuenta autorizada y revisar `SHOW CREATE TRIGGER`/definidor sin publicar secretos. Los privilegios adicionales de triggers, rutinas o bloqueo quedan pendientes, no incluidos por defecto.

## Decisiones bloqueadas

Conciliar el inventario con `SHOW GRANTS`, metadatos y la evidencia por tabla de la cuenta real, revisar triggers/definidores y verificar SERVICE en una operación expresamente autorizada. La prueba real comunicada por el propietario y la prueba aislada no acreditan por sí mismas todas las ramas o todos los permisos de la matriz. El archivo SQL asociado está totalmente comentado y no debe ejecutarse.
