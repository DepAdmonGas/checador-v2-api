# Requisitos SQL mínimos para Journey

No ejecutar GRANT desde este paquete. La cuenta propuesta, `checador_journey_prod@localhost`, se crea sólo después de aprobar el SQL principal y validar el inventario exacto de consultas en la versión desplegada. No usar `GRANT ALL`, privilegios globales, `%`, `FILE`, `PROCESS`, `SUPER`, `CREATE`, `ALTER`, `DROP`, `TRIGGER`, ni permiso para modificar RAW o tablas administrativas maestras.

## Límite de escritura inferido del código local

Para batch normal, los escritores usados por la ruta efectiva sólo agregan filas derivadas:

- `INSERT`: `op_rh_v2_level2_window_evaluations`, `op_rh_v2_pareos_jornada`, `op_rh_v2_pareos_segmentos`, `op_rh_v2_pareos_marcaciones_asociadas`, `op_rh_v2_calculos_jornada`, `op_rh_v2_calculos_segmentos`, `op_rh_v2_evaluaciones_administrativas`, `op_rh_v2_evaluaciones_incidencias`, `op_rh_v2_evaluaciones_ajustes` y, al reconciliar una incidencia autorizada vigente, `op_rh_v2_incidencias_aplicaciones`.
- `UPDATE`/`DELETE`: no requeridos por los escritores Journey de J1/J2/M06/M11/Level 2 inspeccionados. No concederlos sin una nueva inspección del código exacto que se desplegará.
- Para `--remote-source` se añade sólo `INSERT` en `op_rh_v2_source_completeness_evaluations`; requiere su paquete 42–43 y gates source-aware.

## Lecturas

`SELECT` se limita a los nombres efectivamente referidos por la ruta habilitada, agrupados aquí para la revisión de DBA:

- Hechos/dispositivo/Level 2: `op_rh_v2_marcaciones_crudas`, `op_rh_v2_marcaciones_nivel2_metadata`, `op_rh_v2_marcaciones_intentos_auditoria`, `op_rh_v2_dispositivos`, `op_rh_v2_dispositivo_estacion_historial`, `op_rh_v2_dispositivo_generaciones`, `op_rh_v2_dispositivo_telemetria`, `op_rh_v2_level2_window_evaluations`.
- Horarios/cobertura/territorio: `op_rh_v2_turnos_asignaciones`, `op_rh_v2_turnos_plantillas`, `op_rh_v2_turnos_segmentos`, `op_rh_v2_coverage_policies`, `op_rh_v2_worker_workplace_coverage_versions`, `op_rh_v2_localidades_zonas_horarias`, `op_rh_v2_jornadas_programadas`.
- Historial J1/J2/M06/M11: las tablas de pareos/calculos/evaluaciones enumeradas arriba, `op_rh_v2_attendance_policy_versions`, `op_rh_v2_incidencias_maestro`, `op_rh_v2_incidencias_revisiones`, `op_rh_v2_incidencias_aplicaciones`, `op_rh_v2_ajustes_administrativos`, `op_rh_v2_incidencia_chequeos`, `op_rh_v2_m06_responsibility_workplace_control`, `op_rh_v2_m06_responsibility_versions`, `op_rh_v2_m06_responsibility_rules`, `op_rh_v2_m06_responsibility_rule_positions`, `op_rh_v2_m06_responsibility_rule_users`, `op_rh_v2_m06_responsibility_publication_evidence`, `op_rh_v2_m06_authorization_evidence`, `op_rh_v2_m06_authorization_evidence_revisions`.
- ERP y autoridad de cobertura/permiso: `op_rh_personal`, `op_rh_personal_localidad_version`, `op_rh_localidades`, `tb_estaciones`, `tb_modulos_config`, `op_rh_v2_permission_grants`.
- `--remote-source` añade lecturas de `op_rh_v2_attendance_source_policy_versions`, `op_rh_v2_source_completeness_evaluations`, `op_rh_v2_portal_capture_operations`, `op_rh_v2_portal_capture_challenges`, `op_rh_v2_portal_capture_confirm_requests`, `op_rh_v2_portal_remote_attendance_authorizations`, `op_rh_v2_portal_remote_attendance_authorization_audit`, `op_rh_v2_portal_worker_identity` y `op_rh_v2_portal_worker_identity_audit`; Portal3 sigue siendo dueño de sus definiciones/instalación.

La matriz anterior es la lista candidata derivada de los módulos del call path. Antes de emitir GRANT, revisar método por método `journeyBatchProcessScope()`, `JourneySharedExecutionService`, `RemoteJourneyCliProcessor` (si se elige), `JourneyV11OperationalContext`, `ScheduleResolutionService`, `WorkplaceCoverageAuthorizationService`, `Level2ServerService` y el evaluador M06. Retirar de `SELECT` cualquier tabla que sólo aparezca en una operación administrativa que el batch no invoca. No conceder `SELECT` sobre el esquema completo.

La cuenta del procesador no debe escribir generaciones, telemetría, catálogo biométrico, PIN, sesiones administrativas, políticas, reglas M06/M11, auditoría de ingesta, eventos RAW ni programación. Tampoco necesita `UPDATE`/`DELETE` para los writers Journey inspeccionados; el runtime no modifica hechos fuente.

Antes de emitir grants: confirmar la base exacta, `CURRENT_USER()`, esquema completo (66 tablas de PRODUCTION_API_02), ownership de Portal3/M06 y que el `SHOW GRANTS` del principal no contiene privilegios heredados amplios. Este paquete no demuestra grants actuales en Plesk.
