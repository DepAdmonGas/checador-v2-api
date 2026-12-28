## 2026-12-28 — CHECADOR-PROD-JOURNEY-02 · Cierre de fixtures, concurrencia y recuperación
- **Causa comprobada:** T14a/T14b y T11 creaban telemetría para una ventana histórica cerrada, pero registraban la generación con `registrarGeneracion()` a la hora de ejecución. Level 2 correctamente rechazaba inferir que esa generación existía antes del intervalo (`DISPOSITIVOS_RELEVANTES_DESCONOCIDOS`), y el guard del batch requería una evaluación persistida.
- **Corrección acotada:** T14a, T14b y T11 usan una generación y asignación sintéticas con registro anterior a su ventana. T14b ahora adjunta el diagnóstico batch estructurado cuando A falla. T11 también completa el `no_colaborador` requerido por el esquema ERP fixture. Sin cambios al runtime, reglas laborales, migraciones ni SQL congelado.
- **Validación:** T14a PASS (checkpoint B rechazado; A/J1/J2/Level 2 persistidos; replay reusó las mismas filas); T14b PASS (B rechazado con `JOURNEY_EXECUTION_LOCK`, A terminó, B reintentó idempotentemente y liberó lock); batch runtime 2/2; T11 recovery PASS tras interrupción/kill de conexión; T12/T13 PASS; ventana futura PASS; F02/M06/M11 34 PASS. Perfil productivo 24/24, PREPROD 18/18 + 17/17, CLI 39/39, gates remotos 14/14 + lock retry 8/8, checkpoint multiproceso PASS. PRODUCTION_API_02 PASS en MariaDB 10.11.19; ambas bases lógicas canónicas instalaron/verificaron 66 tablas y sentinelas separados.
- **Límites:** E2E propietario de Portal3 omitido por la prohibición de acceso; no se observó identidad ni grants reales de Plesk. Los gates siguen cerrados. No se instalaron servicios ni se publicó/desplegó.
- **Archivos:** fixtures T14a/T14b/T11, matriz `PRODUCTION_JOURNEY_01/VALIDATION.md` y este registro. Sin cambios de runtime, migraciones, PRODUCTION_API_02, Plesk, Portal3, bases operativas, permisos, secretos o servicios.

## 2026-12-23 — CHECADOR-PROD-JOURNEY-01 · Perfil productivo y paquete Plesk desactivado
- **Runtime:** Journey production ya tenía conexión por socket, política root, identidad SQL completa, gates propios y checkpoint de dominio separado. Se endureció el perfil y la policy para aceptar sólo `admongas_portal`; PREPROD conserva `bd_admongas_v2_preprod` y sus restricciones.
- **Package:** se agrega `docs/release/2026-12-29/PRODUCTION_JOURNEY_01/` con unidad/timer/wrapper, ejemplos sin secretos, preflight local READ ONLY, instalación no-overwrite que no activa el timer, verificación y procedimientos de activación/desactivación/recuperación. Requiere cuenta Unix dedicada; no se instala en esta intervención.
- **Fuentes:** el batch normal procesa RAW y flujo J1/J2 compartido. `--remote-source` requiere completitud source-aware, J1 V1.2/J2 source-aware y gates separados. Se prohíbe agendar ambos modos sobre el mismo scope; remoto/Telegram real no se habilita.
- **SQL:** no hay migraciones nuevas. El paquete SQL PRODUCTION_API_02 quedó intacto; no se emitieron GRANT ni se conectó a Plesk/Portal3/base operativa. La matriz de privilegio mínimo queda documental y debe cotejarse con los métodos exactos de la versión desplegada.
- **Pruebas:** perfil productivo 24/24, CLI/gates 39/39, guardas PREPROD 18/18 y 17/17; runner P02 MariaDB 10.11.19 66 tablas PASS; dos schemas lógicos `admongas_portal`/`bd_admongas_v2_preprod` con 66 tablas cada uno y sentinel aislado PASS; F02/M06/M11 34 PASS; suites batch/Level 2/gates remotos PASS; lock de checkpoint multiproceso PASS. T14a/T14b SQL no cerraron: después de completar `no_colaborador` en ambos fixtures, sus aserciones previas de exclusión sí pasaron (T14a segundo checkpoint rechazado; T14b segundo worker rechazado con `JOURNEY_EXECUTION_LOCK`), pero el escritor A falló después. T14a reporta `BATCH_LEVEL2_DECISION_NOT_PERSISTED`; T14b sólo expone `A_EXECUTION_FAILED`. El reintento/readback integral queda sin validar; no se modificó el algoritmo.
- **Límites:** no se autorizó el profile real ni se instaló/activó el timer. Falta desplegar el commit que fija el DB, provisionar UID/ACL/cuenta SQL/policy privados, validar grants y preflight con identidad real. El E2E propietario de Portal3 no se ejecutó por la restricción de no acceder a Portal3.
- **Archivos:** `scripts/JourneyEnvironmentProfile.php`, templates JSON productivos, suites de perfil/CLI y fixtures T14a/T14b; paquete PRODUCTION_JOURNEY_01 y este registro. Sin DDL, migraciones, Plesk, producción, PREPROD, permisos reales, secretos, push ni despliegue.

## 2026-12-08 — Reconciliación de marcación reclamada por jornada anterior (AUD-FINAL-API-FIX-02)
- **Causa:** La excepción B02 permitía que una jornada J1 abierta o una revisión con salida tardía persistida extendiera su ventana hasta una marcación posterior sin acotar la competencia frente a una jornada programada posterior del mismo trabajador. La entrada de la jornada actual podía quedar como salida histórica. Al mismo tiempo, los bloqueos de revisión efectiva y propiedad de salida tardía eran protecciones correctas mientras la revisión anterior seguía reclamando el evento.
- **Corrección:** La selección y recuperación de salida tardía ahora excluye una marcación cuando ésta cae dentro de un segmento de otra jornada programada del trabajador, considerando el límite de entrada anticipada de la versión M11 efectiva (y el máximo conservador de 10 minutos cuando no existe parámetro verificable). Una vez que el batch revise la jornada anterior, el escritor existente puede añadir una nueva revisión sin esa salida; la siguiente vuelta del mismo procesador libera la marcación para el turno actual. No se cambia la ingesta, el procesador, Level 2, J2, M06 ni M11.
- **Supersesión:** La revisión vigente se resuelve por ORDER BY revision_numero DESC LIMIT 1 según el modelo físico append-only. supercedido_por_id es un puntero opcional; varias revisiones históricas con NULL son válidas y no deben actualizarse. La competencia del J2 vigente sigue protegiendo la revisión que éste consume hasta que J2 se recalcula.
- **Validación:** J1/J2 HTTP aislado sobre MariaDB 11.8.8: T11 completo 103 aserciones, cero fallos; B02 preserva la salida nocturna legítima, reproduce el falso EXIT del día posterior, conserva intacta la revisión histórica, añade la revisión anterior con salida faltante, asigna la entrada al día correcto, mantiene J2 provisional con Level 2 incompleto y confirma idempotencia. El runner temporal adaptó únicamente su comprobación de versión porque el entorno no dispone del MariaDB 10.11.19 que exige el runner oficial. Pruebas unitarias J1 26/26, cierre 9/9, competencia 3/3, batch 29/29; PHP lint y git diff --check PASS.
- **Archivos:** modelo/v2/journey/JourneyLateExitEligibility.php, tests/v2_b02_late_exit_http_integration_tests.php y este registro. Sin cambios de esquema, datos reales, Architecture Freeze, Portal3, Lector, M06, M11, Level 2, ni despliegue.

## 2026-12-07 — B02 atribución de salidas tardías en reevaluaciones históricas
- **Causa:** `JourneyLateExitEligibility::lateEvents()` examinaba marcaciones del colaborador posteriores al fin de la ventana ordinaria hasta la hora actual. Marcaciones ya atribuidas a jornadas vecinas podían contarse dentro del `LIMIT 2` de una jornada histórica abierta y provocar `J1_LATE_EXIT_EVIDENCE_CONFLICT`, deteniendo el preflight antes de J1/J2/M06.
- **Corrección:** La consulta excluye marcaciones ya asociadas a una revisión J1 efectiva de otra jornada o al pareo referenciado por el J2 vigente. Cuando una salida tardía ya quedó vinculada a una revisión `EXACT_PAIR`, las reevaluaciones recuperan y validan esa marcación original para conservar el mismo alcance temporal y la idempotencia. La ambigüedad restante continúa bloqueada; no cambian marcaciones, cobertura ni decisiones administrativas.
- **Validación:** Runner HTTP/B02 en MariaDB 10.11.19 aislada comprueba ingesta, salida tardía, J1/J2 canónicos, replay del batch sin revisión adicional, exclusión de un evento vecino ya reclamado, y retención de uno o dos eventos vecinos no reclamados (el segundo conserva el conflicto). La regresión M06 verifica aplicación/revocación administrativa. Ver resultados de comandos de esta publicación.
- **Archivos:** `JourneyLateExitEligibility.php`, `JourneyV11OperationalContext.php`, `journey_batch_runtime.php`, runner/fixture HTTP B02 y este changelog. Sólo se modificaron fuentes locales y fixture sintética.

## 2026-12-07 — Cierre M06/M11 y autoridad excepcional de descanso (Prompt 04/10)
- **P01/P02:** La evaluación canónica comprueba incidencia/revisión vigentes, tipo, trabajador/estación/periodo, motivo, actor, regla M11 versionada efectiva y separación de funciones requerida. Las revisiones nuevas sin procedencia M11 no generan aplicaciones; los vínculos históricos ya materializados se conservan. Las mutaciones administrativas M06 del API siguen cerradas.
- **P03/P04:** El batch reutiliza la reconciliación existente para aplicación y revocación. Caso sintético 565 en MariaDB 10.11.19: se conservó el retardo factual de 8,946 s, se aplicó una incidencia autorizada, el replay no duplicó aplicaciones/evaluaciones, y la revocación retiró el efecto sin cambiar marcaciones ni horas (23,191 s). La lectura SQL incluyó estado, política, tolerancia, entrada y delta.
- **P05:** La programación prospectiva conserva la ACL de Encargado. Para crear/cerrar/reemplazar con efecto en fecha local actual o anterior, el API exige capacidad separada de Dirección, motivo, estación autorizada y versión esperada en actualizaciones; la asignación y el registro append-only se guardan en la misma transacción. No se agregó un escritor API para resolver marcaciones en descanso o autorizar trabajo en descanso.
- **Esquema:** Sin tablas ni columnas nuevas. La migración `2026_12_07_000003_grant_rest_day_exception_direction.sql` otorga sólo a POSITION 13 la capacidad `checador.programacion.excepcion_descanso.editar`; su rollback elimina únicamente esa concesión identificada por `source_task`. No se ejecutaron migraciones ni GRANT operativos.
- **Validación ejecutada:** Runner `tests/run_v2_f02_m06_regression_1011.sh`, exit 0, MariaDB `10.11.19-MariaDB-ubu2204`; incluye M11/M06, A05/A06/A07/A10, P01 negativos 9/9, P09 idempotencia/alcance/rollback de ACL, P10 Caso 565 y pruebas de descanso 20/20 (cierre Dirección, replay sin auditoría duplicada y rollback ante fallo de auditoría). Regresiones estáticas: Shift Scheduling 26/26, contrato de autorización 36/36 y corte de escritores M06 13/13. PHP lint, Bash syntax y `git diff --check` PASS. Architecture Freeze conserva SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.
- **Pendiente antes de publicar:** no se ejecutó una matriz SQL de privilegio mínimo con cuentas separadas, lectura HTTP/Portal3 diaria y semanal, escrituras M11 HTTP, ni la integración autenticada Portal3. No se ejecutaron en esta intervención todos los casos A01–A35 ni efectos de salida anticipada/comisión oficial. No se declara cierre completo ni se hizo commit, push o despliegue. No se tocaron Portal3, Lector, Plesk, PREPROD ni datos operativos.

## 2026-12-07 — Incidencias y autorizaciones API (Prompt 03/10, avance validado)
- **M11:** se agrega `incidence_authorization_rules_json` versionado y nullable, referencia nullable `id_politica_m11` en revisiones M06, FK/índice y rollback; las filas históricas permanecen NULL. La API valida los seis tipos exactamente, aplica ACL específica de Dirección `checador.configuracion.incidencias_autorizacion.editar`, conserva reglas en nuevas versiones, exige readback transaccional y registra `INCIDENCE_RULES_VERSIONED` en la auditoría existente.
- **B01:** la confirmación humana de FALTA ahora exige permiso efectivo y posición institucional 13 en el handler y dentro de la transacción. Las pruebas sintéticas reflejan denegación de Encargado y decisión durable de Dirección.
- **Motor M06:** evaluaciones vigentes vinculadas guardan estados explícitos `AUTHORIZED_LATENESS_APPLIED`, `EARLY_DEPARTURE_AUTHORIZED` y `OFFICIAL_MISSION_APPLIED`; la comisión no altera las métricas J2 ni crea PunchEvents.
- **Addenda:** se agregan clarificaciones versionadas para P3G, M06, M11, B01, lectura diaria/semanal y excepciones de descanso. No se editó Architecture Freeze.
- **Migraciones:** `2026_12_07_000001_add_incidence_authorization_policy_provenance.sql` y `2026_12_07_000002_grant_m11_incidence_authorization_rules_direction.sql`, con rollback separado. No se aplicaron fuera de instancias desechables.
- **Validación:** M11 HTTP/SQL 77 assertions PASS y B01 Dirección-only 21/21 PASS en MariaDB 11.8.8 aislada. F02/F01 temporal y M06 batch PASS en MariaDB 10.11.19 aislada; B02 incluida en el runner M11 PASS. M06 write cutover 13/13 PASS, PHP lint, `bash -n` y `git diff --check` PASS. Migración aditiva aplicada en ambas versiones MariaDB dentro de bases de prueba desechables.
- **Límites pendientes:** el contrato de lectura diario/semanal y la aplicación de procedencia M06 `id_politica_m11` todavía requieren completar la validación del motor; excepciones de descanso y mínimos de GRANT por cuentas API/Portal3/motor aún no tienen implementación o pruebas. A01–A35 no se declaran cerradas; las integraciones Portal3 y Plesk quedan para sus etapas autorizadas. Sin Plesk, producción, registros reales ni despliegues.
- **Archivos:** M11 writer/ACL, B01 API/pruebas, M06 administrative evaluator, migraciones, addenda, runner M11 y runner M06 MariaDB 10.11.

## 2026-12-04 — B01 atribución durable de FALTA humana
- **Persistencia:** se añade una migración aditiva para registrar usuario institucional JWT, snapshot del puesto, motivo, correlación idempotente en hash con índice único y el timestamp UTC ya existente, junto a la revisión administrativa append-only. Los registros históricos quedan `NULL`; no se asocia `tb_usuarios` con `op_rh_personal`.
- **Autorización:** `POST /api/v2/administrative-evaluations/evaluate` conserva JWT, ACL `checador-v2-incidencias-autorizacion.editar`, alcance de estación y gate humano. La autorización de FALTA responde 503 antes de la migración y exige el índice único instalado. Encargado y Dirección pasan por la misma autoridad efectiva; la estación del Encargado sigue acotada por el resolver institucional. Las decisiones automáticas de FALTA permanecen prohibidas.
- **Atomicidad:** la evaluación y atribución se escriben en la misma transacción; replays exactos retornan la fila existente, solicitudes divergentes entran en conflicto, y la reconciliación batch preserva la decisión humana. Fallos de inserción revierten la revisión.
- **Validación sintética:** suite B01 HTTP/SQL PASS en MariaDB 10.11.19 y 11.8.8 aisladas: compatibilidad pre-migración, flujo autenticado, Encargado/Dirección, denegaciones de ACL/estación/identidad, UTC, motivo/actor/puesto persistidos, rollback, idempotencia concurrente, preservación histórica y de marcaciones. PHP lint y `git diff --check` ejecutados.
- **Límites:** sin DDL operativo, PREPROD, Plesk, cambios de Portal3, B02 o B03, commit ni push.
- **Archivos:** `modelo/v2/AdministrativeIncidenceV2Controller.php`, `modelo/v2/journey/AdministrativeEvaluationService.php`, migración B01, contrato de atribución, runner/pruebas B01, regresión P3G-D y este changelog.

## 2026-12-04 — Cierre M06: efectos derivados y autoridad administrativa
- **Identidad:** el propietario determinó que `tb_usuarios` y `op_rh_personal` son entidades independientes. Se cancela cualquier propuesta de asociación, columna o migración y no se infiere identidad mediante IDs, nombres o NSS.
- **Autoridad:** `handleExecuteAdministrativeEvaluation()` conserva `checador-v2-incidencias-autorizacion.editar`, ACL y gate humano `authorize_falta`. Dirección conserva su recorrido previamente autorizado. El puesto Encargado continúa bloqueado para confirmar FALTA hasta aprobar el control alternativo de trazabilidad y supervisión; el rechazo no acredita una verificación automática contra autoasistencia. La cláusula propuesta queda pendiente de aprobación de seguridad.
- **Efectos y validación:** en MariaDB 11.8.8 sintética aislada, `v2_administrative_runtime_tests.php` PASS 21/21: aplicación de `AUTHORIZED_LATENESS` y `AUTHORIZED_EARLY_DEPARTURE` manteniendo los deltas factuales J2, aplicación de `DISABILITY`, no efecto de incidencias PENDING/REJECTED, revocación con historial preservado e idempotencia, concurrencia sobre evaluaciones independientes y marcaciones originales sin cambios. Sin cambios de esquema ni migraciones. La proyección justificada requiere evaluación vigente, par/calculo inequívocos, incidencia y revisión ACTIVE/actual aprobada, aplicación APPLIED vinculada a la jornada y delta factual correspondiente; no altera los valores físicos.

## 2026-12-03 — M11 conserva parámetros operativos J1 V1.1
- **Activity:** `M11_COMPATIBILIDAD_ESCRITOR_J1_V11`; cierre del bloqueo `SHIFT_NOT_MATERIALIZED` / `JOURNEY_EXECUTION_BATCH_PREFLIGHT` al crear versiones M11 autenticadas.
- **Correction:** El escritor append-only bloquea la última versión de la misma localidad y reutiliza `JourneyPairingService::selectV11Policy()` para validar y conservar `early_entry_allowed_minutes`, `duplicate_punch_window_minutes` y `exit_priority_window_minutes`. Los tres valores se insertan y verifican en el readback; la lectura/respuesta HTTP los expone. Si no existe una terna V1.1 válida en esa localidad, la petición responde 422 `J1_POLICY_PARAMETERS_UNAVAILABLE` y no agrega una versión. No hay defaults ni copia entre estaciones.
- **Compatibility:** Se conserva el versionado prospectivo, M11, idempotencia, los registros históricos y los gates J1/CLI. No cambian el preflight ni los algoritmos J1/J2. No se requiere migración adicional porque los tres campos ya están definidos por el esquema J1 V1.1.
- **Reproduction:** La copia de `HEAD 0bd8821d2a77ed0b6dee8145cf92745718697f8d` respondió HTTP 201 pero guardó los tres campos J1 como NULL; el selector efectivo trató esa versión como V1.0, el diagnóstico dio `SHIFT_NOT_MATERIALIZED` y el batch devolvió `JOURNEY_EXECUTION_BATCH_PREFLIGHT` / `BATCH_PREFLIGHT_BLOCKED`. Readback confirmó cero jornada y cero evaluación Level 2 tras el rechazo.
- **Validation:** Suite HTTP M11 con 36 aserciones, sin fallos, y runner batch M11/M06 con código 0 en MariaDB 10.11.19 aislada mediante Podman rootless (`--network none`, sin puertos publicados, socket Unix privado, puerto 0 y guard de identidad aprobado). La misma validación funcional también pasó en MariaDB 11.8.8 aislada. Se verificaron JWT, escritura/readback, selección prospectiva, políticas independientes por estación, rechazo si no hay fuente válida, histórico, cliente anterior, idempotencia y la ruta de batch. El batch canónico materializó J1 V1.1/J2, produjo `ENTRADA_PENDIENTE` → `ENTRADA_VENCIDA` → `POSIBLE_FALTA`, conservó Level 2 `WINDOW_OPEN`, no creó FALTA y no duplicó jornada/J1/J2 en replay. La regresión M11/M06 incluyó T06, T07, T09, A05, A06, A07 y A10.
- **Alcance:** No se accedió a PREPROD/Plesk ni a bases operativas. No se requirió nueva migración.
- **Files:** `modelo/v2/AttendancePolicyV2Controller.php`, suite/runner HTTP M11, worker de reloj sintético y este changelog. Architecture Freeze permanece intacto.

## 2026-12-03 — M11 T06 alerta temporal de posible falta
- **Activity:** `ADMON_GAS_M11_CIERRE_EXCLUSIVO_T06`; se aplica la aclaración funcional expresa del propietario: `POSIBLE_FALTA` es una alerta temporal y no depende del cierre de jornada ni de Level 2 definitivo.
- **Cambio:** `AutomaticLatenessClassifier` conserva los gates de horario, política versionada, umbral configurado y estado J1 inequívoco, pero desacopla el estado temporal de la confianza Level 2. Level 2 continúa intacto y se presenta por separado; ventanas abiertas, cobertura `INCOMPLETE` y `UNKNOWN` no se convierten ni se presentan como `VERIFIED`. Marcaciones ambiguas, horario/política/umbral ausentes siguen como `INDETERMINADO`. No se crea FALTA administrativa ni decisión humana.
- **Prueba aislada:** `bash tests/run_v2_m11_lateness_batch_mariadb_tests.sh` terminó con código 0 en MariaDB 11.8.8 desechable, socket Unix privado, `--skip-networking`, puerto 0; emitió `T06_PASS`, `A05_PASS`, `A06_PASS`, `A07_PASS` y `A10_PASS`. Con reloj controlado se obtuvo 06:00 `ENTRADA_PENDIENTE`, 06:21 `ENTRADA_VENCIDA`, 07:00 `POSIBLE_FALTA` junto a `WINDOW_OPEN` y `PENDING_SYNC_COMPLETION` sin crear/alterar Level 2; luego la entrada original 06:10 fue reconocida, conservó UUID/timestamps y su replay devolvió `ALREADY_RECEIVED` sin duplicado. Readback confirmó política, horario, J1/J2, telemetría/Level 2 y ausencia de FALTA o decisión humana sin cambios por el escenario T06; cleanup confirmó instancia eliminada.
- **Límites:** sólo MariaDB sintética y desechable; no E2E global, migración operativa, Portal3, Lector, Plesk, PREPROD, commit ni push.
- **Archivos:** `modelo/v2/journey/AutomaticLatenessClassifier.php`, adenda M11 de estados temporales, runner/test batch M11/M06, helper de reloj y este changelog.

## 2026-12-03 — M11 temporary attendance status (isolated implementation)
- **Activity:** `M11_AUTOMATIC_ATTENDANCE_STATUS_IMPLEMENTATION_V1.0`; owner clarified that lateness tolerance and punch-incidence deadline are independent station-versioned settings.
- **Policy:** The existing API policy writer now accepts and reads optional `possible_absence_threshold_minutes`; a supplied value must be strictly greater than that station version's `retardo_tolerance_minutes`. Omitted historical values remain `NULL`. `incidence_deadline_days`, the configured early-entry rule, the M11 ACL, prospective versioning, idempotency, and append-only policy writes are preserved. The batch selects the policy for the authorized effective workplace (including coverage destination) and local work date and does not write policy data.
- **Temporal result:** The existing batch now persists `estado_entrada_temporal` independently from M06 decision state, automatic lateness, and Level 2 confidence. `POSIBLE_FALTA` requires a configured threshold and an unambiguous current J1 state, but not definitive Level 2; coverage confidence is preserved separately. It never creates an M06 FALTA or human decision. No time-cycle timestamp is added to the evaluation fingerprint.
- **Schema/contract:** Added `migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql` with nullable policy/evaluation fields and a threshold-greater-than-tolerance check; no table, backfill, historical rewrite, operational migration, or policy bulk update. Added the owner-authorized M11 status/read-projection addendum; Architecture Freeze and base contracts are unchanged.
- **Validation:** Policy/configuration 22/22; classifier/migration 26/26; isolated M11/M06 batch (including A05-A10, two distinct workplace policies, unchanged policy snapshots, future-version selection, and invalid-threshold DB rejection) previously PASS. T06 is rerun under the controlled clock for 06:00, 06:21, 07:00 and late-punch recovery; see the following T06 entry for its exact result. The contractual current-result SQL projection executed against the isolated schema. MariaDB 10.11.19 compatibility was not tested because that server/image is unavailable locally. PHP lint, shell syntax, and `git diff --check` are run for this closure.
- **Boundary:** No PREPROD/production database, operational policy, Portal3 source, Lector source, Plesk configuration, deployment, commit, or push was changed. MariaDB 10.11.19 compatibility remains unverified; do not treat all T01-T12 as closed.
- **Files:** `modelo/v2/AttendancePolicyV2Controller.php`, `modelo/v2/journey/AutomaticLatenessClassifier.php`, `migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql`, `docs/v2/CHECADOR_V2_M11_AUTOMATIC_ATTENDANCE_STATUS_ADDENDUM_V1.0.md`, affected M11 runners/tests, and this changelog.

## 2026-12-03 — Batch reconcilia cambios M06 autorizados
- **Actividad:** `API_RECONCILIADOR_ADMINISTRATIVO_FASE_1`.
- **Cambios:** El ciclo batch canónico detecta contexto M06 autorizado nuevo o previamente vinculado que dejó de estar vigente y ejecuta `AdministrativeEvaluationService` bajo el lock existente del trabajador. La evaluación activa el gate humano de FALTA y conserva FALTA y decisiones humanas efectivas. Las evaluaciones append-only reutilizan contexto vigente y encadenan una huella nueva cuando la misma huella solo existe en historia anterior. No se modifican el maestro ni las revisiones M06.
- **Validación:** Runner batch MariaDB 11.8.8 aislada verificó una aplicación M06 activa, repetición sin revisión adicional, revocación sin borrar la aplicación histórica y evaluación efectiva sin vínculo revocado; regresión batch M11 PASS. Clasificador/migración 26/26; plan batch Level 2 37/37; plan de evaluación 21/21; posiciones 12/12; huellas 4/4. E2E global Portal3 publicado exit 0, `STRICT_E2E_ASSERTIONS failures=[]`, con aplicación APPLIED y replay reutilizado. PHP lint y `git diff --check` PASS.
- **Cobertura administrativa:** La validación integrada ahora incluye A05 (huella histórica), A06 (decisión humana), A07 (jornada sin entrada con gate humano de FALTA activo) y A10 (snapshots de integridad antes/después). A01–A04 y A08–A09 conservan su evidencia previamente aprobada; no se repitieron individualmente en este cierre. Sin migraciones operativas, PREPROD ni despliegue.
- **Archivos:** `modelo/v2/journey/AdministrativeEvaluationService.php`, `scripts/journey_batch_runtime.php`, `tests/v2_m11_lateness_batch_mariadb_tests.php`, este changelog.

## 2026-11-30 — Governed punch ingestion atomicity
- Owner decision: reject unregistered device generations with HTTP 400 before persisting a new raw punch or Level 2 metadata; retain the event identity for a later authorized retry.
- The governed ingestion path now locks the registered generation and commits or rolls back raw punch and sidecar on the same connection. Existing Level 1 ingestion and historical records remain unchanged.
- Added a versioned clarification and focused synthetic T09 regressions. The isolated runner passed unregistered generation, retry, cross-station device/generation checks, sequence collision and injected sidecar-failure rollback. Two independent HTTP connections were observed simultaneously executing the locked generation query; retry and sequence-collision races finished without duplicate rows. T07, 27 temporal Level 2 checks and the corrected telemetry suite (18/18) passed. Real Lector implementation compatibility remains pending.
- No production migrations, operational database writes, deployments, commits or pushes.

## 2026-11-28 — Level 2 temporal generation scope correction
- **Activity:** `LEVEL2_TEMPORAL_GENERATION_SCOPE_CORRECTION_V1`.
- **Root cause:** The relevant-generation query joined every station-assigned device to every generation and ignored generation registry timestamps. The evaluator then queried each generation's telemetry over the entire global window, allowing generations closed before the window to affect coverage and allowing responsibility outside a device's station assignment to be attributed.
- **Correction:** Relevant generations now carry clipped responsibility intervals from the intersection of the requested UTC window, half-open station-assignment history, and API-observed generation registry interval. Telemetry, heartbeat continuity, health signals, and time attribution are evaluated only inside those intervals. Assignment overlap, registry gaps/overlaps, invalid interval state, and generations registered after the window that could indicate an offline successor are recorded as scope issues and prevent a positive claim. Clean generation boundaries remain explicit in the persisted evidence; delivery is still evaluated independently for each generation. The HTTP result shape, coverage policy, five health signals, and schema are unchanged.
- **Timestamp limitation:** `registrado_at_utc` and `cerrado_at_utc` are API-observed registry boundaries, not device-local capture-start/stop timestamps. The implementation does not treat either as proof of local creation time. Assigned time before the first registered generation, or a later registered successor that could have been created offline during the window, makes the scope unresolved and cannot produce `VERIFIED`. No new schema or contract was added.
- **Batch compatibility:** The persisted relevant-generation evidence now contains the scope intervals, assignment IDs, explicit reset transitions, scope issues, and registry-boundary basis. `shouldEvaluateLevel2()` compares that complete canonical set, so legacy generation-only rows or changed interval boundaries trigger an append-only reevaluation; unchanged evidence remains reusable. Historical evaluation rows are never updated or deleted.
- **Validation:** Focused temporal-scope runner T01–T12: 21/21 PASS against a fresh R3-B MariaDB 11.8.8 instance with `--skip-networking`, Unix socket, port 0, and synthetic schemas only. Existing Level 2 server API regression: 16/16 PASS. Batch Level 2 regression: 34/34 PASS. PHP lint and `git diff --check` PASS. An initial regression attempt exposed a synthetic fixture timestamp placed before its generation existed; the fixture was corrected and the clean rerun passed.
- **Files:** `modelo/v2/Level2ServerService.php`, `scripts/JourneyBatchProcessor.php`, `tests/v2_level2_temporal_generation_scope_mariadb_tests.php`, `tests/v2_level2_server_api_tests.php`, `tests/v2_journey_batch_level2_tests.php`, this changelog.
- **Boundaries:** Only synthetic isolated schemas were written. No Fedora `bd_admongas`, PREPROD, production, DDL migration outside the ephemeral test instance, contract, Architecture Freeze, Portal3, Lector, Plesk, staging, commit, push, or deployment was changed. The seven pre-existing untracked SQL/proposal drafts were preserved.

## 2026-11-28 — R3-B destructive test isolation guards
- **Activity:** `CHECADOR_V2_R3B_DESTRUCTIVE_TEST_ISOLATION`.
- **Changes:** Added `tests/test_mariadb_isolation_guard.php`; batch MariaDB runners now require `CHECADOR_DESTRUCTIVE_TESTS=1` and verify the exact private fixture socket, schema, Unix transport, datadir, MariaDB PID file/process arguments, `--skip-networking`, and `@@port=0`. The legacy `test_bootstrap_guard.php` now pins `BD.php` to localhost, the configured socket and the synthetic legacy schema before connecting, then verifies the same instance. T11/T12 derive the connection ID from the verified target connection before `KILL CONNECTION`; T17 checks child PID, runner path, cwd and inherited fixture identity before SIGKILL.
- **Tests/docs:** Added guard negative tests (4/4 PASS) and the reproducible DDL/setup/run/cleanup guide at `docs/testing/CHECADOR_V2_R3B_ISOLATED_MARIADB_TEST_PROCEDURE.md`. PHP syntax for affected runners and shell syntax pass. A real isolated T17 attempt connected to the verified instance and stopped before writes because the existing approved DDL does not define `op_rh_personal_localidad_version`; the synthetic instance was shut down and removed. Positive J1/J2/T11/T17 remain unverified.
- **Boundaries:** No application connector, J1/J2, Level 2, contracts, Architecture Freeze, Portal3, Lector, real DB, deployment artifact contents, gate, cron, stage, commit, or push changed. The release allowlist continues to exclude `tests/`.

## 2026-11-28 — R3-B schema dependency and validation closure
- **Activity:** `CHECADOR_V2_R3B_SCHEMA_DEPENDENCY_AND_VALIDATION_CLOSURE`.
- **Canonical schema source:** Added `tests/fixtures/op_rh_personal_localidad_version.sql`, a test-only reproduction of `WorkerWorkplaceAssignmentVersionsMigration::up()` from the read-only Portal3 source `scripts/migrate_worker_workplace_assignment_versions.php` at `DepAdmonGas/Portal3@d72aaa88f737f2ddd7cea8906b3d54c5ed652c7a`. No Portal3 file or product migration was changed. New schema assertions verify InnoDB/utf8mb4 collation, all column types/nullability/DATETIME(6), named indexes and order/uniqueness, worker/workplace/supersedes FKs and lineage, signed parent INT keys, and an initially empty fixture (20/20 PASS).
- **Missing dependency and setup:** T11/T17 additionally require M03/M04 assignment `tipo_asignacion` and template provenance columns. The reproducible procedure now includes the existing M03/M04 migration only for the two new synthetic schemas, and the M11 V1.1 SQL reference only after checking the three columns are absent. A new MariaDB 11.8.8 instance was initialized under a fresh private `/tmp/checador-batch-validation-*` root with Unix socket, `--skip-networking`, port 0, and a fixture-local `TMPDIR`. Both synthetic schemas were built from the documented DDL order. Parent keys and the membership schema were verified before populating fixtures.
- **Positive regressions:** J1 runtime 18/18 PASS. J2 runtime printed 14/14 grouped cases PASS (the groups cover its named C-series conditions; the runner reports 14 groups rather than 19 independent rows). T11 recovery PASS: the Level 2 row was visible after the verified connection cut, with zero shift/J1/J2 rows at failure; the next cycle reused Level 2 and produced one linked SCHEDULED/J1/J2 record at revision 1, and an additional cycle added no duplicate. T17 PASS on a clean fixture with 102 candidates: first page processed 100 and saved a cursor, the owned PHP process was SIGKILLed after validation, restart processed the remaining 2, and reconciliation preserved 102 shifts/J1/J2 rows without duplicates; SQL readback found 102 linked calculations, revision 1 across all rows, one Level 2 evaluation, no duplicate worker/locality/date shifts, all 102 worker locks free, and a completed checkpoint (`cursor=null`, cycle 2).
- **Negative regressions:** Existing 4/4 guard negatives remain PASS. Added six required rejection cases: incompatible datadir, invalid server identity, unapproved schema, nonzero TCP port, a connection from the other synthetic schema rejected before KILL and still alive, and a separately spawned harmless PHP PID rejected before signaling and still alive. The new runner reports 8/8 assertions including the two “decoy remained alive” checks; total rejected negative conditions are 10/10.
- **Harness hardening:** `assertConnection()` now delegates to the same identity validator `assertServerIdentity()` exercised by synthetic bad snapshots; no kill/signal action is part of that validator. The T17 runner now fails closed if its checkpoint directory already exists, preventing silent reuse after an interrupted run. T17 was invoked with an absolute runner path so its existing child identity check could verify `/proc` against the canonical script path. An earlier relative-path attempt failed closed before SIGKILL; its synthetic schema/checkpoint were reconstructed before the clean PASS.
- **Artifact and static checks:** Explicit-allowlist artifact generated locally under the temporary fixture: 95 entries, SHA-256 `f957c4bfecd2b02128a63f3ada5d75a2be495cffd5bb6bfd80d13e03643df712`; archive scan found no test runners, fixtures, SQL review files, sockets, logs, checkpoints, or Git metadata. PHP lint for affected/new files, shell syntax, tracked `git diff --check`, and explicit untracked-file whitespace checks pass. `Architecture Freeze` hash remains `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`; no test guard dependency is referenced from `index.php`, `modelo/`, or production CLI runtime.
- **Boundaries:** All DDL/DML and test writes were confined to the two synthetic schemas in the disposable offline MariaDB instance. No Fedora development, PREPROD, production, Portal3, Lector, Plesk, cron, deployment, staging, commit, or push action occurred. The synthetic instance and test artifacts are removed after final readback.

## 2026-11-28 — R3-A test web protection and release artifact preparation
- **Activity:** `CHECADOR_V2_R3A_TEST_WEB_PROTECTION`.
- **Changes:** Root `.htaccess` now denies requests under `/tests` before existing-file and front-controller rules; `tests/.htaccess` adds Apache 2.4 `Require all denied`. Added an explicit-allowlist artifact builder for the API runtime and the supported journey CLI files, plus a focused local HTTP test harness and Plesk verification checklist.
- **Artifact boundary:** Builder includes `index.php`, `.htaccess`, `modelo/`, and the four required production journey CLI/runtime files. It excludes test runners/fixtures, Git metadata, local credentials, unrelated scripts, migrations, drafts, docs, logs, sockets, and checkpoints. Artifact is created under `/tmp` by default, with a final archive listing and SHA256 manifest. No deployment occurred.
- **Validation:** Isolated loopback Apache test passed: `/tests`, `/tests/`, PHP/static files, nested paths, and mixed-case path all returned 403 without marker content; a local alias also exercised `tests/.htaccess` directly and returned 403. Canonical `/api/v2/punch-events` retained its HTTP 405 method-guard JSON. The working-tree artifact contains 95 entries, all 86 PHP files lint, the SHA256 manifest verifies, archive exclusions pass, and packaged CLI `--help` works. Rebuilding from the same source produced the same SHA-256. Tracked `git diff --check` and explicit untracked-file whitespace checks pass. These checks do not certify Plesk configuration.
- **Invariants:** No J1/J2, Level 2, database, contract, Architecture Freeze, Portal3, Lector, gate, cron, staging, commit, or push changes.

## 2026-11-23 — M06 API incidence writer cutover prepared on origin/work
- **Activity:** `CHECADOR_V2_M06_API_INCIDENCE_WRITER_CUTOVER`.
- **Authorization:** The owner approved the M06 full-lifecycle Portal3 SQL addendum. This source change prepares the API side only; it does not authorize Plesk deployment or claim that a live API runtime has been cut over.
- **Cutover:** The six administrative incidence POSTs now return HTTP 503 with stable code `M06_INCIDENCE_WRITES_DISABLED` in the API router before loading the mutating controller: create, create revision, resolve, authorize, reject, and revoke. The API GET incidence routes and administrative-evaluation routes retain their prior dispatch.
- **Contract:** Added the byte-identical approved M06 addendum copied from Portal3. Architecture Freeze V1.0, J1/J2, schema, and environment configuration were not changed.
- **Validation:** The isolated route regression invokes the real index router through PHP CGI for all six POSTs and verifies the HTTP 503 status and stable body. The router gate precedes controller dispatch, so no API database connection or incidence/audit mutation is reached. No operational API, MariaDB, or Plesk runtime was contacted.
- **Deployment:** Repository inspection found no GitHub Actions workflow or deployment manifest in `origin/work`; the documented deployment runbook describes manual server publication. Plesk-side Git hooks or external auto-deploy settings were not accessible and remain unverified. Do not publish this hard cutoff until that external deployment behavior is confirmed.

## 2026-11-19 — M04 station-template API writer cutover gate (default closed)
- **Activity:** `CHECADOR_V2_M04_API_STATION_TEMPLATE_WRITER_CUTOVER_GATE`.
- **Authorization:** The Portal3 owner approved the unified M04 SQL read/write agreement and explicitly requested local development closure before Portal3 SQL activation. No production deployment was authorized.
- **Change:** The `CHECADOR_M04_API_STATION_TEMPLATE_WRITES_ENABLED` gate now fails closed when unset, empty, false, or malformed. Only an explicit true opens station-scoped create, global-to-station customization, and immutable version append. The closed response remains HTTP 503 `M04_STATION_TEMPLATE_WRITES_DISABLED` before mutation. Template GETs, GLOBAL administration, M03 assignment routes, and other modules remain outside this gate.
- **Files:** `modelo/v2/shift/ShiftTemplateStationWriteCutover.php`, `tests/v2_m04_station_template_write_cutover_tests.php`, this changelog.
- **Validation:** M04 station-template cutover 10/10 PASS; customization contract 11/11 PASS; PHP syntax and `git diff --check` PASS. Tests are isolated/source-level; no authenticated API request or database mutation is claimed.
- **Boundary:** This is source-level/local preparation only. No server configuration, production, Plesk, API deployment, or database was changed.

- **Runtime cut procedure:** Set `CHECADOR_M04_API_STATION_TEMPLATE_WRITES_ENABLED=0` in the API runtime environment and reload/restart that runtime; an absent value also keeps station writes closed. Verify only this named flag in the runtime configuration or a restricted operational check—do not dump the environment or expose credentials. In an isolated authorized test runtime, submit create, station customization, and version requests with valid station authorization; each must return HTTP 503 `M04_STATION_TEMPLATE_WRITES_DISABLED`. Compare read-only snapshots of template, segment, lineage, and audit records before and after each rejection. GET routes and GLOBAL administration must remain available. This procedure documents verification; it does not change any runtime flag or deploy the API.

## 2026-11-19 — M04 station-template API writer cutover gate (historical initial behavior; superseded 2026-11-23)
- **Activity:** `CHECADOR_V2_M04_API_STATION_TEMPLATE_WRITER_CUTOVER_GATE`.
- **Authorization:** The owner explicitly requested a narrow API gate PR to prepare the controlled cut. The M04 addendum remains DRAFT and Architecture Freeze V1.0 is unchanged.
- **Historical change:** The initial gate allowed the old behavior when the flag was absent and required an explicit `0`/`false` to close station writes. This behavior was superseded on 2026-11-23: the current gate is closed when the flag is absent, empty, false, or malformed, and opens only on explicit true. Do not use this historical entry as the current runtime procedure.
- **Preserved:** `GLOBAL` template administration and its existing authorization, all GET catalog/detail endpoints, M03 assignment endpoints, other API modules, scopes, data, schema, migrations, and contracts. API authorization is evaluated before the cutover gate. No API writer was disabled in this PR, no environment flag was changed, and no deployment occurred.
- **Files:** `modelo/v2/shift/ShiftTemplateStationWriteCutover.php`, `modelo/v2/shift/ShiftSchedulingV2Controller.php`, `tests/v2_m04_station_template_write_cutover_tests.php`, this changelog.
- **Validation:** M04 station writer gate 10/10 PASS; existing station-template customization 11/11, scheduling write authorization 31/31, and Autolavado scope 19/19 PASS; PHP syntax PASS for controller, gate, and test. Test evidence is isolated/static; no authenticated API request or database mutation was performed.
- **Pending before coordinated cut:** Plesk MariaDB read-only schema/grants preflight, approval of the M04 addendum, API deployment with the station gate explicitly closed, verification that all three station mutation operations reject without mutation, then separate authorization to open Portal3 SQL writer gates.

# CHECADOR V2 API — CHANGELOG

## 2026-11-30 — HTTP Journey V1.1 gate preflight
- **Activity:** `API_HTTP_JOURNEY_PREFLIGHT_FINAL_FIX`; owner-approved HTTP behavior for `POST /api/v2/journeys/evaluate`.
- **Correction:** After authentication, authorization, effective schedule/policy resolution, and non-evaluable schedule handling, the controller checks the existing effective V1.1 policy resolver and canonical V1.1 persistence gate before Level 2 evaluation. A V1.1 request rejected by the closed HTTP gate now returns HTTP 409 `J1_V11_HTTP_PERSISTENCE_DISABLED` without creating Level 2 evaluations or journey/J1/J2 rows. Existing history is append-only and untouched.
- **Compatibility:** Historical V1.0 schedules retain the existing HTTP evaluation path; `UNSCHEDULED`/`UNKNOWN`, authentication and authorization responses remain unchanged. The CLI-only V1.1 persistence gate is unchanged. Architecture Freeze and frozen contracts were not edited; owner-approved clarification is recorded in `docs/v2/CHECADOR_V2_JOURNEY_HTTP_V11_GATE_CLARIFICATION_ADDENDUM_V1.0.md`.
- **Validation:** Focused F05 HTTP checks use isolated synthetic MariaDB and loopback HTTP; repeated authorized V1.1 rejection compares full database snapshots, and a historical V1.0 request verifies the existing successful path. Batch Level 2 regressions, PHP lint, and `git diff --check` are run for this change. No operational database, deployment, commit, or push.
- **Files:** `modelo/v2/journey/JourneyEvaluationV2Controller.php`, `tests/v2_level2_f05_http_comodines_tests.php`, this changelog, and the versioned clarification addendum.

## 2026-11-23 — Validate positive integer Level 2 device sequence
- **Activity:** `API_L2_DEVICE_SEQUENCE_VALIDATION_FIX` against the inspected `origin/work` baseline `8e7e6488ce5180526c9a50eb721f10684505e37b`; no branch switch, commit, or push.
- **Root cause and correction:** `IngestaPunchV2Controller` cast `device_sequence` to integer before validating it, allowing invalid JSON types, zero, negative values, and overflow conversion. It now accepts only a JSON integer greater than or equal to 1 and returns HTTP 400 `BAD_REQUEST` before raw persistence otherwise. Numeric strings are rejected, consistent with the Level 2 Lector contract's `integer` type.
- **Compatibility:** Level 1 remains accepted when both Level 2 fields are absent or both null. Supplying only one still returns HTTP 400. Authentication, idempotency, HMAC, worker resolution, and Level 2 linking behavior were not changed.
- **Files:** `modelo/v2/IngestaPunchV2Controller.php`; extended `tests/v2_l2_false_success_controller_integration_tests.php`; added `tests/run_v2_l2_sequence_validation_tests.sh`; this changelog.
- **Database:** Tests ran only in a rootless disposable MariaDB 10.11.19 container. Before migrations/fixtures, database name `bd_admongas_v2_test_20261002`, generated container hostname, loopback host/port, and MariaDB version were verified. Container and test data were removed by the runner. No access to `bd_admongas` or `bd_admongas_v2_preprod`.
- **Tests:** Focused HTTP/controller suite 51/51 PASS, including valid 1 and >1, invalid zero/negative/decimal/boolean/array/object/numeric text/invalid text/overflow with no raw or Level 2 metadata, absent/null Level 1, partial tuples, and exact idempotent retry. PHP syntax and runner shell syntax PASS; `git diff --check` PASS.
- **Observed pre-existing warning:** The isolated PHP server logs an `Undefined array key "processing_status"` warning at the existing success-response assembly (`IngestaPunchV2Controller.php:343` in the test tree). It did not fail assertions and was not changed in this sequence-validation scope.
- **Invariants:** Architecture Freeze V1.0, J1/J2, frozen contracts, schema/migrations, production, Plesk, Portal3, and database configuration unchanged.

## 2026-11-13 — Preproduction Auth 503 Sanitized Diagnostics
- **Activity:** `DIAGNOSTICO_FOCALIZADO_AUTH_503_PREPRODUCCION`.
- **Change:** Added internal error-log records at the existing authorization dependency catches. Records contain only a fixed stage label, root exception class, and SQLSTATE or numeric error code when available; exception messages, JWTs, credentials, SQL, parameters, user data, and request headers are excluded.
- **Response/security invariants:** Existing 503 mappings and response bodies, JWT validation, permissions, scope resolution, contracts, and database behavior are unchanged. No public diagnostic route was added.
- **Files:** `modelo/v2/Portal3JwtAuthHelper.php`, `modelo/v2/shift/ShiftSchedulingAuthorizationService.php`, `modelo/v2/shift/JourneyReadAuthorizationService.php`, this changelog.
- **Validation:** PHP lint PASS for all three runtime files; Journey read authorization 16/16 PASS; Shift Scheduling authorization 23/23 PASS; Effective Schedule Authorization 20/20 PASS; `git diff --check` PASS. Workplace timezone endpoint suite could not start because its local MariaDB connection failed before test execution (`mysqli_sql_exception`, `Unknown error while connecting`).
- **Pending:** An authenticated real PHP-FPM request is required to capture the runtime failure. `ROOT_CAUSE_CONFIRMED: NO`; no functional fix, production change, migration, or database change was made.

## 2026-11-05 — Shift Assignment Snapshot Pagination (development)
- **Activity:** `CHECADOR_V2_M03_FINAL_OPERATIONAL_UNBLOCK_APPROVED_V1`.
- **Approval:** The responsible owner approved the cross-project addendum SHA-256 `50f67f0468f9dfabb38bf7ea3d363f6ad7e618ee6d3a68cc6ce82393ebcc9385`; Portal3 and API copies remain byte-identical. Architecture Freeze and J1/J2 were not changed.
- **API:** Added snapshot-backed continuation to the existing assignment GET only when `pagination_mode=snapshot` is requested. The service binds tokens to the authenticated actor, authorized locality scope, filters, and membership fingerprint; it uses deterministic ordering, a five-minute absolute TTL, bounded InnoDB snapshot/member storage, sequential-page checks, and the approved fail-closed errors. Legacy consumers retain their prior response mode. Two additive migrations create the snapshot tables and add the approved lifecycle state column, with scoped rollback scripts.
- **Portal3:** M03 now reads all assignment pages sequentially, keeps the continuation token server-side, validates snapshot metadata and exact total count, rejects duplicates, and restarts once after snapshot expiry without mixing snapshots. Incomplete/error reads remain PARTIAL/UNAVAILABLE.
- **Validation:** API snapshot contract 10/10, assignment read-scope 25/25, response contract 6/6, scheduling authorization 23/23, replacement/audit 13/13; Portal3 snapshot reader 4/4, historical validity 27/27, schedule capture 38/38, access foundation 57/57, canonical route 7/7, UI quality gate 36/36 after updating two stale assertions to reflect native worker dropdowns and the removal of a duplicate M04 template editor. PHP lint passed. Authenticated local Chrome GETs for Encargado and Dirección returned HTTP 200; MariaDB readback showed 156 READY snapshots, 78 empty and 78 one-page snapshots (468 member records). The live dataset did not exercise a multi-page snapshot; Portal3 multi-page assembly and duplicate rejection were covered with transport mocks.
- **Membership gate:** No baseline import or schedule write was performed. A read-only current-roster query confirmed the exact approved 41 IDs and no history, alongside 47 active Interlomas workers. The official preview requires an authenticated RH session and actor; no suitable session or preview route was available, so the authenticated preview/fingerprint gate was not satisfied. The 41 memberships remain unimported and M03 remains operationally blocked for those workers.
- **Invariants:** No ordinary-worker assignments, membership rows, M04 data, production, Lector, global POST gate, or shared implementation status were changed. The existing six versioned workers remained the only Encargado scheduling options. No commit or push.

## 2026-11-04 — M04 Global Template Station Customization (approval)
- User expressly approved the exact source addendum SHA-256 `96744a64edecbde0a63fa5c55756b44e56d03dabbd00e61f8c89acc443a1846b` as responsible owner for both Portal3 and API V2.
- Development-only implementation is authorized for immutable global-source lineage and unique station copies through the existing shift-template writer. Encargado remains station-scoped; Dirección remains read-only.
- Architecture Freeze V1.0 and J1/J2 remain unchanged. No assignments or global source templates are authorized for mutation.

## 2026-11-03 — M11 Administrative Device Inventory Read (development only)
- **Activity:** `CHECADOR_V2_M11_CROSS_APPROVAL_AND_IMPLEMENTATION_V1`.
- **Approval:** Cross-project owner approval for the identical addendum in Portal3 and API V2; approved source SHA-256 `2308c7f39378699822bab2d583193bdfac0246a97f1c1948ec5771458546a639`. Current reconciled copies: `a2f0ad3980032bd992e9aade2aea5f51c9cf141027e7cde64a3d130506f36eb6`.
- **API:** Added development-only `GET /api/v2/administrative-devices`. It validates delegated Portal3 JWT, dedicated read grant, current station scope, verified `numlista` locality mapping, and returns a bounded read-only projection with explicit completeness. Persisted status and telemetry receipt remain separate; no online/offline inference or device secrets/payload are returned.
- **ACL:** Applied only `checador-v2-dispositivos.leer` position grants for positions 6 and 13 in `bd_admongas`; no DDL or broad permissions. Out-of-scope explicit locality was verified as HTTP 403 with no rows.
- **Readback:** Real API read using `bd_admongas`: profile 33/position 6 returned 2 Interlomas records; profile 19/position 13 returned 3 records in authorized scope, both COMPLETE. Projection regression 11/11 PASS.
- **Excluded:** No device writes, assignment changes, credentials, telemetry, schema, production, global POST gate, Architecture Freeze, J1/J2, Lector, commit, or push.

## 2026-11-02 — M05 Station-Scoped Journey Observation Read Authorization
- **Activity:** `CHECADOR_V2_M05_STATION_JOURNEYS_READ_AUTHORIZED_V1`
- **Contract:** Added the byte-identical local-development companion `docs/v2/CHECADOR_V2_M05_JOURNEY_READ_AUTHORIZATION_ADDENDUM_V1.0.md`. It defines `checador.jornadas.leer` for only the raw observation GET and station timezone GET used by M05. Architecture Freeze, base read contracts, Lector, Journey evaluation, snapshots, and writes remain unchanged.
- **API:** Added `JourneyReadAuthorizationService`; raw PunchEvent reads may fall back to the narrow grant only after JWT validation and only when the existing Biometrics denial is functional-permission-only. The timezone GET also recognizes the narrow grant after existing Biometrics and Shift Scheduling paths. Both enforce the existing active station resolver and requested locality scope. No other route recognizes the permission.
- **Development ACL:** Added an idempotent position-6 grant and exact-source revocation migration. Position 13 receives no new grant and retains its existing Biometrics read path. No user, write, device, snapshot, Journey evaluation, production, or data grant was added.
- **Validation:** API authorization suite 16/16, SEC-L03 JWT regression 34/34, Portal3 M05 transport integration 7/7, GET-side-effect guard 13/13, Portal3 UI Quality Gate 36/36, and read-only Chrome E2E 2/2 across Encargado and Dirección. Foreign station, empty scope, malformed scope, and missing/overridden permission negatives pass in isolated authorization tests. No Journey POST or snapshot request occurred.
- **Invariants:** Global POST gate, schedule-specific gate, P0 GET guard, 89 source punch UUIDs, and QA assignment records remain unchanged. No commit or push.

## 2026-11-02 — Persisted Audit Timestamps for Shift Assignment Creation (M03)
- **Activity:** `CHECADOR_V2_M03_FIRST_REAL_ASSIGNMENT_E2E_V1`
- **API response:** `POST /api/v2/shift-assignments` now returns the actual persisted `creado_at` and `registrado_at_utc` values for new rows and exact-match replay responses. New-row timestamps are read back inside the transaction; missing values fail closed. Existing response fields and HTTP 201 success status are preserved.
- **Portal3:** The assignment handler accepts success only for API HTTP 201 with both timestamp values in the required format, then confirms the record by API readback before displaying success. The `Idempotency-Key` request header is still not consumed by the API; the existing exact-match/row-lock duplicate path is distinct from header idempotency.
- **Verification:** One authorized local QA assignment (worker 1004, Interlomas 1, template 3/version 1, 2026-11-03) was created through authenticated Portal3 and verified by API readback, MariaDB SELECT, and post-reload Chrome. Exact duplicate replay did not add a row; cross-station tampering was rejected before API write. See Activity Ledger Entry 055 for precise record, timestamps, browser evidence, test results, and limitations.
- **Tests:** Portal3 M03 capture regression 24/24 PASS; API assignment read scope 25/25, scheduling authorization 23/23, and source-only response contract 6/6 PASS. The DB-backed API runtime suite was not run because a safe isolated test DB is unavailable. The generic schedule-write authorization static suite remains 18 PASS / 6 FAIL from older assertions expecting broad permissions; it was not altered here. UI Quality Gate: 36 PASS / 0 FAIL / 1 BLOCKED, with separate authenticated Chrome verification completed.
- **Scope / invariants:** Development-only `bd_admongas`; no Journey evaluation, payroll result, template change, membership change, unrelated-module POST, raw-punch change, production, Lector, contract, schema, or Architecture Freeze change. The assignment is QA evidence, not an official labor schedule. Human visual approval remains pending. No commit or push.

## 2026-11-02 — Authorized Legacy Shift Template Bootstrap (M03)
- **Activity:** `CHECADOR_V2_M03_AUTHORIZED_TEMPLATE_BOOTSTRAP_EXECUTION_V1`
- **Authorization:** The owner approved an identical §7 exception in the Portal3/API Shift Scheduling Authorization Addendum for a development-only, CLI-only initial catalog bootstrap. The addendum copies have SHA-256 `09ec77ee0ff76279df48f3efb04579cbd15f9f625230de5bc7c99a7884717f40`. No HTTP authorization, role, user grant, normal template-admin requirement, or Architecture Freeze changed.
- **Source:** Interlomas legacy catalog revalidated at 17 rows: 15 positive-duration entries, 12 unique time pairs, and zero-duration `VACACIONES`/`INCAPACIDAD` excluded. Duplicate legacy intervals were consolidated by deterministic key and their source references/hashes retained.
- **Bootstrap:** Added `scripts/bootstrap_legacy_shift_templates.php`, default preview and explicit `--apply`, restricted to CLI + `APP_ENV=dev` + verified local `bd_admongas`; includes transaction, named lock, deterministic keys, exact-match idempotency, fail-on-conflict/no-overwrite, and provenance manifest. Created 12 V2 templates and 12 work segments (two distinct overnight pairs). No assignments, rest days, memberships, or work-validity dates were created.
- **Readback:** MariaDB `bd_admongas` confirmed 12 templates, 12 segments, zero assignments, 89 raw punch rows and 89 distinct original UUIDs. Two subsequent apply runs created zero records and matched all 12 definitions with no conflicts. `docs/status/CHECADOR_V2_M03_LEGACY_TEMPLATE_BOOTSTRAP_MANIFEST.json` records source references, normalized definitions, IDs, and run outcomes.
- **Portal3:** Weekly schedule catalog now reads existing template versions, displays segment hours/overnight offsets, and offers the catalog to the station manager without template-admin capability. Chrome Playwright passed for Encargado ID 33 and Dirección ID 19, including 46 workers, 12 templates, and responsive widths 1440/1024/768/375. Encargado selected a night template without submitting; Dirección remained read-only. No template or assignment mutation was submitted; the E2E guard allows only the existing module-context selection POST, if emitted.
- **Validation:** Bootstrap helper 14/14; Shift Scheduling authorization 23/23; assignment read-scope 25/25; membership coverage 8/8; Portal M03 regression 21/21; Portal UI Quality Gate 36/36; both authenticated browser profiles 1/1 PASS. PHP/Node syntax checks PASS.
- **Invariants:** Global API POST gate remains off; schedule-only development gate and ACL unchanged; no global template-admin grant, worker assignment, canonical Journey/Nómina/punch modification, production change, Lector change, schema change, commit, or push. Human visual approval remains pending. Individual scheduling still requires its own authorized worker/turn/date selection.

## 2026-11-02 — Station-Scoped Weekly Schedule Authorization and Assignment Lifecycle
- **Activity:** `CHECADOR_V2_M03_STATION_SCHEDULING_AUTHORIZED_IMPLEMENTATION_V1`
- **Authorization:** Explicit user approval for this local-development slice, including a narrow Shift Scheduling permission addendum and development-only permission grants. No approval inferred for production, Lector, API Block B, J2, M07, or general Biometricos access.
- **Contract:** Added `docs/v2/CHECADOR_V2_SHIFT_SCHEDULING_AUTHORIZATION_ADDENDUM_V1.0.md` (SHA-256 `c717482d5402a3d41d7fe9d932f39d0722a67bdd6a26bfa65c018ec0162c2253`), byte-identical to the Portal3 companion. It separates schedule read, schedule edit, and global template administration. Position 6 reads/edits only its own mapped station; position 13 reads its authorized active station set; template catalog writes require the separate template-admin grant.
- **API changes:** Added `ShiftSchedulingAuthorizationService` and `ShiftWorkerMembershipService`; applied specific authorization and canonical locality scoping to Shift Scheduling reads/writes; added controlled assignment replace route; retained Block A fail-closed behavior; permitted explicit REST assignments without a template ID under the approved model. No new pagination contract or J2 runtime.
- **Development schema and grants:** Applied migrations `2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql` and `2026_11_02_000002_allow_explicit_day_off_assignments.sql` only to verified local `bd_admongas` development. Grants added only for position 6 schedule read/edit and position 13 schedule read. No template-admin grant. Readback after migration: zero templates and zero assignments, unchanged from preflight.
- **Verification:** API authorization 23/23, assignment read scope 25/25, membership interval 8/8; PHP syntax checks PASS. Portal3 authenticated read-only Playwright passed for Encargado ID 33 and Dirección ID 19. No write was attempted because the operational write gate is disabled and no RH-approved schedule data/template is available. No production data or canonical punch records changed.
- **Pending:** Real template and schedule writes/readback require RH-approved schedule details, a legitimately authorized global template administrator, and activation of the existing development write gate through its authorized process. Human visual acceptance remains pending.

## 2026-10-30 — Shift Assignment Read Scope Security Block A
- **Activity:** `CHECADOR_V2_SHIFT_API_SECURITY_BLOCK_A_V1`
- **Autorización:** Implementación autorizada explícitamente por el propietario sólo para el entorno de desarrollo y el Bloque A. Bloques B y C/J2 permanecen fuera de alcance.
- **Corrección:** `GET /api/v2/shift-assignments` conserva JWT Portal3 + `biometricos.leer` y consume el `authorized_stations` fresco del helper. La localidad explícita se rechaza con 403 si no pertenece al alcance; si se omite, el SQL filtra por todas y sólo las localidades autorizadas. El filtro `id_personal` es obligatorio y siempre se combina con el alcance de localidad. `fecha_referencia` ahora exige una fecha civil real `YYYY-MM-DD` y devuelve 400 si es inválida; al omitirse, conserva la consulta de historial limitada al alcance.
- **Compatibilidad:** La respuesta, aliases de consulta, semántica histórica sin fecha y límites existentes `page`/`per_page` se conservan. Sin cursor, revisión, `has_more`, paginación adicional, runtime J2, cambio ACL, API nueva, datos o migración.
- **Archivos de la actividad:** `modelo/v2/shift/ShiftSchedulingV2Controller.php`, `modelo/v2/shift/ShiftAssignmentService.php`, `tests/v2_shift_assignment_read_scope_tests.php`, actualización de llamada en `tests/v2_shift_scheduling_runtime_tests.php`.
- **Pruebas:** 24/24 de alcance con SQLite en memoria; Effective Schedule Authorization 20/20; Schedule Write Authorization 24/24; SEC-L03 JWT/ACL con mocks 34/34; PHP lint y `git diff --check` PASS. Las pruebas Shift Scheduling y mapeo canónico que requieren conexión MariaDB no se ejecutaron: configuración local de base de datos ausente; no se consultaron bases ni se ejecutaron escrituras.
- **Gobierno e invariantes:** Architecture Freeze y contratos congelados sin cambios; los hallazgos permanecen dentro de V2.7 hardening y la autorización de desarrollo del Bloque A. Sin llamadas API, escrituras canónicas, Lector, cambios de Portal3, commit o push. Los cambios preexistentes del worktree se conservaron.

## 2026-10-27 — Local QA Authentication and Real Ingestion Closure
- **Activity:** `CHECADOR_V2_LOCAL_AUTH_AND_REAL_QA_INGESTION`
- **Estado:** API_LOCAL_INGESTION_PASS; Portal3 authenticated reads await Portal3-local secret configuration and authorized user context.
- **Cambios:** `modelo/v2/IngestaPunchV2Controller.php` now returns the stored `recibido_at_utc` on an idempotent retry, matching the ingestion contract. Local-only `.env.qa.local` stores a QA JWT verifier key and distinct mandatory raw-punch HMAC key; `.qa-local-fixtures.json` records synthetic fixture identifiers. Both files are ignored by local Git exclude and mode 0600.
- **Fixtures:** Local `bd_admongas` only: two clearly labeled synthetic workers, one QA device on existing station 1, an active credential, identity mappings, generation, and effective station assignment. Three events were inserted through `POST /api/v2/punch-events`; no raw punch was inserted manually and no schema or permission change was made.
- **Verificación:** Three persisted events returned HTTP 201, mapped to synthetic workers and station 1, each integrity-sealed; identical retry returned HTTP 200 `ALREADY_RECEIVED` and the original receive timestamp; divergent payload returned HTTP 409 `IDEMPOTENCY_CONFLICT`. Raw event count/UUID uniqueness is now 77/77; the 74 pre-existing records retain their prior SHA-256 aggregate `f321572aeffa81a58dfc39a621c316882a2e5820097092f6d7a08c126407e2c8`. PHP lint PASS. Four protected read routes returned 401 without JWT as expected.
- **Pendiente:** Portal3 must set `CHECADOR_API_BASE_URL=http://127.0.0.1:8081/` and configure `CHECADOR_API_JWT_SECRET` to match API `JWT_SECRET` through the private local secret channel. A legitimate Portal3 access token and an active user with `biometricos.leer` scoped to workplace 1 are required to verify data reads; no token was fabricated. No Portal3 repository, production, Plesk, contracts, commits, or push were changed.

## 2026-10-27 — Preproduction Level 2 Coverage Release Package
- **Activity:** `CHECADOR_V2_LEVEL2_COVERAGE_PREPROD_SURGICAL_RELEASE_V1`
- **Estado:** PACKAGE_PREPARED_AND_ISOLATED_VERIFIED; not deployed.
- **Base exacta:** Reconstruida desde `deployment/preprod/release_telemetry_20261027/Level2ServerService.php`; SHA-256 de entrada verificado `76283fcfdbb784e2683274c91b93af12a2c2522e8f66e19ac678daa83c02304b`.
- **Parche/resultado:** `deployment/preprod/2026-10-27_level2_coverage.patch` cambia exclusivamente `evaluarVentanaNivel2()`. Archivo final SHA-256 `2762093a56acec2cad4a1830df51ffe2aa14c51bac47b55338b8eff0dd3457c5`; ZIP `deployment/preprod/release_coverage_20261027.zip` SHA-256 `4f59505298ad72d14bf22cf43957ff8aa030d04a774bfff38991f96c26005577`.
- **Comportamiento:** Evalúa las cinco señales booleanas congeladas V1.1 desde `payload_json` persistido; `capture_worker_alive` no sustituye `capture_thread_alive`. Evidencia ausente/malformada, falta de telemetría o ventanas inválidas/futuras no producen `VERIFIED`; señales falsas, gaps de secuencia y brechas de heartbeat se clasifican `INCOMPLETE`; reloj desconocido/no sincronizado o fuera de tolerancia no produce atribución `VERIFIED`.
- **Dependencias:** Columnas y políticas existentes de telemetría/Level 2 del esquema documentado; ninguna columna, servicio o endpoint nuevo; ningún cambio de controlador, grants o migración.
- **Pruebas:** Contra el archivo reconstruido y parcheado en MariaDB desechable: cobertura 18/18 PASS, persistencia append-only 12/12 PASS, PHP lint y `git diff --check` PASS. La suite API Level 2 existente también pasó 16/16 en el runner local. Contenedor desechable eliminado. La telemetría append-only queda intacta en el archivo final.
- **Paquete:** ZIP contiene sólo `Level2ServerService.php`, `MANIFEST.sha256` y `README-INSTALL-ROLLBACK.md`; se verificó su contenido. La ruta de instalación, preflight del controlador y reversión están documentados. La presencia del controlador en Plesk no se comprobó.
- **Invariantes:** Sin Plesk, bases reales, cambios de esquema, contratos, Lector, permisos, despliegue, commit o push.

## 2026-10-27 — Level 2 Canonical Health Coverage Regression
- **Activity:** `CHECADOR_V2_LEVEL2_HEALTH_COVERAGE_IMPLEMENTATION_V1`
- **Estado:** FOCUSED_LOCAL_VERIFICATION_PASS; this does not certify a full daily coverage journey.
- **Implementación revisada:** `Level2ServerService::evaluarVentanaNivel2()` consumes persisted `payload_json`, requires boolean `application_running`, `sdk_initialized`, `sensor_connected`, `capture_thread_alive`, and `queue_writable`, and classifies known false evidence as `INCOMPLETE`. Missing or malformed evidence remains `UNKNOWN`. The V1.0 example field `capture_worker_alive` is not accepted as a substitute for frozen V1.1 `capture_thread_alive`; frozen documents were not edited.
- **Validación:** The active coverage policy governs heartbeat gap, telemetry continuity, and client/server time tolerance; explicit non-SYNCED/unknown clock quality cannot yield `VERIFIED`. Invalid, reversed, and open future windows fail closed. No health state is inferred from absent telemetry.
- **Archivos de esta actividad:** `tests/v2_level2_telemetry_coverage_runtime_tests.php` extended with individual false-signal cases for all five signals, sensor+thread failure, alias mismatch, non-boolean values, UNSYNCED clock, and malformed/reversed windows; this changelog updated. Runtime evaluator code was already present in the preserved local worktree and required no change in this activity.
- **Pruebas:** Isolated MariaDB — Level 2 server API 16/16 PASS; telemetry coverage 17/17 PASS; append-only regressions 12/12 PASS; PHP lint and `git diff --check` PASS. Disposable DB/container removed.
- **Invariantes:** No real DB, Plesk, Lector, or contract changes; no deployment, commit, or push. The earlier full-day coverage limitation remains separate from these focused evaluator tests.

## 2026-10-27 — Preproduction Telemetry Release Package
- **Activity:** `CHECADOR_V2_API_PREPROD_TELEMETRY_RELEASE_PACKAGE_V1`
- **Estado:** PACKAGE_READY_FOR_MANUAL_TRANSFER_AFTER_APPROVAL; not deployed.
- **Contenido:** `deployment/preprod/release_telemetry_20261027.zip` contains only the final `Level2ServerService.php`, `MANIFEST.sha256`, and `README-INSTALL-ROLLBACK.md`.
- **Hashes:** ZIP SHA-256 `191f5e32fc7ef118ddfbbd5acbe6d752642629173ae60b9bc4951aeb0698ef00`; packaged PHP SHA-256 `76283fcfdbb784e2683274c91b93af12a2c2522e8f66e19ac678daa83c02304b`; Plesk baseline SHA-256 `97e02f789b0cbde0f7bfb316b1e23a27ad1257468c544ab1fb31348f06f72a56`.
- **Validación:** Patch reaplicado a copia limpia del baseline; salida coincide con SHA esperado. PHP lint del archivo empaquetado PASS. Prueba focalizada contra el archivo final: 12/12 PASS; regresiones Level 2 API 16/16 y cobertura 11/11 PASS; diff check PASS. ZIP inspeccionado: tres entradas previstas, sin credenciales, configuración privada ni bases de datos.
- **Invariantes:** Archivo Fedora no sobrescrito; ningún acceso a Plesk o bases reales; sin cambios a las cinco señales, cobertura, contratos o esquema; sin despliegue, commit o push.

## 2026-10-27 — Plesk Level 2 Telemetry Surgical Release Comparison
- **Activity:** `CHECADOR_V2_API_PREPROD_SURGICAL_RELEASE_COMPARISON_V1`
- **Estado:** PATCH_REVIEW_PACKAGE_READY; not deployed.
- **Baseline:** User-provided Plesk `Level2ServerService.php` SHA-256 `97e02f789b0cbde0f7bfb316b1e23a27ad1257468c544ab1fb31348f06f72a56` verified. Fedora corrected service SHA-256 `2f5834564052a1c1ff76f88fecc3af6cc48d8ee61ab404c0a5bc4bdf18bfb3bb`; surgical Plesk-based output SHA-256 `76283fcfdbb784e2683274c91b93af12a2c2522e8f66e19ac678daa83c02304b`.
- **Patch:** `deployment/preprod/2026-10-27_level2_telemetry_append_only.patch` changes only `registrarTelemetria()` and adds payload normalization. `tests/run_v2_level2_preprod_patch_tests.sh` verifies source/output hashes and applies/tests a temporary copy without replacing the Fedora service.
- **Alcance:** Removes the `ON DUPLICATE KEY UPDATE` requirement; preserves append-only semantics, canonical sequence uniqueness, exact payload/timestamp collision checks, idempotent retry, concurrency handling, and original server receipt. No schema, grant, controller, or frozen contract changes.
- **Diferencias excluidas:** Fedora historical station resolver and `evaluarVentanaNivel2()` health/coverage corrections were not included. The V1.1 frozen contract uses `capture_thread_alive`, while the V1.0 approved wire handoff example says `capture_worker_alive`; recorded as `API_CONTRACT_CONFLICT` for separate governance resolution.
- **Pruebas:** Exact Plesk-based patched service: append-only focused 12/12 PASS (including account without UPDATE); existing Level 2 API 16/16 PASS; telemetry coverage 11/11 PASS; loopback controller response mapping 201/200/409 PASS; PHP lint and `git diff --check` PASS. Disposable rootless MariaDB removed.
- **Liberación:** One service file is the proposed deployment artifact, but verify the live target hash and unique sequence index read-only before release. Back up and record the live target hash; rollback by restoring that exact copy. No Plesk access, real DB access, deployment, commit, or push occurred.

## 2026-10-27 — Level 2 Telemetry Append-Only HTTP 500 Fix
- **Activity:** `CHECADOR_V2_LEVEL2_TELEMETRY_APPEND_ONLY_HTTP500_FIX_V1`
- **Estado:** `LEVEL2_TELEMETRY_APPEND_ONLY_FIX_VERIFIED` en runtime local aislado; sin despliegue de preproducción.
- **Causa confirmada:** El log de Plesk proporcionado para esta actividad identifica `mysqli_sql_exception` por privilegio `UPDATE` denegado durante la preparación del upsert en `op_rh_v2_dispositivo_telemetria`. La implementación local ya estaba cambiada a `INSERT` puro, eliminando la dependencia de `UPDATE`; se verificó contra el DDL vigente, cuya clave única es `(id_dispositivo, device_generation, telemetry_sequence)`.
- **Corrección y comportamiento:** Un conflicto de clave consulta la muestra existente y compara timestamp original, batería, estado de red, estado del reloj y payload con tipos estrictos, ignorando el nuevo `server_received_at_utc`. Objetos JSON equivalentes ignoran el orden de claves; diferencias de tipo o contenido producen `409 SEQUENCE_COLLISION`. La clave única sigue siendo la protección final ante concurrencia; sólo el error SQL 1062 puede entrar en la resolución idempotente.
- **Archivos:** Ajustado `modelo/v2/Level2ServerService.php`; creados `tests/v2_level2_telemetry_append_only_tests.php` y `tests/run_v2_level2_append_only_tests.sh`; actualizado este changelog. No se cambió el controlador ni el contrato.
- **Base de datos:** MariaDB 10.11 rootless en contenedor desechable, con migraciones existentes aplicadas sólo al esquema temporal y cuentas sintéticas para verificar permisos. No se accedió ni escribió `bd_admongas`, `bd_admongas_v2_preprod` ni Plesk.
- **Pruebas:** Level 2 Server API 16/16 PASS; cobertura de telemetría 11/11 PASS; regresiones append-only T1–T10 10/10 PASS; HTTP loopback 201/200/409 PASS; PHP lint y `git diff --check` PASS. Se verificaron inserción única, payload/timestamp divergentes, continuidad, concurrencia igual/divergente, recepción original inmutable y operación con SELECT/INSERT sin UPDATE.
- **Despliegue:** No ejecutado. La causa coincide con la evidencia Plesk suministrada; el origen desplegado aún debe compararse y el cambio requiere aprobación antes de modificar Plesk.
- **Invariantes:** Contratos y migraciones sin cambios; producción y preproducción sin modificaciones; sin commit ni push.

## 2026-10-27 — Level 2 Telemetry Health and Continuity Fail-Closed
- **Activity:** `CHECADOR_V2_LEVEL2_TELEMETRY_COVERAGE_POSITIVE_E2E_V1`
- **Estado:** `LEVEL2_COVERAGE_BLOCKED` for a full daily HTTP journey; telemetry evaluator corrections verified in isolated development.
- **Corrección:** Window evaluation now requires all five frozen capture-health booleans, honors `require_telemetry_continuity`, requires a known `SYNCED` client clock plus configured drift tolerance, and returns `UNKNOWN` for invalid or not-yet-closed windows. Known unhealthy signals, time gaps, and telemetry sequence gaps remain `INCOMPLETE`.
- **Ingesta:** Telemetry sequences must be positive JSON integers. Exact retries return `200 ALREADY_RECEIVED` without rewriting the original server receipt; conflicting reuse returns `409 SEQUENCE_COLLISION` and preserves the first sample.
- **Valores vigentes:** Default development policy row is 900 seconds maximum heartbeat gap and 300 seconds maximum client/server timestamp difference. These are database policy values, not numeric constants mandated by the frozen contract. The contract requires evaluation against the active versioned policy.
- **Pruebas:** Level 2 telemetry coverage 11/11 PASS; Level 2 server API 16/16 PASS; authenticated Level 2 read and station-scope regression 20/20 PASS; Journey Calculation runtime 14/14 PASS after fixtures generated evidence via the existing isolated server-receipt test seam. Real loopback HTTP accepted three current-time healthy samples and its persisted short window evaluated `VERIFIED`; a separate HTTP sequence gap evaluated `INCOMPLETE`; sequence zero returned HTTP 400. The full daily P1/P2-to-Portal3 route was not run because valid 24-hour coverage was unavailable in this execution.
- **Lector:** Source verification remains blocked because `/home/silvinol/Proyectos/Lector` contains no executable source repository; no readiness claim was made.
- **Invariantes:** Disposable MariaDB 11.8.8 container removed; no access or writes to `bd_admongas`; no production/Portal3/Lector changes; frozen contracts and schemas unchanged; no commits or push.

## 2026-10-26 — Canonical Workplace to Physical Station Resolution for P1/P2
- **Activity:** `CHECADOR_V2_DAILY_ATTENDANCE_PAIRING_INTEGRATION_V1`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT (isolated API/Portal3 E2E)
- **Corrección:** Journey requests and schedules retain canonical `op_rh_localidades.id`; Level 2 evidence and raw punches resolve through the unique `numlista` mapping to the active physical `tb_estaciones.id`. Missing or ambiguous mappings fail closed. The resolved physical station is included in the P1 execution fingerprint so an earlier result from the mismatched ID space is not reused.
- **Compatibilidad:** Request/response shapes, pairing allocation rules, P1/P2 contracts, schemas, and Architecture Freeze were not changed.
- **Archivos:** Added `modelo/v2/WorkplacePhysicalStationResolver.php`; updated `modelo/v2/journey/JourneyEvaluationV2Controller.php`, `modelo/v2/journey/JourneyPairingService.php`, and P1/mapping regression tests.
- **Base de datos:** API/Portal3 E2E ran only against disposable MariaDB 11.8.8 loopback container databases. No access or writes to `bd_admongas`; no production or migration changes.
- **Pruebas:** Workplace mapping 3/3 PASS; P1 pairing runtime 16/16 PASS; authenticated API/Portal3 HTTP E2E 10/10 PASS. API returned two `EXACT_PAIR` segments and four ENTRY/EXIT roles; Level 2 source status remained `UNKNOWN`, so Portal3 displayed all four positions as `—` while preserving all four HMAC-valid source events. The API also returned `pairing.completeness_l2 = VERIFIED` without a stored Level 2 evaluation row; Portal3 requires the top-level source status to be `VERIFIED` as well and therefore fails closed. Encargado cross-station requests returned HTTP 403 in Portal3 and API.
- **Invariantes:** `CONTRACTS_MODIFIED: NO`; `SCHEMA_MODIFIED: NO`; `PRODUCTION_MODIFIED: NO`; `COMMITS_CREATED: NO`.

## 2026-10-26 — HTTP 409 Idempotency Contract Compatibility (V1)
- **Activity:** `CHECADOR_V2_HTTP_409_CONTRACT_COMPATIBILITY_FIX_V1`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Alinear exclusivamente la respuesta HTTP 409 de conflicto de idempotencia de `POST /api/v2/punch-events` con el cuerpo documentado en `docs/v2/PUNCH_EVENTS_INGESTION_API.md`.
- **Corrección:** La rama `IDEMPOTENCY_CONFLICT` devuelve ahora HTTP 409 y exactamente los campos `status_code`, `result`, `event_uuid` y `error`. Las respuestas HTTP 201 y 200 mantienen su comportamiento existente. No se modificó el contrato.
- **Compatibilidad del consumidor:** El directorio local Lector no contiene código fuente ejecutable ni es un repositorio Git; se revisaron la documentación de ingesta y la guía Level 2 disponible. Se conserva el código HTTP 409 y no se cambió el tratamiento de conflictos permanentes; validación del parser runtime del Lector pendiente de disponer de su código.
- **Archivos creados/modificados en esta actividad:** `modelo/v2/IngestaPunchV2Controller.php`; `tests/v2_real_ingestion_http_integration.php`; `docs/changelog/CHECADOR_V2_API_CHANGELOG.md`.
- **Base de datos:** MariaDB 10.11 en contenedor Podman rootless desechable; fixtures sintéticos únicamente. Scripts de migración existentes aplicados sólo al esquema temporal; `bd_admongas` sin escrituras ni migraciones.
- **Pruebas:** Integración HTTP y DB 25/25 PASS_REAL; reintento HTTP 200, conflicto HTTP 409 con JSON contractual exacto, evento y sello originales sin cambios; resolución histórica, HMAC, Level 2 e inmutabilidad conservados. Pruebas focalizadas de estación 14/14 PASS; regresión PIN de servicio/BD 62/62 PASS; PHP lint y `git diff --check` PASS.
- **Pendientes:** Prueba HTTP end-to-end del PIN temporal fuera del alcance de esta actividad; revisión del consumidor runtime Lector cuando su código esté disponible.
- **Invariantes:** `CONTRACTS_MODIFIED: NO`; `DATABASE_WRITES_BD_ADMONGAS: NO`; `PRODUCTION_MODIFIED: NO`; `COMMITS_CREATED: NO`.

## 2026-10-22 — Historical Schedule Resolution Fix (V8C_R1)
- **Activity:** `CHECADOR_V2_HISTORICAL_SCHEDULE_RESOLUTION_FIX_V8C_R1`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Corregir la resolución de horarios históricos en `modelo/v2/shift/ScheduleResolutionService.php` para permitir que Portal3 V8C consulte el horario efectivo de un colaborador en fechas pasadas dentro del intervalo de vigencia semiabierto `[valido_desde, valido_hasta)`.
- **Causa Raíz:** `ScheduleResolutionService::resolveSchedule` filtraba de forma estricta mediante `AND es_activo = 1`. Al cerrar o sustituir una asignación mediante `ShiftAssignmentService::closeAssignment`, el registro establece `valido_hasta = $closeDate` y `es_activo = 0`. Esto provocaba que cualquier consulta para fechas históricas dentro de su vigencia omitiera la asignación y retornara incorrectamente `UNSCHEDULED`.
- **Semántica Implementada:**
  - Intervalo semiabierto `[valido_desde, valido_hasta)`: `valido_desde` inclusive, `valido_hasta` exclusive (o NULL si indefinida).
  - Asignaciones históricas cerradas: resolubles para fechas $T$ que cumplan `valido_desde <= T < valido_hasta` aun cuando tengan `es_activo = 0`.
  - Asignaciones vigentes: resolubles para fechas $T$ que cumplan `es_activo = 1 AND valido_desde <= T AND (valido_hasta > T OR valido_hasta IS NULL)`.
  - Asignaciones revocadas / canceladas: con `es_activo = 0` y `valido_hasta IS NULL` o `valido_hasta <= valido_desde` nunca se resuelven.
  - Detección de ambigüedad / traslape: si existen múltiples asignaciones coincidentes para `(id_personal, id_estacion, dia_semana)` en la fecha $T$, la resolución falla cerrado emitiendo excepción `AMBIGUOUS_SCHEDULE_ASSIGNMENT` (409 Conflict en controlador) en lugar de elegir arbitrariamente con `LIMIT 1`.
- **Archivos Modificados:**
  - `modelo/v2/shift/ScheduleResolutionService.php`: Corregida la consulta SQL para soportar asignaciones cerradas e integrados chequeos de ambigüedad fail-closed.
  - `modelo/v2/shift/ShiftAssignmentService.php`: Añadido método de servicio `cancelAssignment(int $id)` y corregido el filtro temporal en `listAssignments` al proveer `fecha_referencia`.
  - `modelo/v2/shift/ShiftSchedulingV2Controller.php`: Soporte retrocompatible de parámetros de consulta (`workplace_id` / `id_estacion`, `date` / `fecha_local`, `reference_date` / `fecha_referencia`) y mapeo a HTTP 409 de `AMBIGUOUS_SCHEDULE_ASSIGNMENT`.
- **Pruebas:**
  - Creada suite focalizada: `tests/v2_historical_schedule_resolution_tests.php` con 13/13 pruebas exitosas (HIST-01 a HIST-13).
  - Regresión `tests/v2_shift_scheduling_runtime_tests.php`: 30/30 PASS.
  - Regresión `tests/v2_effective_schedule_authorization_runtime_tests.php`: 20/20 PASS.
  - Regresión `tests/v2_operational_authorization_policy_tests.php`: 15/15 PASS.
- **Invariantes:**
  - `DATABASE_MODIFIED: NO` (cero cambios DDL en MariaDB).
  - `PRODUCTION_MODIFIED: NO` (cero cambios en producción / preproducción).
  - `ARCHITECTURE_FREEZE_UNCHANGED: YES`.
  - Cruce de medianoche en turnos nocturnos (`dia_offset_fin = 1`) y Workplace Timezone Authority preservados 100%.

---

## 2026-10-14 — P3-H Event Classification Public Payload Contract Freeze V1.1
- **Activity:** `CHECADOR_V2_API_P3H_EVENT_CLASSIFICATION_CONTRACT_FREEZE_V1_1`
- **Estado:** CLOSED_FROZEN_OWNER_APPROVED
- **Objetivo:** Congelar formalmente la enmienda contractual V1.1 (`docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.1.md`) tras la aprobación explícita del Project Owner, corrigiendo de manera exclusiva la referencia errónea al endpoint de evaluación de jornada de V1.0.
- **Corrección de Endpoint:**
  - De: `GET /api/v2/journeys/on-demand` (erróneo en borrador V1.0)
  - A: `POST /api/v2/journeys/evaluate` (endpoint canónico e implementado en API y cliente Portal3).
- **Contrato Congelado:** `docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.1.md` (SHA-256: `df6b0bec7c6977cb0c12bf5409c8243528af145036474aa3adcf237b21f4711c`).
- **Reglas de Supersesión:**
  - V1.0 (`docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.0.md`, SHA-256: `c710165953f455352cf5675b7581a581be03a632a493e6a0c939276865d6658f`) permanece como evidencia histórica inmutable.
  - V1.1 supersede a V1.0 EXCLUSIVAMENTE en la referencia al endpoint del recurso de jornada.
  - Todas las demás semánticas de V1.0 (`pairing_role` [`ENTRY`, `EXIT`, `SURPLUS`, `UNMATCHED`], `segment_ordinal`, alcance de ambigüedad en segmento/jornada, soporte multi-segmento 3+ y 5+ marcaciones, prohibición de FALTA o SIN MARCACIÓN automáticas, y preservación de inmutabilidad) permanecen 100% idénticas e inalteradas.
- **Invariantes Arquitectónicas:**
  - Cero código de runtime modificado (`RUNTIME_FILES_MODIFIED = NONE`). El runtime de la API ya era correcto y congruente con los contratos canónicos de Journey (`POST /api/v2/journeys/evaluate`).
  - Cero rutas nuevas o alias (`NEW_API_ENDPOINT_REQUIRED = NO`, `RUNTIME_ROUTE_CHANGE_REQUIRED = NO`).
  - Cero mutaciones en base de datos (`DATABASE_MODIFIED = NO`).
  - Cero cambios de esquema (`SCHEMA_MODIFIED = NO`).
  - Cero cambios de ACL (`ACL_MODIFIED = NO`).
  - Pruebas no re-ejecutadas (`TESTS_RERUN = NO`).
- **Archivos Modificados:**
  - `docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.1.md` (congelado como `FROZEN_OWNER_APPROVED`).
  - `docs/changelog/CHECADOR_V2_API_CHANGELOG.md`
  - `docs/status/CHECADOR_V2_ACTIVITY_LEDGER.md` (Entrada 052)
  - `docs/status/CHECADOR_V2_CURRENT_STATUS.md`

---

## 2026-10-14 — P3-H Event Classification Public Payload Implementation
- **Activity:** `CHECADOR_V2_API_P3H_EVENT_CLASSIFICATION_PAYLOAD_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Implementar el enriquecimiento aditivo y retrocompatible de payload público para la clasificación de eventos evaluados en el límite Journey On-Demand (`POST /api/v2/journeys/evaluate`) conforme al contrato congelado `docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.0.md` (SHA-256: `c710165953f455352cf5675b7581a581be03a632a493e6a0c939276865d6658f`).
- **Campos Aditivos Implementados:**
  - `pairing_role`: `string|null`, valores canónicos expuestos: `ENTRY`, `EXIT`, `SURPLUS`, `UNMATCHED`. Prohibido el uso de `AMBIGUOUS_PAIRING` a nivel de marcación (`AMBIGUITY_AS_PAIRING_ROLE = NO`).
  - `segment_ordinal`: `integer|null`, entero positivo (`1, 2, 3, ...`) asociado al segmento físico emparejado, o `null` si la marcación es `UNMATCHED`.
- **Ubicaciones en Payload:**
  - `data.evaluated_raw_events[]`: Enriquecido con `pairing_role` y `segment_ordinal`.
  - `data.provenance.evaluated_raw_events[]`: Espejeado con exactamente el mismo conjunto, garantizando 100% de paridad con la colección primaria.
- **Implementación de Runtime:**
  - `modelo/v2/journey/JourneyPairingService.php`: Modificado `getEvaluatedCandidatesForPairing(int $pairingId)` para realizar `LEFT JOIN op_rh_v2_pareos_segmentos s ON a.id_pareo_segmento = s.id` sobre `op_rh_v2_pareos_marcaciones_asociadas a` y `op_rh_v2_marcaciones_crudas m`, extrayendo de forma fidedigna `a.rol_marcacion` y `s.ordinal_segmento` ordenados determinísticamente por `m.ocurrido_at_utc ASC, m.id ASC`.
  - Propagación automática a `JourneyEvaluationV2Controller.php` sin alteraciones adicionales de controladores ni enrutadores.
- **Invariantes Arquitectónicas Verificadas:**
  - `BACKWARD_COMPATIBLE_ADDITIVE_CHANGE: YES`. Todos los campos existentes de `evaluated_raw_events` (`event_uuid`, `id_dispositivo`, `ocurrido_at_utc`, `metodo_captura`) permanecen intactos.
  - `NEW_SCHEMA_REQUIRED: NO`. Cero cambios de esquema, cero DDL, cero migraciones de base de datos.
  - `REQUIRES_P1_RECOMPUTATION: NO`. Se consumen los registros ya persistidos en `op_rh_v2_pareos_marcaciones_asociadas`.
  - `REQUIRES_P2_RECOMPUTATION: NO`. La revisión de cálculo y métricas permanecen inalteradas.
  - `INTERNAL_RAW_PK_EXPOSED: NO`. Claves primarias numéricas internas (`id_marcacion_cruda`, `id_pareo_segmento`) no son expuestas en el payload público.
  - Cero inferencia automática de `FALTA` o `SIN MARCACIÓN` (`AUTOMATIC_FALTA = NO`).
  - Cero mutaciones en `PunchEvent` (`op_rh_v2_marcaciones_crudas`).
  - Cero escritura dual legacy (`LEGACY_DUAL_WRITE = NO`) ni impacto en nómina (`PAYROLL_WRITE = NO`).
- **Archivos Creados / Modificados:**
  - Creado: `tests/v2_p3h_event_classification_payload_tests.php` (32 pruebas enfocadas P3HEC01-P3HEC30 + 2 SHA assertions).
  - Modificado: `modelo/v2/journey/JourneyPairingService.php` (`getEvaluatedCandidatesForPairing`).
- **Pruebas y Verificación:**
  - Suite Enfocada P3-H (`tests/v2_p3h_event_classification_payload_tests.php`): 32 PASS / 0 FAIL.
  - Suite Provenance Journey (`tests/v2_journey_provenance_boundary_tests.php`): 33 PASS / 0 FAIL.
  - Suite Límite Journey (`tests/v2_journey_boundary_tests.php`): 30 PASS / 0 FAIL.
  - Suite Límite Lectura P3-G (`tests/v2_p3g_administrative_read_boundary_tests.php`): 32 PASS / 0 FAIL.
  - Suite Creación y Revisión P3-G (`tests/v2_p3g_b_create_and_revision_tests.php`): 35 PASS / 0 FAIL.
  - Suite Acciones Ciclo de Vida P3-G (`tests/v2_p3g_c_lifecycle_actions_tests.php`): 35 PASS / 0 FAIL.
  - Suite Ejecución Evaluación P3-G (`tests/v2_p3g_d_evaluation_execution_tests.php`): 40 PASS / 0 FAIL.
  - Regresiones Core (9 suites adicionales: L2 Read Auth, Snapshot Parity, Snapshot Auth, Punch Read, Workplace Timezone Read, Effective Schedule Auth, Schedule Write Auth, SEC-L03 Auth, Temporary Access): 230 PASS / 0 FAIL.
  - Total Pruebas: 467 PASS / 0 FAIL.
  - Sintaxis PHP: 0 errores de sintaxis (`php -l`).

---

## 2026-10-14 — P3-H Event Classification Public Payload Contract Freeze V1.0
- **Activity:** `CHECADOR_V2_API_P3H_EVENT_CLASSIFICATION_CONTRACT_FREEZE_V1_0`
- **Estado:** FROZEN_OWNER_APPROVED
- **Objetivo:** Congelar formalmente el contrato de enriquecimiento aditivo de payload público para la clasificación de eventos en el endpoint Journey On-Demand (`GET /api/v2/journeys/on-demand`) tras la aprobación explícita del Project Owner.
- **Contrato Congelado:** `docs/v2/CHECADOR_V2_P3H_EVENT_CLASSIFICATION_PUBLIC_PAYLOAD_CONTRACT_V1.0.md` (SHA-256: `c710165953f455352cf5675b7581a581be03a632a493e6a0c939276865d6658f`).
- **Campos Públicos Aditivos Definidos:**
  - `pairing_role`: `string|null`, valores canónicos permitidos: `ENTRY`, `EXIT`, `SURPLUS`, `UNMATCHED`. Prohibido el uso de `AMBIGUOUS_PAIRING` a nivel de marcación (`AMBIGUITY_AS_PAIRING_ROLE = NO`).
  - `segment_ordinal`: `integer|null`, enteros positivos (`1, 2, 3, ...`), o `null` si la marcación es `UNMATCHED` o el pareo no está disponible.
- **Alcance de Ambigüedad:** Se congela que la ambigüedad pertenece exclusivamente al nivel de segmento (`AMBIGUOUS_PAIRING`) o jornada (`AMBIGUOUS_PAIRING`). Las marcaciones candidatas dentro de un segmento ambiguo conservan sus roles físicos posicionales.
- **Mapeo de Presentación en Portal3 Aprobado:** `ENTRY` $\rightarrow$ "Entrada", `EXIT` $\rightarrow$ "Salida", `SURPLUS` $\rightarrow$ "Marcación adicional", `UNMATCHED` $\rightarrow$ "Sin emparejar".
- **Invariantes:**
  - Cero código de runtime modificado (`RUNTIME_FILES_MODIFIED = NONE`).
  - Cero mutaciones de base de datos (`DATABASE_MODIFIED = NO`).
  - Cero cambios de esquema (`NEW_SCHEMA_REQUIRED = NO`).
  - Cero recálculos (`REQUIRES_P1_RECOMPUTATION = NO`, `REQUIRES_P2_RECOMPUTATION = NO`).
  - Cero exposición de claves primarias internas de SQL (`INTERNAL_RAW_PK_EXPOSED = NO`).
  - Compatibilidad hacia atrás garantizada (`BACKWARD_COMPATIBLE_ADDITIVE_CHANGE = YES`).

## 2026-10-14 — P3-G Administrative Evaluation Execution Implementation (P3G-D)
- **Activity:** `CHECADOR_V2_API_P3G_D_ADMINISTRATIVE_EVALUATION_EXECUTION_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Implementar la rebanada de ejecución de evaluación administrativa del límite API P3-G congelado (`P3G-D — ADMINISTRATIVE EVALUATION EXECUTION`) activando el endpoint protegido `POST /api/v2/administrative-evaluations/evaluate` conforme al contrato físico `docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md` (SHA-256: `e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`).
- **Endpoint de Ejecución Implementado:**
  - `POST /api/v2/administrative-evaluations/evaluate`: Ejecución de evaluación administrativa por jornada (Contrato Sección 9.11). Consume la revisión existente e inmutable de cálculo P2 y las aplicaciones activas de incidencias administrativas sin recalcular pareo P1, cálculo P2, membresía de marcaciones ni turnos programados.
- **Seguridad y Control de Acceso:**
  - Autenticación estricta con Portal3 JWT (`iss: portal3_auth`, usuario activo en `tb_usuarios`). Rechazo estricto de Device Auth y credenciales biométricas (401 `UNAUTHORIZED`).
  - Autorización en ACL dedicada: Requiere `checador-v2-incidencias-resolucion.editar = 1` OR `checador-v2-incidencias-autorizacion.editar = 1`.
  - Alcance de estación multi-estación obligatorio en `op_rh_localidades.id`; alcance vacío o fuera de perfil genera 403 `STATION_SCOPE_DENIED`.
  - Trabajador canónico verificado contra `op_rh_personal.id` (404 `WORKER_NOT_FOUND`).
  - Concurrencia optimista opcional: `expected_calculation_revision_id` verificado contra la revisión de cálculo activa (mismatch genera 409 `STALE_REVISION_CONFLICT`).
- **Compuerta Humana para FALTA (AUTOMATIC_FALTA = NO):**
  - Cero marcaciones + turno programado + Nivel 2 VERIFIED + ausencia de incidencias NUNCA emite `FALTA` automáticamente.
  - En ausencia de autorización humana explícita, emite `REVIEW_REQUIRED` con `human_review_status = 'PENDING_REVIEW'`.
  - La clasificación final como `FALTA` requiere obligatoriamente `checador-v2-incidencias-autorizacion.editar = 1` y el flag explícito `authorize_falta: true`. Permisos de resolución solos que intenten pasar `authorize_falta: true` son denegados con 403 `FUNCTION_PERMISSION_DENIED`.
- **Idempotencia e Inmutabilidad:**
  - Encabezado `Idempotency-Key` obligatorio (max 64 caracteres). Reintento idéntico retorna 200 con la respuesta original cacheada sin crear evaluaciones duplicadas. Reintento con payload divergente retorna 409 `IDEMPOTENCY_CONFLICT`.
  - Disparadores de base de datos (`tg_op_rh_v2_evaluaciones_admin_no_update`, `tg_op_rh_v2_evaluaciones_admin_no_delete`) verificados y activos, protegiendo las evaluaciones contra cualquier actualización o eliminación destructiva.
- **Invariantes Arquitectónicas:**
  - `SCHEMA_PREREQUISITE_REQUIRED: NO`. Cero cambios de esquema, cero DDL, cero migraciones.
  - Cero mutaciones a `PunchEvent` (`op_rh_v2_marcaciones_crudas`).
  - Cero escritura dual legacy (`LEGACY_DUAL_WRITE = NO`).
  - Cero efectos o cálculos de nómina (`PAYROLL_WRITE = NO`).
  - `policy_rule_version` permanece estrictamente `null` en el payload de respuesta.
  - Actor derivado estrictamente de JWT `sub`; actores spoofed en body ignorados.
- **Archivos Modificados / Creados:**
  - Creado: `tests/v2_p3g_d_evaluation_execution_tests.php` (40 pruebas P3GD01-P3GD40).
  - Modificado: `modelo/v2/journey/AdministrativeEvaluationService.php` (`evaluateShiftAdministration`, soporte de gate `enforce_p3g_human_falta_gate` en `evaluateCalculationRevision`).
  - Modificado: `modelo/v2/Portal3JwtAuthHelper.php` (`authorizeAdministrativeEvaluationExecution`).
  - Modificado: `modelo/v2/AdministrativeIncidenceV2Controller.php` (`handleExecuteAdministrativeEvaluation`).
  - Modificado: `index.php` (enrutamiento de `POST /api/v2/administrative-evaluations/evaluate` y rechazo con 405 Method Not Allowed / `Allow: POST` para métodos no-POST).
  - Modificado: `tests/v2_p3g_administrative_read_boundary_tests.php` (P3GA32 adaptado para verificar 405 en método GET no soportado).
  - Modificado: `tests/v2_p3g_b_create_and_revision_tests.php` (P3GB33 adaptado para verificar 405 en método GET no soportado).
  - Modificado: `tests/v2_p3g_c_lifecycle_actions_tests.php` (P3GC35 adaptado para verificar 405 en método GET no soportado).
- **Pruebas y Verificación:**
  - Suite P3G-D (`tests/v2_p3g_d_evaluation_execution_tests.php`): 40 PASS / 0 FAIL.
  - Suite P3G-C (`tests/v2_p3g_c_lifecycle_actions_tests.php`): 35 PASS / 0 FAIL.
  - Suite P3G-B (`tests/v2_p3g_b_create_and_revision_tests.php`): 35 PASS / 0 FAIL.
  - Suite P3G-A (`tests/v2_p3g_administrative_read_boundary_tests.php`): 32 PASS / 0 FAIL.
  - Regresiones Core (10 suites adicionales): 191 PASS / 0 FAIL.
  - Total Pruebas: 333 PASS / 0 FAIL.
  - Smoke de Desarrollo en `bd_admongas`: `NOT_RUN_MISSING_DEV_ACL_CONFIGURATION` (cero inserciones en shared dev).

---

## 2026-10-14 — P3-G Administrative Lifecycle Actions Implementation (P3G-C)
- **Activity:** `CHECADOR_V2_API_P3G_C_ADMINISTRATIVE_LIFECYCLE_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Implementar la rebanada de acciones de ciclo de vida administrativo del límite API P3-G congelado (`P3G-C — ADMINISTRATIVE LIFECYCLE ACTIONS`) conforme al contrato físico `docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md` (SHA-256: `e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`).
- **Endpoints de Ciclo de Vida Implementados:**
  - `POST /api/v2/incidences/{uuid_incidencia}/resolve`: Resolución de incidencia administrativa (Contrato 9.6). Requiere permiso `checador-v2-incidencias-resolucion.editar = 1`. Transiciona estado de revisión y estado maestro a `RESOLVED_PENDING_AUTHORIZATION`. Rechaza estados terminales (`CANCELLED`, `REVOKED`) con 409 `INVALID_LIFECYCLE_TRANSITION`.
  - `POST /api/v2/incidences/{uuid_incidencia}/authorize`: Autorización formal de incidencia (Contrato 9.7). Requiere permiso `checador-v2-incidencias-autorizacion.editar = 1`. Transiciona estado de revisión y maestro a `ACTIVE`. Rechaza estados cancelados o rechazados con 409 `INVALID_LIFECYCLE_TRANSITION`. Los permisos de resolución o creación por sí solos son denegados (403 `FUNCTION_PERMISSION_DENIED`).
  - `POST /api/v2/incidences/{uuid_incidencia}/reject`: Rechazo administrativo de incidencia (Contrato 9.8). Requiere permiso `checador-v2-incidencias-autorizacion.editar = 1`. Transiciona estado de revisión y maestro a `REJECTED`.
  - `POST /api/v2/incidences/{uuid_incidencia}/revoke`: Revocación/Cancelación administrativa (Contrato 9.9). Requiere permiso `checador-v2-incidencias-autorizacion.eliminar = 1 OR editar = 1`. Transiciona estado de revisión y maestro a `CANCELLED`. La revisión autorizada previa permanece inmutable y visible en el historial.
- **Límite Protegido No Implementado:**
  - `POST /api/v2/administrative-evaluations/evaluate`: Permanece estrictamente bloqueado con 405 Method Not Allowed (`Allow: GET`).
- **Control de Concurrencia e Idempotencia:**
  - Verificación de `expected_current_revision` obligatoria en los 4 endpoints para prevenir sobreescrituras concurrentes (mismatch genera 409 `STALE_REVISION_CONFLICT`).
  - Encabezado `Idempotency-Key` obligatorio (max 64 caracteres). Reintento idéntico retorna 200 con la respuesta original cacheada sin crear revisiones duplicadas. Payload divergente genera 409 `IDEMPOTENCY_CONFLICT`.
  - Orden estricto de validación: Idempotencia -> Concurrencia (expected_current_revision) -> Transición de Ciclo de Vida.
- **Invariantes Arquitectónicas:**
  - `SCHEMA_PREREQUISITE_REQUIRED: NO`. Cero cambios de esquema, cero DDL, cero migraciones.
  - Cero mutaciones a `PunchEvent` (`op_rh_v2_marcaciones_crudas`).
  - Cero escritura dual legacy (`LEGACY_DUAL_WRITE = NO`).
  - Cero efectos o cálculos de nómina (`PAYROLL_WRITE = NO`).
  - Cero inferencia de `FALTA` o `SIN MARCACIÓN` (`AUTOMATIC_FALTA = NO`).
  - Actor derivado estrictamente de JWT `sub`.
- **Archivos Modificados / Creados:**
  - Creado: `tests/v2_p3g_c_lifecycle_actions_tests.php` (35 pruebas P3GC01-P3GC35).
  - Modificado: `modelo/v2/journey/AdministrativeEvaluationService.php` (soporte separado de `estado_actual` y `estado_revision` en `createIncidenceRevision`).
  - Modificado: `modelo/v2/Portal3JwtAuthHelper.php` (`authorizeIncidenceResolution`, `authorizeIncidenceAuthorization`, `authorizeIncidenceRejection`, `authorizeIncidenceRevocation`).
  - Modificado: `modelo/v2/AdministrativeIncidenceV2Controller.php` (`handleResolveIncident`, `handleAuthorizeIncident`, `handleRejectIncident`, `handleRevokeIncident`).
  - Modificado: `index.php` (enrutamiento de los 4 endpoints POST de ciclo de vida).
  - Modificado: `tests/v2_p3g_administrative_read_boundary_tests.php` (P3GA28-P3GA31 adaptados para verificar 405 en métodos GET no soportados, 32/32 PASS).
  - Modificado: `tests/v2_p3g_b_create_and_revision_tests.php` (P3GB29-P3GB32 adaptados para verificar 405 en métodos GET no soportados, 35/35 PASS).
- **Pruebas y Verificación:**
  - Suite P3G-C (`tests/v2_p3g_c_lifecycle_actions_tests.php`): 35 PASS / 0 FAIL.
  - Suite P3G-B (`tests/v2_p3g_b_create_and_revision_tests.php`): 35 PASS / 0 FAIL.
  - Suite P3G-A (`tests/v2_p3g_administrative_read_boundary_tests.php`): 32 PASS / 0 FAIL.
  - Regresiones Core (10 suites adicionales): 191 PASS / 0 FAIL.
  - Total Pruebas: 293 PASS / 0 FAIL.
  - Smoke de Desarrollo en `bd_admongas`: `NOT_RUN_MISSING_DEV_ACL_CONFIGURATION` (cero inserciones en shared dev).

---

## 2026-10-14 — P3-G Administrative Create & Revision Boundary Implementation (P3G-B)
- **Activity:** `CHECADOR_V2_API_P3G_B_CREATE_AND_REVISION_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Implementar la rebanada de mutación append-only del límite API P3-G congelado (`P3G-B — CREATE AND REVISION BOUNDARY`) conforme al contrato físico `docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md` (SHA-256: `e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`).
- **Endpoints de Mutación Implementados:**
  - `POST /api/v2/incidences`: Creación de maestro de incidencia administrativa e inserción de revisión inicial 1 con estado `PENDING_APPROVAL`. Validación de trabajador canónico (`op_rh_personal`), estación autorizada en perfil (`op_rh_localidades`), categoría válida y fechas locales. Encabezado `Idempotency-Key` obligatorio (max 64 chars). Idempotencia estricta: reintento idéntico retorna 201/200 con el registro existente; reintento con payload divergente retorna 409 `IDEMPOTENCY_CONFLICT`. Retorna payload conforme a Sección 9.4.
  - `POST /api/v2/incidences/{uuid_incidencia}/revisions`: Creación de revisión monótona append-only (N+1). Control de concurrencia optimista obligatorio mediante `expected_current_revision` (mismatch retorna 409 `STALE_REVISION_CONFLICT`). Preservación inmutable byte-por-byte de revisiones anteriores. Replay idempotente validado. Retorna payload conforme a Sección 9.5.
- **Rutas de Ciclo de Vida Avanzado Protegidas (405 Method Not Allowed):**
  - Todas las operaciones avanzadas permanecen bloqueadas en este slice: `POST /api/v2/incidences/{uuid}/resolve` (405), `POST /api/v2/incidences/{uuid}/authorize` (405), `POST /api/v2/incidences/{uuid}/reject` (405), `POST /api/v2/incidences/{uuid}/revoke` (405), `POST /api/v2/administrative-evaluations/evaluate` (405).
  - Intentos de forzar transiciones de ciclo de vida (`RESOLVED`, `AUTHORIZED`, `REJECTED`, `REVOKED`, `CANCELLED`) mediante el endpoint general de revisiones son rechazados con 422 `LIFECYCLE_TRANSITION_FORBIDDEN`.
- **Seguridad y Control de Acceso:**
  - Autenticación estricta con JWT de Portal3 (`iss: portal3_auth`, usuario activo en `tb_usuarios`).
  - Autorización en ACL dedicada:
    - Creación de incidencia: `checador-v2-incidencias.crear = 1`.
    - Creación de revisión: `checador-v2-incidencias-resolucion.editar = 1 OR checador-v2-incidencias.crear = 1`.
  - Alcance de estación multi-estación obligatorio en `op_rh_localidades.id`; alcance vacío o fuera de perfil genera 403 `STATION_SCOPE_DENIED`.
  - Identidad del actor derivada estrictamente del token JWT (`sub`). Actores proporcionados en payload por el cliente son completamente ignorados.
  - Rechazo de Device Auth y acceso directo desde navegador (401 `UNAUTHORIZED`).
- **Invariantes Arquitectónicas Garantizadas:**
  - Cero cambios de esquema DDL (`SCHEMA_PREREQUISITE_REQUIRED: NO`, cero migraciones).
  - Cero mutaciones a `PunchEvent` (`op_rh_v2_marcaciones_crudas`).
  - Cero escritura dual en legacy (`LEGACY_DUAL_WRITE = NO`, cero escrituras a `op_rh_personal_asistencia` ni `op_rh_personal_asistencia_incidencia`).
  - Cero efectos o cálculos de nómina (`PAYROLL_WRITE = NO`).
  - Prohibición absoluta de inferir `FALTA` automáticamente (`AUTOMATIC_FALTA = NO`).
  - Preservación de conflictos como `REVIEW_REQUIRED` sin preferencia inventada.
- **Archivos Modificados:**
  - `modelo/v2/AdministrativeIncidenceV2Controller.php`: Incorporación de `handleCreateIncident`, `handleCreateIncidentRevision`, helper de saneamiento `extractCleanReason`, y extracción insensible a mayúsculas de `Idempotency-Key`.
  - `modelo/v2/journey/AdministrativeEvaluationService.php`: Soporte para `estado_actual` / `estado_revision` en `createIncidenceMaster`, verificación de `expected_current_revision` en `createIncidenceRevision`, y materialización condicionada a `ACTIVE`.
  - `modelo/v2/Portal3JwtAuthHelper.php`: Método `authorizeIncidenceRevision` soportando resolución o creación.
  - `index.php`: Enrutamiento para `POST /api/v2/incidences` y `POST /api/v2/incidences/{uuid}/revisions`.
  - Creado: `tests/v2_p3g_b_create_and_revision_tests.php`: Suite completa P3GB01–P3GB35 (35/35 PASS).
  - `tests/v2_p3g_administrative_read_boundary_tests.php`: Adaptación de P3GA26/P3GA27 para validar 405 en métodos no soportados (`PUT /incidences`, `GET /revisions`), manteniendo 32/32 PASS.
- **Pruebas y Verificación:**
  - Suite P3G-B (`tests/v2_p3g_b_create_and_revision_tests.php`): 35 PASS / 0 FAIL.
  - Suite P3G-A Read Boundary (`tests/v2_p3g_administrative_read_boundary_tests.php`): 32 PASS / 0 FAIL.
  - Regresiones Core (10 suites adicionales): 191 PASS / 0 FAIL.
  - Total Pruebas Ejecutadas: 258 PASS / 0 FAIL / 0 SKIPPED.
  - Smoke de Desarrollo en `bd_admongas`: `NOT_RUN_MISSING_DEV_ACL_CONFIGURATION` (cero inserciones en shared dev).
- **Invariantes:** Architecture Freeze SHA-256 intacto (`87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`). Contrato API P3-G SHA-256 intacto (`e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`). Cero staging, commits o push.

## 2026-10-14 — P3-G Administrative Read Boundary Implementation (P3G-A)
- **Activity:** `CHECADOR_V2_API_P3G_A_READ_BOUNDARY_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Implementar la rebanada mínima y segura de tiempo de ejecución del límite API P3-G congelado (`P3G-A — READ-ONLY ADMINISTRATIVE INCIDENCE / EVALUATION BOUNDARY`) conforme al contrato físico `docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md` (SHA-256: `e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`).
- **Endpoints de Lectura Implementados:**
  - `GET /api/v2/incidences`: Consulta de incidencias administrativas aplicables por trabajador (`op_rh_personal.id`), estación (`op_rh_localidades.id`) y rango de fechas locales (`from`, `to`), filtrando por categoría y estatus opcionales. Devuelve payload exacto conforme a Sección 9.2 del contrato.
  - `GET /api/v2/incidences/{uuid_incidencia}`: Consulta de detalle e historial completo de revisiones append-only ordenadas determinísticamente por `revision_numero ASC`, conforme a Sección 9.3 del contrato.
  - `GET /api/v2/administrative-evaluations`: Consulta pura de lectura de la evaluación administrativa existente para trabajador, estación y fecha de jornada (`work_date`), con enlaces a incidencias y ajustes. Si no existe evaluación previa, retorna `evaluation_exists: false` y `evaluation: null` con HTTP 200 OK sin invocar Level 1 ni Level 2.
- **Rutas de Escritura Bloqueadas (405 Method Not Allowed):**
  - Cero endpoints de escritura habilitados en P3G-A. Toda llamada a `POST /api/v2/incidences`, `POST /api/v2/incidences/{uuid}/revisions`, `POST /api/v2/incidences/{uuid}/resolve`, `POST /api/v2/incidences/{uuid}/authorize`, `POST /api/v2/incidences/{uuid}/reject`, `POST /api/v2/incidences/{uuid}/revoke` y `POST /api/v2/administrative-evaluations/evaluate` retorna HTTP 405 Method Not Allowed con encabezado `Allow: GET`.
- **Seguridad y Control de Acceso:**
  - Autenticación estricta con JWT de Portal3 (`iss: portal3_auth`, usuario activo en `tb_usuarios`).
  - Autorización en namespace ACL dedicado: `checador-v2-incidencias.leer`.
  - Verificación estricta de alcance de estación (`op_rh_localidades.id`), rechazando alcances vacíos o estaciones fuera de perfil con 403 `STATION_SCOPE_DENIED`.
  - Prohibición total de acceso directo desde navegador y Device Auth (401 `UNAUTHORIZED`).
  - Resolución canónica de trabajador exclusivamente contra `op_rh_personal.id` (404 `WORKER_NOT_FOUND`).
- **Archivos Creados / Modificados:**
  - Creado: `modelo/v2/AdministrativeIncidenceV2Controller.php`.
  - Creado: `tests/v2_p3g_administrative_read_boundary_tests.php`.
  - Modificado: `modelo/v2/Portal3JwtAuthHelper.php` (incorporado método `authorizeIncidences` y genérico `authorizeModuleByKey`).
  - Modificado: `index.php` (enrutamiento de `/api/v2/incidences` y `/api/v2/administrative-evaluations`, con rechazo 405 a métodos no-GET).
  - Modificado: `tests/v2_journey_boundary_tests.php` y `tests/v2_journey_provenance_boundary_tests.php` (idempotencia de fixtures con TRUNCATE bajo FK=0).
- **Pruebas y Verificación:**
  - Suite P3G-A (`tests/v2_p3g_administrative_read_boundary_tests.php`): 32 PASS / 0 FAIL (P3GA01 a P3GA32).
  - Regresión de Procedencia de Jornada (`tests/v2_journey_provenance_boundary_tests.php`): 33 PASS / 0 FAIL.
  - Regresión de Límite de Jornada (`tests/v2_journey_boundary_tests.php`): 30 PASS / 0 FAIL.
  - Regresión de Autorización Level 2 (`tests/v2_level2_read_authorization_tests.php`): 20 PASS / 0 FAIL.
  - Regresión de Paridad de Snapshot (`tests/v2_snapshot_parity_tests.php`): 14 PASS / 0 FAIL.
  - Regresión de Cumplimiento de Snapshot (`tests/v2_snapshot_authorization_compliance_tests.php`): 16 PASS / 0 FAIL.
  - Regresión de Lectura de Punch (`tests/v2_punch_read_api_tests.php`): 11 PASS / 0 FAIL.
  - Regresión de Timezone de Localidad (`tests/v2_workplace_timezone_read_endpoint_tests.php`): 23 PASS / 0 FAIL.
  - Regresión de Turno Efectivo (`tests/v2_effective_schedule_authorization_runtime_tests.php`): 20 PASS / 0 FAIL.
  - Regresión de Escritura de Turno (`tests/v2_schedule_write_authorization_contract_tests.php`): 24 PASS / 0 FAIL.
  - Verificación de no-mutación estricta de base de datos (P3GA25): Estado de base de datos byte-idéntico antes y después de operaciones de lectura.
  - Smoke Seguro de Desarrollo en `bd_admongas`: `NOT_RUN_MISSING_DEV_ACL_CONFIGURATION` (cero inserciones de ACL en desarrollo compartido).
- **Invariantes Preservadas:** Architecture Freeze SHA-256 intacto. Contrato API P3-G SHA-256 intacto. Cero modificaciones de esquema DDL. Cero escritura dual en legacy (`LEGACY_DUAL_WRITE = NO`). Cero inferencia automática de `FALTA` o `SIN MARCACIÓN`. Cero staging, commits o push.

## 2026-10-14 — P3-G Administrative API Boundary Contract Freeze V1.0
- **Activity:** `API_P3G_BOUNDARY_CONTRACT_FREEZE_V1_0`
- **Estado:** CLOSED_FROZEN_OWNER_APPROVED
- **Objetivo:** Formalizar y congelar el contrato del límite API server-to-server (`docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md`) correspondiente al hito Portal3 P3-G (incidencias administrativas, vacaciones, permisos, incapacidades, revisiones inmutables, resolución, autorización y evaluación administrativa).
- **Contrato Físico Congelado:** Creado y congelado `docs/v2/CHECADOR_V2_P3G_ADMINISTRATIVE_API_BOUNDARY_CONTRACT_V1.0.md` (SHA-256: `e418687501fbdfdf89bcc6f11aab60e49226f265411c4590a39a5fa7799c374a`), emparejado con el contrato de Portal3 (SHA-256: `e26e888015b27f9f1023e19cf4e005795836a99fd81a98c5638589fde5ca234d`) y alineado con Architecture Freeze (SHA-256: `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`).
- **Arquitectura Opción B y Reglas de Negocio:**
  - V2 es canónico para incidencias, revisiones, ajustes y evaluaciones mediante el servicio de dominio existente `AdministrativeEvaluationService`.
  - Adaptadores legacy de vacaciones y permisos son de sólo lectura (`READ_ONLY`). Adaptador automático de incapacidades permanece bloqueado (`BLOCKED_BY_SOURCE_AUTHORITY`).
  - Immutabilidad estricta de `PunchEvent`: prohibición total de alterar marcas, sustituirlas o fabricar marcas sintéticas.
  - Cero escritura dual en legacy (`LEGACY_DUAL_WRITE = NO`). Prohibido escribir en `op_rh_personal_asistencia` u `op_rh_personal_asistencia_incidencia`.
  - Integración con nómina diferida (`PAYROLL_INTEGRATION = DEFERRED`). Cero cálculo de salarios o deducciones.
  - Manejo de conflictos: default estricto a `REVIEW_REQUIRED`. Cero precedencia automática.
  - Invariante de `FALTA`: nunca se infiere automáticamente; requiere autorización humana explícita por rol facultado.
  - Ciclo de vida append-only: toda modificación, resolución o revocación/cancelación genera una nueva revisión; revisiones previas son inmutables.
- **Seguridad y Transporte:**
  - Límite exclusivo Portal3 backend -> Checador V2 API (`Portal3 backend → API only`).
  - Prohibido acceso directo desde navegador (`BROWSER_DIRECT_API = NO`) y prohibido Device Auth (`DEVICE_AUTH_ALLOWED = NO`).
  - Autenticación mediante JWT de Portal3 (`iss: portal3_auth`, usuario activo `tb_usuarios.estatus = 0`, verificación de alcance de localidad `op_rh_localidades.id`).
  - Namespaces ACL dedicados: `checador-v2-incidencias`, `checador-v2-incidencias-resolucion`, `checador-v2-incidencias-autorizacion`. Permiso genérico `recursos-humanos.editar` carece de validez.
- **Modelo de Recursos API:**
  - Definidos 10 endpoints: consulta de incidencias aplicables, detalle e historial de revisiones, creación de incidencia, adición de revisión, resolución de conflicto, autorización, rechazo, revocación append-only, consulta de evaluación administrativa y ejecución de evaluación.
- **Invariantes del Freeze:** Cero archivos de código en ejecución modificados (`RUNTIME_FILES_MODIFIED: NONE`), cero cambios de base de datos o esquema (`SCHEMA_PREREQUISITE_REQUIRED: NO`), cero filas de ACL creadas, cero modificaciones en producción, cero staging, commits o push.

## 2026-10-13 — Journey Provenance Boundary V1.1
- **Activity:** `CHECADOR_V2_API_JOURNEY_PROVENANCE_BOUNDARY_V1_1`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Extender aditivamente el endpoint de evaluación de jornada server-to-server (`POST /api/v2/journeys/evaluate`) con la membresía exacta del conjunto candidato evaluado en P1 (`evaluated_raw_events`, `evaluated_raw_event_count`) y la procedencia técnica completa (`provenance`, timestamps `creado_at_utc`, enlace UUID en segmentos) requerida por Portal3 P3-F para auditoría y reproducibilidad.
- **Contrato Físico Aditivo V1.1:** Creado y congelado `docs/v2/CHECADOR_V2_JOURNEY_ON_DEMAND_API_CONTRACT_V1.1.md` (SHA-256: `7f71372d9deceb6820e6e71e1be38dadd12e87cd5bb4a5f69bcd250ee85c6f3f`). Contrato V1.0 preservado intacto (SHA-256: `9eda2b2c7174154d6524f7130ec197678958801df41004925a60928462876c9b`).
- **Servicio y Controlador Evolucionados:**
  - `JourneyPairingService.php`: Implementado `getEvaluatedCandidatesForPairing(int $pairingId): array` consultando `op_rh_v2_pareos_marcaciones_asociadas` e `op_rh_v2_marcaciones_crudas` (orden determinista `ocurrido_at_utc ASC, id ASC`, excluyendo PKs internas, preservando `id_dispositivo` nullable sin forzar a 0). Agregada reconstrucción de segmentos en reutilización idempotente.
  - `JourneyEvaluationV2Controller.php`: Incorporada serialización del bloque `provenance` completo, enriquecimiento de segmentos con `entry_event_uuid` y `exit_event_uuid`, inclusión de `creado_at_utc` en `pairing` y `calculation`, exposición de `evaluated_raw_events` y `evaluated_raw_event_count` tanto a nivel raíz de `data` como dentro de `provenance`. `policy_rule_version` explícitamente `null` (sin fabricar versiones sintéticas).
- **Pruebas y Regresión:**
  - Suite de Procedencia de Jornada (JPV01–JPV30 + Reproducibilidad + Aislamiento de Marcaciones Tardías + Reutilización Idempotente): 33 PASS / 0 FAIL.
  - Suite de Límite de Jornada (JRB01–JRB30): 30 PASS / 0 FAIL (compatibilidad hacia atrás V1.0 verificada).
  - Regresiones previas: 100% PASS (Pairing Schema 25/25, Pairing Runtime 16/16, Calculation Schema 30/30, Calculation Runtime 14/14, Shift Scheduling Schema 20/20, Shift Scheduling Runtime 30/30, Effective Schedule Auth 20/20, Schedule Write Auth 24/24, Timezone Authority 25/25, Timezone Read 23/23, SEC-L03 Auth 34/34, Snapshot Auth 16/16, Level 2 Read Auth 20/20, Punch Read API 11/11, Temporary Access 62/62).
  - PHP Lint: PASS (0 errores de sintaxis).
  - Smoke Seguro de Lectura en `bd_admongas`: HTTP 200, `evaluated: false`, `estado_jornada: UNSCHEDULED`, `journey_status: UNSCHEDULED_DAY`. Cero marcas sintéticas o fechas falsas (`evaluated_raw_events === null`, `p1_created_at_utc === null`, `p2_created_at_utc === null`, `policy_rule_version === null`). Cero mutaciones en BD persistente (0 turnos, 0 pareos, 0 cálculos).
  - Smoke de Autenticación Negativa en `bd_admongas`: 401 sin JWT, 403 fuera de alcance, 401 Device Auth.
- **Invariantes:** Architecture Freeze SHA-256 intacto. Cero modificaciones en Portal3 o Lector. Cero modificaciones de esquema DDL en `bd_admongas`. Cero commits, staging o push.

## 2026-10-13 — Journey On-Demand Portal3 Boundary V1
- **Activity:** `CHECADOR_V2_API_JOURNEY_ON_DEMAND_PORTAL3_BOUNDARY_V1`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Objetivo:** Exponer el dominio autoritativo de Evaluación de Jornada (P1 Pareo + P2 Cálculo) a través de un límite de servicio server-to-server (`POST /api/v2/journeys/evaluate`) para desbloquear la integración de Portal3 P04D / P3-E.
- **Contrato Físico Aditivo:** Creado y congelado `docs/v2/CHECADOR_V2_JOURNEY_ON_DEMAND_API_CONTRACT_V1.0.md` (SHA-256: `9eda2b2c7174154d6524f7130ec197678958801df41004925a60928462876c9b`).
- **Controlador Implementado:** `modelo/v2/journey/JourneyEvaluationV2Controller.php` orquesta los servicios de dominio existentes (`ScheduleResolutionService`, `ScheduledShiftMaterializationService`, `JourneyPairingService` [v2.4-p1], `JourneyCalculationService` [v2.4-p2], `Level2ServerService`, `WorkplaceTimezoneAuthorityService`) sin duplicar ni reimplementar algoritmos. Enrutado en `index.php`.
- **Autenticación y Alcance:** Autenticación estricta con JWT de Portal3 (`iss: portal3_auth`, usuario activo, `biometricos.leer = 1`) y verificación de alcance en `op_rh_localidades.id`. Verificación estricta de trabajador en `op_rh_personal.id` (404 si desconocido, rechazo de IDs no numéricos o `tb_usuarios.id` con 400/404). Autoridad horaria canónica de localidad obligatoria. Rechazo de Device Auth con 401.
- **Corrección de Alineación de Contrato:**
  - `ScheduleResolutionService.php`: Agregados `scheduled_start_utc` y `scheduled_end_utc` calculados en los segmentos resueltos para el payload de turnos materializados.
  - `JourneyPairingService.php`: Agregado fallback defensivo para asignar límites de inicio/fin de jornada y tipo de segmento en turnos de un solo segmento.
- **Pruebas y Regresión:**
  - Suite de Límite de Jornada (JRB01–JRB30): 30 PASS / 0 FAIL.
  - Journey Pairing Schema: 25 PASS / 0 FAIL.
  - Journey Pairing Runtime: 16 PASS / 0 FAIL.
  - Journey Calculation Schema: 30 PASS / 0 FAIL.
  - Journey Calculation Runtime: 14 PASS / 0 FAIL.
  - Shift Scheduling Schema: 20 PASS / 0 FAIL.
  - Shift Scheduling Runtime: 30 PASS / 0 FAIL.
  - Effective Schedule Read Auth: 20 PASS / 0 FAIL.
  - Schedule Write Auth Contract: 24 PASS / 0 FAIL.
  - Workplace Timezone Authority: 25 PASS / 0 FAIL.
  - Workplace Timezone Read Endpoint: 23 PASS / 0 FAIL.
  - SEC-L03 Authorization: 34 PASS / 0 FAIL.
  - Snapshot Auth Compliance (SRA01–SRA16): 16 PASS / 0 FAIL.
  - Level 2 Read Auth: 20 PASS / 0 FAIL.
  - Punch Read API: 11 PASS / 0 FAIL.
  - Temporary Access: 62 PASS / 0 FAIL.
  - PHP Lint: PASS en todos los archivos.
  - Smoke Seguro de Lectura en `bd_admongas`: HTTP 200, `evaluated: false`, `estado_jornada: UNSCHEDULED`, `journey_status: UNSCHEDULED_DAY`. Cero mutaciones en BD persistente (0 jornadas programadas, 0 pareos, 0 calculos).
  - Smoke de Autenticación Negativa en `bd_admongas`: 401 sin JWT, 403 fuera de alcance, 401 Device Auth.
- **Invariantes:** Architecture Freeze SHA-256 intacto. Cero modificaciones de esquema, datos persistentes o ACL en producción/desarrollo. Cero staging, commits o push.

## 2026-10-13 — Scheduling Auth Final Regression and Write Route Reconciliation
- **Activity:** `CHECADOR_V2_API_SCHEDULING_AUTH_FINAL_REGRESSION_AND_WRITE_ROUTE_RECONCILIATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Defecto Corregido:** Las cinco rutas WRITE de Shift Scheduling (`handleCreateTemplate`, `handleCreateTemplateVersion`, `handleCreateAssignment`, `handleCloseAssignment`, `handleMaterializeScheduledShifts`) mantenían referencias al método inexistente `Portal3JwtAuthHelper::authorizeUser()`. Se introdujo el helper canónico `$this->authorizeScheduleWrite()` requiriendo JWT Portal3 válido + permiso `biometricos.editar = 1`, preservando la verificación de alcance de estación (`authorized_stations`) en asignaciones y materializaciones.
- **Base de Datos de Prueba:** Restaurada la capacidad de la base disposable `bd_admongas_v2_test_20261002`, aplicando migraciones pendientes y aislando ejecuciones con `SET FOREIGN_KEY_CHECKS = 0/1`.
- **Regresiones Ejecutadas:** 100% PASS en todas las suites deferred: Shift Scheduling Schema (20/20), Shift Scheduling Runtime (30/30), Workplace Timezone Runtime (25/25), Timezone Read Endpoint (23/23), SEC-L03 Authorization (34/34), Snapshot Auth Compliance (16/16), Level 2 Read Auth (20/20), Punch Read API (11/11), Temporary Access (62/62), Effective Schedule Read Auth (20/20), Schedule Write Auth Contract (24/24), Portal3 Security Suite (237/237), Portal3 P04C (30/30), Portal3 P04B (30/30), Portal3 P04A (32/32), Portal3 P03 (30/30), Checador Access Foundation (22/22).
- **Smoke Real Development:** `GET /api/v2/workers/1/effective-schedule?id_estacion=1&fecha_local=2026-10-12` -> HTTP 200, `estado_jornada = UNSCHEDULED`.
- **Compuertas:** `API_SCHEDULING_FINAL_GATE = CLOSED_VERIFIED_DEVELOPMENT`, `JOURNEY_GATE = OPEN`.
- **Invariantes:** Sin cambios a Architecture Freeze ni contratos. Cero modificaciones a esquema, datos de negocio o ACL en producción o desarrollo persistente. Cero commits, staging o push.

## 2026-10-13 — Effective Schedule Read Authorization Runtime Remediation
- **Activity:** `CHECADOR_V2_API_EFFECTIVE_SCHEDULE_AUTHORIZATION_RUNTIME_REMEDIATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Defecto corregido:** Los cuatro endpoints GET de Shift Scheduling llamaban al método inexistente `Portal3JwtAuthHelper::authorizeUser()`. Ahora autentican el JWT Portal3 y reutilizan `authorizeBiometricos(..., 'leer')`, incluyendo el alcance fresco de workplace en `op_rh_localidades.id`.
- **Alcance preservado:** Las rutas POST, la resolución de horarios, `DAY_OFF`/`UNSCHEDULED`, offsets nocturnos, segmentos múltiples y la ausencia de fallback de estación no cambiaron.
- **Evidencia:** ESA01–ESA20 (20/20 PASS), lint PHP PASS, smoke DEVELOPMENT Portal3→API: timezone HTTP 200 y effective schedule HTTP 200 (`UNSCHEDULED`) para worker 1/workplace 1/2026-10-12; sin HTTP 500. Respuestas sin JWT/JWT inválido: 401.
- **Invariantes:** Sin cambios Portal3/Lector, sin cambios de esquema/ACL/datos, sin producción, sin commit ni push. Suites que requieren una base temporal fueron omitidas/bloqueadas por la compuerta de entorno para evitar mutaciones.

## 2026-10-13 — API P1 Snapshot Parity and Level 2 Auth Remediation
- **Activity:** `CHECADOR_V2_API_P1_SNAPSHOT_PARITY_AND_LEVEL2_AUTH_REMEDIATION`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **Defecto 1 Corregido (P1 Parity):** Eliminado `OR ocurrido_at_utc IS NULL` en el predicado SQL de `SnapshotReadV2Service.php` (línea 196). Las filas sin timestamp ocurrido quedan excluidas de los snapshots acotados, restaurando paridad exacta 1:1 con `PunchEventReadV2Controller.php`. Verificado con suite SP01–SP10 (14/14 PASS) y prueba en vivo en `bd_admongas` (0 raw events = 0 snapshot events).
- **Defecto 2 Corregido (Level 2 Auth):** `Level2ServerController::handleGetWindowStatus()` actualizado para delegar autorización a `Portal3JwtAuthHelper::authorizeBiometricos()` (`biometricos.leer`) en lugar de `authorizeTemporaryAccess()`. Normalizadas las cadenas de fecha UTC en `Level2ServerService::evaluarVentanaNivel2()` a formato DATETIME compatible con MariaDB/MySQL. Verificado con suite L2R01–L2R20 (20/20 PASS).
- **Archivos Modificados:**
  - `modelo/v2/SnapshotReadV2Service.php`: Eliminado `OR ocurrido_at_utc IS NULL`.
  - `modelo/v2/Level2ServerController.php`: Delegación a `authorizeBiometricos()`.
  - `modelo/v2/Level2ServerService.php`: Normalización de datetime UTC de entrada en `evaluarVentanaNivel2()`.
- **Archivos Creados:**
  - `tests/v2_snapshot_parity_tests.php`: Suite de paridad SP01–SP10 (14/14 PASS).
  - `tests/v2_level2_read_authorization_tests.php`: Suite de autorización Level 2 L2R01–L2R20 (20/20 PASS).
- **Pruebas y Verificación:**
  - Snapshot Parity (SP01–SP10): 14 PASS / 0 FAIL.
  - Level 2 Read Authorization (L2R01–L2R20): 20 PASS / 0 FAIL.
  - Level 2 Server API: 16 PASS / 0 FAIL.
  - Level 2 Ingestion: 9 PASS / 0 FAIL.
  - Snapshot Read Regression: 21 PASS / 0 FAIL.
  - Snapshot Auth Compliance (SRA01–SRA16): 16 PASS / 0 FAIL.
  - Punch Read API: 11 PASS / 0 FAIL.
  - SEC-L03 Authorization: 34 PASS / 0 FAIL.
  - Temporary Access: 62 PASS / 0 FAIL.
  - Workplace Timezone Read Endpoint: 23 PASS / 0 FAIL.
  - Workplace Timezone Authority: 25 PASS / 0 FAIL.
  - Portal3 Focused P04: 32 PASS / 0 FAIL.
  - Portal3 Focused P03: 30 PASS / 0 FAIL.
  - Portal3 Checador Access: 22 PASS / 0 FAIL.
  - Portal3 Full Security Suite: 237 PASS / 0 FAIL.
  - API Controlled Dev Smoke (bd_admongas, user 999, workplace 1): 5/5 PASS (Timezone 200, Raw Read 200, Snapshot Create 201, Snapshot Page 200, Level 2 Window Status 200).
- **Invariantes:** Architecture Freeze SHA-256 intacto. Contratos congelados intactos. Cero modificaciones a esquemas de BD ni ACL persistente. Cero cambios en producción. Sin staging, commit ni push.

## 2026-10-13 — API Post-Oct 12 Stabilization and Level 2 Read Continuation
- **Activity:** `CHECADOR_V2_API_POST_OCT12_STABILIZATION_AND_LEVEL2_READ_CONTINUATION`
- **Estado:** STABILIZATION_GATES_PARITY_STOPPED (paridad 0 vs 4 clasificada como P1_SNAPSHOT_MEMBERSHIP_INCONSISTENCY; progresión de código funcional detenida)
- **Worktree Provenance:** Reconciliados 19 archivos modificados y 28 no rastreados con 0 cambios desconocidos.
- **Paridad Raw vs Snapshot:** Verificada en `bd_admongas` para usuario 999, estación 1, ventana local 2026-10-12: raw punch = 0, snapshot = 4 (`ev-l2-001`, `ev-l2-002`, `ev-l2-003`, `ev-l2-004`). Causa raíz demostrada: discrepancia de predicado en `SnapshotReadV2Service.php` (`OR ocurrido_at_utc IS NULL`), que incluye eventos históricos con fecha nula independientemente del filtro temporal, mientras `PunchEventReadV2Controller.php` filtra estrictamente por rango UTC.
- **Auditoría de Endpoint Level 2:** Endpoint `GET /api/v2/level2/window-status` tiene contrato congelado (`docs/v2/LEVEL2_LECTOR_IMPLEMENTATION_HANDOFF_V1.0.md`) que explícitamente designa invocador humano Portal3 con User JWT y permiso `biometricos.leer`. La implementación actual en `Level2ServerController.php` delega erróneamente a `authorizeTemporaryAccess` (`acceso-temporal`). Corrección en espera de decisión del propietario.
- **Documentación Reconciliada:** Actualizados los documentos canónicos de estado, ledger, roadmap y estatus con la secuencia Portal3 acordada (P03, P04A/P3-A, P04B/P3-B, P04C/P3-C+D, P04D/P3-E, P05, P06).
- **Pruebas y Regresión:**
  - SRA01–SRA16: 16 PASS / 0 FAIL.
  - Level 1 Snapshot Regression: 21 PASS / 0 FAIL.
  - Level 2 Server API: 16 PASS / 0 FAIL.
  - Level 2 Ingestion: 9 PASS / 0 FAIL.
  - Punch Read: 11 PASS / 0 FAIL.
  - SEC-L03: 34 PASS / 0 FAIL.
  - Temporary Access: 62 PASS / 0 FAIL.
  - Timezone Read Endpoint: 23 PASS / 0 FAIL.
  - Timezone Authority: 25 PASS / 0 FAIL.
  - Shift Scheduling Schema: 20 PASS / 0 FAIL.
  - PHP Lint: PASS en todos los archivos.
- **Invariantes:** Cero modificaciones a Architecture Freeze o Contratos congelados. Cero modificaciones a esquemas de BD o ACL persistente. Cero acciones en producción. Sin staging, commit ni push.

## 2026-10-13 — Level 1 Snapshot Authorization Contract Compliance Remediation
- **Activity:** `CHECADOR_V2_LEVEL1_SNAPSHOT_AUTHORIZATION_CONTRACT_COMPLIANCE_REMEDIATION` (and `CHECADOR_V2_LEVEL1_SNAPSHOT_AUTHORIZATION_REMEDIATION_RESUME_AFTER_INTERRUPTION`)
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT
- **PREVIOUS_RUNTIME_DEFECT:** Snapshot Level 1 authorization (`POST /api/v2/punch-events/read-snapshots` and `GET /api/v2/punch-events/read-snapshots/{token}/events`) incorrectly depended on `acceso-temporal` via delegation to `Portal3JwtAuthHelper::authorizeTemporaryAccess()`.
- **CORRECTED_RUNTIME:** Snapshot Level 1 authorization uses `biometricos.leer` and canonical workplace scope (`op_rh_localidades.id`) per frozen contract `docs/v2/PUNCH_EVENTS_SNAPSHOT_READ_API_CONTRACT_V2.4_LEVEL1.md` via `Portal3JwtAuthHelper::authorizeBiometricos()`.
- **Archivos Modificados:**
  - `modelo/v2/Portal3JwtAuthHelper.php`: Añadido método helper `authorizeBiometricos()` con validación estricta de módulo funcional `biometricos`, precedencia directa de usuario sobre puesto, y resolución de alcance de estación. `authorizeTemporaryAccess()` preservado intacto.
  - `modelo/v2/SnapshotReadV2Service.php`: `autorizarAccesoBiometricos()` actualizado para delegar a `Portal3JwtAuthHelper::authorizeBiometricos()`.
  - `tests/v2_snapshot_read_api_tests.php`: Adaptado fixture para incluir configuración de módulo `biometricos`.
- **Archivos Creados:**
  - `tests/v2_snapshot_authorization_compliance_tests.php`: Suite completa SRA01–SRA16 (16/16 PASS).
- **Pruebas y Verificación:**
  - SRA01–SRA16: 16 PASS / 0 FAIL.
  - Snapshot Regression: 21 PASS / 0 FAIL.
  - SEC-L03 Regression: 34 PASS / 0 FAIL.
  - SEC-A Regression: 12 PASS / 0 FAIL.
  - SEC-D1 Regression: 20 PASS / 0 FAIL.
  - SEC-F01 Regression: 12 PASS / 0 FAIL.
  - Punch Read Regression: 11 PASS / 0 FAIL.
  - Temporary Access Regression: 62 PASS / 0 FAIL.
  - API Development Smoke: PASS (POST 201 Created READY, GET 200 OK 4 items).
  - Portal3 P04 Real Smoke: PASS (Timezone 200, Snapshot Create 201, Snapshot Page 200, 4 items).
  - Portal3 P04 Focused Suite: 32 PASS / 0 FAIL.
  - Portal3 P03 Regression: 30 PASS / 0 FAIL.
  - Portal3 Checador Access Regression: 22 PASS / 0 FAIL.
  - Portal3 Security Regression: 237 PASS / 0 FAIL.
- **Invariantes:** Cero modificaciones a Architecture Freeze o Contratos congelados. Cero modificaciones a datos de ACL ni esquemas de BD. Cero acciones en producción. Sin staging, commit ni push.

## 2026-10-12 — Workplace Timezone Business Mapping Development Apply
- **Activity:** `CHECADOR_V2_WORKPLACE_TIMEZONE_BUSINESS_MAPPING_DEVELOPMENT_APPLY`
- **Estado:** CLOSED_VERIFIED_DEVELOPMENT (authorized development database configuration and full regression verification; production untouched)
- **Base de Datos:** `bd_admongas` en host local `fedora` (MariaDB 11.8.8-MariaDB).
- **Mapeos Aplicados:** 8 registros atómicos insertados en `op_rh_v2_localidades_zonas_horarias` para `op_rh_localidades.id` (1, 2, 3, 4, 5, 6, 7, 14) con `timezone_iana = 'America/Mexico_City'`, `valido_desde = '2026-10-12'`, `valido_hasta = NULL`.
- **Verificación de Endpoint:** `GET /api/v2/workplaces/{id}/timezone?date=2026-10-12` verificado para los 8 centros de trabajo (200 OK con ventana UTC `[2026-10-12T06:00:00Z, 2026-10-13T06:00:00Z)`). Verificación de fecha previa pre-efectiva `2026-10-11` falla cerrado con `404 WORKPLACE_TIMEZONE_UNRESOLVED`. Scope y autorización de JWT independientes intactos.
- **Pruebas:** Suites TZR01–TZR20 (23/23 PASS), SEC-L03 (34/34 PASS), SEC-A (12/12 PASS), SEC-B (15/15 PASS), SEC-D1 (20/20 PASS), SEC-F01 (12/12 PASS) y Punch Read API (11/11 PASS) al 100%.
- **Invariantes:** Cero backfill histórico (fechas anteriores a 2026-10-12 permanecen no resueltas). Cero fallbacks globales a nivel de sistema. Cero cambios en producción. Sin staging, commit ni push.

## 2026-10-12 — Workplace Timezone Read Endpoint Implementation
- **Activity:** `CHECADOR_V2_WORKPLACE_TIMEZONE_READ_ENDPOINT_IMPLEMENTATION`
- **Estado:** CLOSED_VERIFIED (implementation and verified isolated runtime tests; production untouched)
- **Archivos:**
  - Creado: `modelo/v2/WorkplaceTimezoneReadV2Controller.php`
  - Creado: `tests/v2_workplace_timezone_read_endpoint_tests.php`
  - Modificado: `index.php` (enrutamiento `GET /api/v2/workplaces/{workplace_id}/timezone?date=YYYY-MM-DD` preservando segmentos '0' en rutas)
- **Decisión:** Implementa de forma estricta el contrato congelado `docs/v2/WORKPLACE_TIMEZONE_READ_API_CONTRACT_V1.0.md` (SHA-256: `27ee027aaa8358c3510693475f302bbdbbb526d289d81e3d1a2e132ee3d32f01`). Autenticación vía JWT de Portal3 con validación independiente de permisos funcionales (`biometricos.leer`) y alcance de estación en el espacio `op_rh_localidades.id`. Cálculo de ventana civil local independiente a UTC con protección DST. Falla cerrado con códigos deterministas (`BAD_DATE`, `INVALID_WORKPLACE_ID`, `UNAUTHORIZED`, `FUNCTION_PERMISSION_DENIED`, `WORKPLACE_SCOPE_DENIED`, `WORKPLACE_NOT_FOUND`, `WORKPLACE_TIMEZONE_UNRESOLVED`, `WORKPLACE_TIMEZONE_AMBIGUOUS`, `WORKPLACE_TIMEZONE_INVALID`, `INTERNAL_ERROR`).
- **Pruebas:** TZR01–TZR20 más pruebas de seguridad de entrada (23/23 PASS) en base de datos desechable aislada con ejecución vía php-cgi. Regresiones SEC-L03 (34/34 PASS), SEC-A (12/12 PASS), SEC-B (15/15 PASS), SEC-D1 (20/20 PASS), SEC-F01 (12/12 PASS), Timezone Authority (25/25 PASS) y Punch Read API (11/11 PASS) verificadas al 100%.
- **Invariantes:** Cero mapeos reales de negocio insertados (estado: PENDING_APPROVAL). Cero modificaciones a esquemas de base de datos o datos persistentes. Cero fallbacks globales a America/Mexico_City. Sin staging, commit ni push.

## 2026-10-12 — V2.7 Workplace Timezone Authority Schema and Runtime
- **Activity:** `CHECADOR_V2_7_WORKPLACE_TIMEZONE_SCHEMA_RUNTIME_IMPLEMENTATION_NO_BACKFILL`
- **Estado:** CLOSED LOCAL (implementation and isolated disposable-DB verification; production and persistent DEVELOPMENT untouched)
- **Archivos:** Added the effective-dated `op_rh_v2_localidades_zonas_horarias` additive migration, fail-closed rollback marker, `WorkplaceTimezoneAuthorityService`, canonical `ScheduleResolutionService` lookup, and focused isolated runtime/schema tests.
- **Decisión:** `op_rh_localidades.id` plus `(id_localidad, fecha_jornada_local)` is the scheduling authority. Device timezone remains diagnostic metadata; missing, invalid, or ambiguous authority reuses `WORKPLACE_TIMEZONE_UNRESOLVED`; no business mappings were inserted.
- **Pruebas:** TZ01–TZ15 and schema gates executed only in a uniquely named disposable database, which was removed after the run. Materialized `timezone_local` snapshots remain immutable.
- **Invariantes:** Architecture Freeze and Workplace Timezone Addendum were not modified; no production action, persistent DEVELOPMENT DDL/DML, staging, commit, or push.

## 2026-10-09 — V2.7 Workplace Timezone Authority Governance Decision
- **Activity:** `CHECADOR_V2_7_WORKPLACE_TIMEZONE_AUTHORITY_GOVERNANCE_DECISION`
- **Estado:** COMPLETE (narrow governance clarification and proposed physical model; implementation not authorized)
- **Documentación Creada:** `docs/architecture/CHECADOR_V2_WORKPLACE_TIMEZONE_AUTHORITY_ADDENDUM_V1.0.md`
- **Decisión:** `op_rh_localidades.id` is canonical Workplace identity; effective-dated Workplace IANA timezone is authoritative; device timezone and global defaults cannot replace missing authority; unresolved configuration reuses `WORKPLACE_TIMEZONE_UNRESOLVED`.
- **Invariantes:** No Architecture Freeze edits, runtime/schema/migration/backfill/test changes, database access, production actions, staging, commit, or push. Existing dirty work was preserved.

## 2026-10-09 — V2.7 Workplace Timezone Physical Model Review and Addendum Freeze
- **Activity:** `CHECADOR_V2_7_WORKPLACE_TIMEZONE_PHYSICAL_MODEL_REVIEW_AND_ADDENDUM_FREEZE`
- **Estado:** FROZEN V1.0 (`docs/architecture/CHECADOR_V2_WORKPLACE_TIMEZONE_AUTHORITY_ADDENDUM_V1.0.md`, SHA-256: `e2f8d7d8b09ee9a40764aeef580e3ffd0aa1cee87484a412644fb8ce4b33525a`)
- **Validación:** Read-only DEVELOPMENT identity verified as MariaDB 11.8.8, `bd_admongas`, host `fedora`, port `3306`; `op_rh_localidades` is InnoDB with signed `INT(11) NOT NULL AUTO_INCREMENT` PK `id`. Effective dates align with existing V2 `DATE` conventions.
- **Modelo congelado:** `op_rh_v2_localidades_zonas_horarias`; `UNIQUE(id_localidad,valido_desde)` supports temporal lookup and FK prefix, so no duplicate lookup index is proposed. Non-overlap and the single open-ended interval rule use serialized InnoDB parent-row locking and locking reads.
- **Ajustes documentales:** Exact SQL types, case-sensitive IANA semantics, overlap predicate, concurrency rule, approved mapping input, and future removal of the global `timezone_local` database default are recorded in the addendum.
- **Invariantes:** No database writes, migration, runtime/test change, Architecture Freeze edit, staging, commit, push, or production action. Pre-existing local changes were preserved.

## 2026-10-07 — V2.6-S Legacy & Payroll Parallel Comparison Physical Model Design
- **Activity:** V2_6_S_LEGACY_PAYROLL_PARALLEL_COMPARISON_PHYSICAL_MODEL_DESIGN
- **Estado:** COMPLETE (FROZEN_V1.0 en `docs/architecture/CHECADOR_V2_PARALLEL_COMPARISON_PHYSICAL_MODEL_V1.0.md`, SHA256: `def2bc34d445c3eb0677a71e9eaefe978cc1c0f2892c8a16516e45df192b6a37`)
- **Documentación Creada:**
  - `docs/architecture/CHECADOR_V2_PARALLEL_COMPARISON_PHYSICAL_MODEL_V1.0.md`: Especificación del diseño de modelo físico para persistencia aditiva de comparaciones en 4 tablas (`op_rh_v2_comparaciones_encabezado`, `op_rh_v2_comparaciones_legacy_capturas`, `op_rh_v2_comparaciones_legacy_incidencias`, `op_rh_v2_comparaciones_discrepancias`) con capturas de fotos históricas inmutables de registros de asistencia e incidencias legacy.
- **Invariantes Garantizadas:**
  - Cero código PHP, SQL o archivos de migración creados o ejecutados.
  - Cero modificaciones a tablas físicas legacy (`op_rh_personal_asistencia`).
  - Cero campos de montos pagables, salario o aprobación de tiempo extra incluidos.
  - Cero alteración a marcaciones crudas, turnos programados, pareos P1, cálculos P2 o evaluaciones V2.5.

---

## 2026-10-07 — V2.6 Legacy & Payroll Parallel Comparison Adapter Contract Freeze
- **Activity:** V2_6_LEGACY_PAYROLL_PARALLEL_COMPARISON_CONTRACT_DISCOVERY
- **Estado:** COMPLETE (FROZEN_V1.0 en `docs/v2/CHECADOR_V2_LEGACY_PAYROLL_PARALLEL_COMPARISON_ADAPTER_CONTRACT_V1.0.md`, SHA256: `1e9ec3783b29b09116179168cb45695bf56330ac306bf9cdac81aef49bf09917`)
- **Documentación Creada:**
  - `docs/v2/CHECADOR_V2_LEGACY_PAYROLL_PARALLEL_COMPARISON_ADAPTER_CONTRACT_V1.0.md`: Especificación contractual del adaptador de comparación paralela entre evaluaciones administrativas V2.5 (`op_rh_v2_evaluaciones_administrativas`) y registros de asistencia legacy (`op_rh_personal_asistencia`, `op_rh_personal_asistencia_incidencia`) bajo la regla estricta de `comparación paralela sin afectar nómina`.
- **Invariantes Garantizadas:**
  - Cero código de runtime, controladores o rutas de API REST pública expuestas.
  - Cero cambios o migraciones de esquemas de base de datos creados.
  - Cero cálculos monetarios, montos pagables o alteraciones a nómina.
  - Cero mutaciones a tablas de base de datos legacy.
  - Inmutabilidad total de marcaciones crudas, turnos programados, pareos P1, cálculos P2 y evaluaciones V2.5.

---

## 2026-10-07 — V2.5 Administrative Incidence & Evaluation Runtime Engine Implementation
- **Activity:** V2_5_ADMINISTRATIVE_INCIDENCE_EVALUATION_RUNTIME_IMPLEMENTATION
- **Estado:** COMPLETE (10/10 Runtime Test Blocks PASS in `tests/v2_administrative_runtime_tests.php`)
- **Componentes Implementados:**
  - `modelo/v2/journey/AdministrativeEvaluationService.php`: Servicio de dominio interno para gestión de maestro/revisiones de incidencias (`createIncidenceMaster`, `createIncidenceRevision`), materialización diaria de aplicaciones por turno (`applyIncidenceRevisionToShifts`), registro de linaje inmutable de ajustes administrativos (`createAdjustmentRevision`), y motor de decisiones y persistencia de evaluaciones administrativas (`evaluateCalculationRevision`).
  - `tests/v2_administrative_runtime_tests.php`: Suite de 10 bloques de prueba validando creación de incidencias, aplicación a turnos, linaje de ajustes, asociación exacta de proveniencia (`op_rh_v2_evaluaciones_incidencias`, `op_rh_v2_evaluaciones_ajustes`), derivación determinista de FALTA, detección de contradicciones (`CONTRADICTION_DETECTED`), resolución de conflictos por solapamiento (`OVERLAP_CONFLICT`), inmunidad para turnos DAY_OFF/UNSCHEDULED e idempotencia mediante huellas SHA256.
- **Invariantes Garantizadas:**
  - Cero controladores o rutas de API REST pública expuestas.
  - Cero cambios o migraciones de esquemas de base de datos (Las migraciones 000003 y 000004 permanecen 100% inalteradas byte por byte).
  - Cero cálculos monetarios o efectos de nómina.
  - Inmutabilidad total de marcaciones crudas, turnos programados, pareos P1 y cálculos P2.

---

## 2026-10-07 — V2.5-MA Administrative Incidences Provenance Additive Schema Implementation
- **Activity:** V2_5_MA_ADMINISTRATIVE_INCIDENCES_PROVENANCE_ADDITIVE_SCHEMA_IMPLEMENTATION
- **Estado:** COMPLETE (7/7 Test Blocks PASS in `tests/v2_administrative_provenance_schema_tests.php` covering 44 physical addendum invariants)
- **Componentes Implementados:**
  - `migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql`: Migración UP aditiva creando 2 tablas de asociación inmutables (`op_rh_v2_evaluaciones_incidencias`, `op_rh_v2_evaluaciones_ajustes`) y añadiendo columnas de linaje de revisiones de ajustes (`uuid_ajuste_logico`, `revision_numero`, `estado_ajuste`, `id_ajuste_anterior`) con backfill determinista para filas de 000003.
  - `migraciones/v2/2026_10_07_000004_rollback_v2_administrative_provenance_tables.sql`: Migración DOWN aditiva eliminando tablas de asociación y columnas de linaje sin eliminar las 5 tablas base de 000003.
  - `tests/v2_administrative_provenance_schema_tests.php`: Suite de 7 bloques de prueba validando asociación exacta de proveniencia, semántica de conjunto vacío `[]` (0 filas asociadas), invariante de no alteración retroactiva sobre evaluaciones previas E1, linaje de revisiones de ajustes N+1, restricciones `ON DELETE RESTRICT` y reconstrucción determinista de huellas SHA256.
- **Invariantes Garantizadas:**
  - Migración 000003 permanece 100% inalterada e idéntica byte por byte (SHA256: `fcac402726488349479b0c95360980ff67d2ca8acb846e9df5f5643ac7b9efbf`).
  - Cero código de runtime de evaluación administrativa implementado.
  - Cero endpoints de API pública autorizados o creados.
  - Cero alteraciones o reescrituras a marcaciones crudas, turnos programados, pareos P1 o cálculos P2.

---

## 2026-10-07 — V2.5-M Administrative Incidences & Adjustments Physical Schema Implementation
- **Activity:** V2_5_M_ADMINISTRATIVE_INCIDENCES_SCHEMA_IMPLEMENTATION
- **Estado:** COMPLETE (10/10 Schema Test Blocks PASS covering 52 physical invariants)
- **Componentes Implementados:**
  - `migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql`: Migración UP creando 5 tablas físicas (`op_rh_v2_incidencias_maestro`, `op_rh_v2_incidencias_revisiones`, `op_rh_v2_incidencias_aplicaciones`, `op_rh_v2_ajustes_administrativos`, `op_rh_v2_evaluaciones_administrativas`) y 2 disparadores de inmutabilidad (`tg_op_rh_v2_evaluaciones_admin_no_update`, `tg_op_rh_v2_evaluaciones_admin_no_delete`).
  - `migraciones/v2/2026_10_07_000003_rollback_v2_administrative_incidences_tables.sql`: Migración DOWN idempotente eliminando disparadores y tablas en orden inverso de claves foráneas.
  - `tests/v2_administrative_incidences_schema_tests.php`: Suite de pruebas automatizadas que valida la creación de esquemas, compatibilidad exacta de tipos FK, persistencia de rango maestro para incidencias multidía, aplicaciones diarias por turno, horas interpretadas aisladas de marcaciones crudas, evaluaciones administrativas inmutables append-only con huella SHA256 y banderas `FALTA`/`CONTRADICTION_DETECTED`/`REVIEW_REQUIRED`, protección contra eliminación en cascada (`ON DELETE RESTRICT`) e idempotencia de reversión.
- **Invariantes Garantizadas:**
  - Cero código de runtime de evaluación administrativa implementado.
  - Cero endpoints de API pública autorizados o creados.
  - Cero alteraciones o reescrituras a marcaciones crudas, turnos programados, pareos P1 o cálculos P2.
  - Cero columnas de cálculos monetarios o de nómina.

---

## 2026-10-07 — V2.4-P2 Motor de Jornada Journey Calculation Runtime Implementation
- **Activity:** V2_4_P2_MOTOR_DE_JORNADA_CALCULATION_RUNTIME_IMPLEMENTATION
- **Estado:** COMPLETE (14/14 Runtime Tests PASS, 30/30 Schema Tests PASS)
- **Componentes Implementados:**
  - `modelo/v2/journey/JourneyCalculationService.php`: Servicio interno del dominio para consumo de `ScheduledShift` e historial inmutable de pareos P1 (`op_rh_v2_pareos_jornada`), cálculo de duración trabajada en segundos (`segundos_trabajados_totales`), deltas de llegada/salida (`delta_llegada_segundos`, `delta_salida_segundos`), agregación de jornada dividida (excluyendo intervalos no trabajados), matemática exacta de timestamps UTC para turnos nocturnos que cruzan la medianoche, manejo de `PARTIAL_DATA` sin fabricar marcaciones sintéticas, `DAY_OFF_RECORDED` (0s programados), `UNSCHEDULED_RECORDED` (NULL programados), `UNMATCHED_NO_PUNCHES` (sin emitir FALTA), versionado por turno (`revision_numero`), huellas SHA256 para idempotencia (`fingerprint_ejecucion`) y persistencia append-only en `op_rh_v2_calculos_jornada` y `op_rh_v2_calculos_segmentos`.
  - `tests/v2_journey_calculation_runtime_tests.php`: Suite de 14 pruebas de runtime en comparación paralela sin afectar nómina validando todas las invariantes físicas y de dominio.
- **Invariantes Garantizadas:**
  - Cero endpoints de API pública autorizados o creados.
  - Cero cambios o migraciones de base de datos ejecutados.
  - Cero emisión de FALTA, RETARDO, SALIDA ANTICIPADA o montos pagables/monetarios de nómina.
  - Inmutabilidad total de marcaciones crudas, turnos programados e historial de pareos P1.

---

## 2026-10-01 — V2.2-G8-A2 API Temporary Access Strict Contract Remediation
- **Slice:** G8-A2_TEMPORARY_ACCESS_STRICT_CONTRACT_REMEDIATION
- **Estado:** COMPLETE (56/56 Tests PASS, Baseline 18/18 Tests PASS)
- **Remediación:**
  - El primer intento de implementación G8-A falló la auditoría de conformidad contractual G8-A1 (Rutas erróneas, falta de cancel, falta de request_uuid/validation_uuid en el cliente, modelo de base de datos con 2 tablas no contractuales y estados no oficiales).
  - G8-A2 corrigió integralmente la implementación del API para alinearse 100% con `TEMPORARY_ACCESS_API_CONTRACT.md` V1.0 y `CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md`.
- **Tablas Creadas:**
  - `op_rh_v2_solicitudes_acceso_temporal` (Única tabla física contractual).
  - La tabla previa `op_rh_v2_pins_acceso_temporal` fue eliminada del diseño y del script de migración.
- **Archivos Creados / Modificados:**
  - `migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql` (Actualizado a modelo estricto de 1 sola tabla V1.0).
  - `migraciones/v2/2026_10_01_000001_rollback_v2_temporary_access_tables.sql`
  - `modelo/v2/Portal3JwtAuthHelper.php` (Validación de firma, `iss=portal3_auth`, `exp`, `type=access`, `sub`).
  - `modelo/v2/TemporaryAccessV2Service.php` (Transiciones exactas V1.0, idempotencia por `request_uuid` y `validation_uuid` para Lost ACK).
  - `modelo/v2/TemporaryAccessV2Controller.php` (Implementación de los 6 endpoints contractuales exactos).
  - `index.php` (Ruteo estricto con `request_uuid` en path).
  - `tests/run_v2_temporary_access_tests.php` (Runner de 56 pruebas de remediación).
- **Rutas Oficiales Físicamente Implementadas:**
  1. `POST /api/v2/temporary-access/requests`
  2. `GET /api/v2/temporary-access/requests`
  3. `POST /api/v2/temporary-access/requests/{request_uuid}/authorize`
  4. `POST /api/v2/temporary-access/requests/{request_uuid}/reject`
  5. `POST /api/v2/temporary-access/requests/{request_uuid}/cancel`
  6. `POST /api/v2/temporary-access/validate`

---

## 2026-09-28 — V2.1 API Raw Punch Ingestion
- **Slice:** API_V2_RAW_PUNCH_INGESTION
- **Estado:** COMPLETE (18/18 Tests PASS)
- **Tablas Creadas:**
  - `op_rh_v2_dispositivos`
  - `op_rh_v2_dispositivo_credenciales`
  - `op_rh_v2_dispositivo_identidad_personal`
  - `op_rh_v2_marcaciones_crudas`
- **Archivos Creados:**
  - `migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql`
  - `migraciones/v2/2026_09_28_000001_rollback_v2_raw_punch_tables.sql`
  - `modelo/v2/DispositivoV2.php`
  - `modelo/v2/PunchEventV2.php`
  - `modelo/v2/IngestaPunchV2Controller.php`
  - `docs/v2/PUNCH_EVENTS_INGESTION_API.md`
  - `tests/run_v2_tests.php`

---

## 2026-09-28 — HOTFIX Routing API V2
- **Problema:** Solicitudes al endpoint desplegado retornaban error HTTP 404.
- **Causa Raíz:** `index.php` evaluaba únicamente la condición `$partes_ruta[0] == 'portal-api-v.2.0'`, mientras que el deployment público sirve bajo `portal-api-v.1.0.1`.
- **Archivos Modificados:**
  - `index.php` (Actualización de la condición de ruteo para permitir ambos segmentos `portal-api-v.1.0.1` y `portal-api-v.2.0`).

## 2026-11-02 — M03 Authorization Regression Reconciliation
- **Activity:** `CHECADOR_V2_M03_OPERATIONAL_COMPLETION_V1`
- **Change:** Reworked the static write/read authorization contract test to assert each route's current addendum-authorized capability: template administration, station-scoped schedule edits, and legacy materialization permission. It now verifies the authorized addendum text, JWT checks, station scoping, and specific read gates.
- **Former failures:** All six failures were obsolete assertions predating the approved permission addendum; no authorization-code defect was found. New focused static suite: 31/31 PASS. Scheduling authorization 23/23, read-scope 25/25, membership coverage 8/8, and Portal M03 capture regression 24/24 PASS.
- **Idempotency boundary:** The frozen Shift Scheduling API Contract V1.0 specifies optional `X-Idempotency-Key` only for template creation. Assignment creation has exact-payload idempotency/overlap protection but no key-based replay or conflicting-key contract. Portal3's `Idempotency-Key` header remains unconsumed for assignments. No undocumented key store, migration, or contract change was introduced; assignment-level key semantics require an approved extension defining key scope, replay, conflict, and persistence.
- **Close/replace and workforce:** Real DB close/replace tests remain unrun because the existing runtime suite drops/recreates Shift Scheduling and Journey tables and no isolated test DB is configured. Only previously verified QA membership records (1004–1008) are available; no operative staff schedule was invented or persisted. QA assignment ID 1 and the 89 original punch UUIDs remain unchanged; no database writes occurred in this activity.
- **Scope:** Regression test and documentation only. The previous authenticated browser evidence remains valid because no Portal runtime/UI code changed; M03 is not declared operationally complete, and visual approval remains pending. No commit or push.

## 2026-11-04 — M04 Global Template Station Customization

- **Approval:** Development-only cross-project implementation approved for source addendum SHA-256 `96744a64edecbde0a63fa5c55756b44e56d03dabbd00e61f8c89acc443a1846b`; reconciled synchronized copies SHA-256 `651a8b963f39d60663999e12c962fee0ec1ac4a6325b27ac55b7902d923a854e`.
- **Schema:** Added `op_rh_v2_shift_template_station_lineage` via additive migration `2026_11_04_000001_create_v2_shift_template_station_lineage.sql`; unique station/source and station/local keys prevent duplicate derivations.
- **API:** Extended the existing authorized shift-template writer for explicit global-source customization, transactional immutable lineage, API-generated station-local identity and duplicate readback. Local version detail exposes provenance within authorized station scope.
- **Validation:** One local QA copy and one subsequent local version edit persisted in `bd_admongas`; the source GLOBAL row/version and six existing assignments remained unchanged. Duplicate retry returned the same local identity. Focused API tests 11/11 and authenticated Chrome E2E passed for Encargado and Dirección; see Activity Ledger Entry 061.
- **Protected:** No production, Architecture Freeze/J1/J2, Legacy writer, assignment, PunchEvent, Journey or global POST gate changes; no commit or push.

## 2026-11-04 — M03 Shift Audit UTC Timestamp Remediation
- **Root cause:** Shift assignment rows explicitly used `UTC_TIMESTAMP()`, while all four canonical inserts into `op_rh_v2_turnos_audit_log` omitted `recorded_at_utc` and inherited `DEFAULT CURRENT_TIMESTAMP`. The development MariaDB session timezone was `SYSTEM` (UTC−06:00); both columns are `DATETIME`, so MariaDB stored the local wall time without conversion.
- **Fix:** Assignment CREATE and template CUSTOMIZE_GLOBAL, CREATE, and VERSION audit inserts now supply `recorded_at_utc = UTC_TIMESTAMP()` explicitly. No timezone compensation, global session change, schema change, or historical rewrite was made.
- **Scope:** The separate device access-attempt audit receives an explicit server-created UTC timestamp; this defect was confined to the shift audit table's canonical writers.
- **Validation:** Added `tests/v2_shift_audit_utc_timestamp_tests.php`; source assertions cover all four audit writers and the assignment writer. Read-only local MariaDB checks confirmed `bd_admongas`, `DATETIME` column types, and invariant UTC time with session zones `+00:00`, `+05:30`, and `-06:00`. Existing worker 1006 readback found seven assignments and seven CREATE audits, each with the historical 21,600-second offset; records were left unchanged.
- **Protected:** No assignments, schedules, attendance results, permissions, production data, contracts, or Architecture Freeze files changed; no commit or push.

## 2026-11-05 — M03 Permanent Replacement Actor and Audit Remediation
- **Activity:** `CHECADOR_V2_M03_PERMANENT_SCHEDULE_CHANGE_AUDIT_REMEDIATION_V1`
- **Root cause:** The approved `/api/v2/shift-assignments/{id}/replace` path authenticated and scoped the caller but did not pass the JWT-derived actor into `ShiftAssignmentService::replaceAssignment()`. The successor insert therefore left `creado_por_usuario_id` NULL and emitted no replacement audit event.
- **Fix:** The controller now forwards the validated actor ID. The canonical replacement transaction records `actualizado_por_usuario_id` on the closed source, persists `creado_por_usuario_id` on the successor, and appends `CLOSE` and `REPLACE` audit events with source/successor linkage and explicit `UTC_TIMESTAMP()` values. Audit preparation, insert, and readback failures throw and roll back the complete close/replacement transaction.
- **Portal3:** `ChecadorDailyReadService::replaceShiftAssignment()` now requires actor and audit readback metadata before reporting replacement success; no client-provided actor is accepted.
- **Schema:** No new migration was required; the approved M03/M04 additive schema already contains actor columns and `op_rh_v2_turnos_audit_log`. Existing historical QA assignment 30 was not rewritten.
- **Validation:** API static contract tests `13/13 PASS`, PHP syntax checks PASS. Real QA Chrome/MariaDB replacement completed for worker 1006, source assignment 22, and successor assignment 31 on Tuesday 2026-12-01: Portal3 returned HTTP 303, the successor persisted `creado_por_usuario_id=33`, the source persisted `actualizado_por_usuario_id=33`, and audit rows 33 (`CLOSE`) and 34 (`REPLACE`) were read back with actor 33 and the same UTC instant `2026-11-05 00:46:23`. A second active Tuesday assignment was not created; the exact-match idempotent service branch and replay-without-insert checks are covered by the focused test. Dirección remained read-only in the authenticated read path. The existing Portal3 M03 regression remained `33/33 PASS`.
- **Protected:** No production, M04, Legacy schedules, PunchEvents, permissions, Architecture Freeze or J2 changes; no commit or push.

## 2026-11-05 — M04 Autolavado Local Template Scope
- **Activity:** `CHECADOR_V2_M04_AUTOLAVADO_ACTIVACION_FUNCIONAL`
- **Authorization:** The responsible owner's task explicitly authorized the Autolavado-only adaptation if required, with existing effective M04 permissions and no broadening to other departments. This entry records the task decision; it does not change Architecture Freeze V1.0, J1/J2, the shared implementation phase, or production authorization.
- **Canonical mapping:** Autolavado is `op_rh_localidades.id=9`, `numlista=10`, a department. Palo Solo is canonical locality 2, `numlista=1`. `tb_estaciones.id=9` is Ventura Puente and is not used as the Autolavado identity.
- **API implementation:** Template catalog list and detail now authorize the explicitly supported Autolavado scope and return only `STATION` rows for canonical locality 9. Template create/version uses the existing `STATION_TEMPLATE_ADMIN` permission after independently validating the existing Portal3 department scope; the scope is restricted to Autolavado and does not alter M03 assignment authorization. Dirección remains read-only. Global-template customization is denied in the department scope. No new endpoint or writer was introduced.
- **Schema/data:** No tables, columns, migrations, grants, or data changes. Existing `op_rh_v2_turnos_plantillas` `scope/id_estacion` representation is reused; `id_estacion` carries the canonical locality key already used by the model.
- **Validation:** PHP syntax PASS; API scheduling authorization 23/23, global template customization 11/11, and Autolavado scope contract regression 12/12 PASS. Runtime suite was not run because its bootstrap requires a separate disposable database, which this activity does not authorize. Authenticated Chrome Dirección confirmed the Autolavado selector state, an empty isolated catalog, and no write action. A valid Encargado browser session was unavailable; real template create/version and MariaDB write readback remain NOT VERIFIED. No POST was executed.
- **Portal3 integration:** Server-side scope/read integration and focused regressions are recorded in `docs/status/CHECADOR_V2_PORTAL3_STATUS.md` under the same activity.
- **Protected:** Palo Solo rows, M03 assignments, unrelated departments, ACL grants, production, Architecture Freeze/J1/J2 and M04 visual structure; no commit or push.

## 2026-11-05 — Autolavado M03/M04 access follow-up
- **Activity:** `CHECADOR_V2_AUTOLAVADO_M03_M04_ACCESS_FIX`.
- **Scope:** Explicit Autolavado locality 9 scheduling read/edit scope is returned only for the supported Encargado profile bound to Palo Solo and Dirección, only when the existing effective M03 permission and department ACL explicitly include locality 9. No wildcard, other department, global permission, or M04 grant is inferred.
- **Assignment integrity:** The canonical assignment create and replacement writers now require any non-rest template for locality 9 to be an active `STATION` template owned by locality 9. Other workstation assignment template validation is unchanged. This prevents cross-catalog use; it does not create assignments.
- **Operational guard:** M03 remains unavailable in Portal3 until locality 9 has an authoritative V2 timezone mapping. The local `op_rh_v2_localidades_zonas_horarias` read returned zero rows for locality 9. No timezone was inferred or inserted, and membership/effective-date validation remains fail-closed.
- **Validation:** scheduling authorization 23/23, template station-customization contract 11/11, Autolavado scope/unit/static checks 19/19; PHP syntax and `git diff --check` PASS. No runtime DB mutation test was run. Chrome Dirección confirmed M04 Autolavado catalog read with an empty local catalog and no write control; Encargado UI creation was not verified because no authenticated Encargado session was available. No POST or database write was performed.
- **Preserved:** Palo Solo scheduling path, global and station template data, memberships, assignments, grants, schemas, migrations, Freeze/J1/J2, and production.

### 2026-11-06 — PIN temporal operation permissions

- Recorded the approved development-only M07 addendum SHA-256 `87916221327e3f36195288213e5d941792d5a5e70bd90ef450fa9b87f34f7cc5` without changing its substantive content.
- Applied the approved action-to-permission mapping to API V2: queue read=`leer`, authorization=`crear`, cancellation=`eliminar`, rejection=`editar`; retained the narrowly approved legacy `editar` compatibility.
- Authorization regression: 40/40 PASS; direct Encargado rejection attempt returned 403. No live transition was made because no legitimate request was pending.
- No schema, migration, production, Architecture Freeze, J1/J2, or device authentication change.

## 2026-11-06 — M07 canonical locality / physical station scope fix
- Kept Portal3's canonical locality authorization result distinct from the physical station IDs stored on temporary-access requests.
- M07 list and transition handlers now pass only the uniquely mapped, currently authorized physical station IDs to the existing request service; canonical locality IDs remain available to Portal3 and are not used to filter physical-station request rows.
- Added regression coverage where canonical locality `801` maps to physical station `10`, asserting the different ID spaces and server-side request filtering.
- Validation: `tests/sec_l03_authorization_regression.php` 42/42 PASS; PHP syntax and `git diff --check` PASS. No API contract/schema change or station/ACL expansion.
- Shared-reader Palo Solo/Autolavado attribution remains unsupported: current request rows have no effective worker-locality field and the device identity mapping resolves only `id_personal`. Autolavado remains out of approved scope pending cross-project contractual approval.

## 2026-11-06 — Read-only administrative adjustment inventory (approved development slice)

- Approval: Implemented the read-only collection/detail contract whose approved Portal3 document SHA-256 is d7697b14416f60a157cf552acd4fdc70c06c0e86d98942eab3a11b4bff4c98ae.
- API: Added GET-only collection and detail projections, bounded filters/paging, deterministic ordering, persisted lineage/evaluation links, referential integrity checks, and delegated JWT authorization.
- ACL: Added an adjustment-specific evaluator that uses only direct or position grants for checador-v2-ajustes.leer; same-module direct deny wins, other-module grants do not affect inheritance. Current API module/grant/scope configuration is read at request time; no grant or configuration was inserted.
- Schema/data: No table, column, migration, data, legacy write, evaluation behavior, Architecture Freeze, J1/J2, or production change.
- Portal3 integration: Same-origin authenticated read routes and DataTables/detail UI call API through the existing delegated JWT read service; browser never calls API directly. The existing administrative-evaluation GET and operations were not changed.
- Validation: Focused authorization, syntax, and read-boundary tests recorded in the task report. No write or grant was performed. Real adjustment-row and authenticated browser verification remain dependent on existing data/grants and QA session availability.

## 2026-11-09 — Comodines canonical API stage 1 (development, disabled)

- Recorded express cross-project approval of addendum SHA-256 `0cd553e2dbb3eac43a9a221832bcdb5c51aa0a0d7f36b3af1f7e27eff10ef618`; synchronized source copies remained identical and were not edited.
- Added a dormant API V2 coverage-version writer, request/list/detail/history and authorize/reject/cancel handlers, dedicated JWT/grant/scope checks, and the opt-in `WORKER_EFFECTIVE` branch reusing `ScheduleResolutionService`. Existing ordinary effective-schedule behavior remains the default. Coverage-created assignments link to the exact coverage revision and are transactional with audit/readback.
- Added a fail-closed schema/feature gate. It requires exact opt-in, canonical dependencies, required columns/indexes/FK, InnoDB storage and audit vocabulary. The current development DB lacks the approved coverage schema, so the new API operations remain unavailable.
- Validation: isolated coverage policy 45/45; route/gate static 12/12; shift-scheduling authorization 23/23; changed PHP syntax and whitespace checks PASS. Existing broader scheduling write contract checks show 28/31 PASS with SWA03/SWA04/SWA17 unrelated to changed coverage files; no claim that suite is fully green.
- No migration, ACL grant, environment activation, operational/database write, Portal3 UI integration, production, Architecture Freeze, J1/J2, Legacy writer, M02–M07, Journey or PunchEvent change. The process environment flag is unset; feature remains disabled. No commit or push.


## 2026-11-09 — Comodines Stage 2 schema and regression review (migration not applied)

- Verified the exact approved addendum SHA in both projects; the contract document was not edited.
- Performed read-only information_schema verification against local `bd_admongas` / MariaDB 11.8.8. The up/preflight/postflight and rollback proposals are in `docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_PROPOSAL_2026-11-09.sql` and `docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_ROLLBACK_PROPOSAL_2026-11-09.sql`. The preflight SELECT-only section was run and all checks returned READY. DDL was not run; its MariaDB implicit commits and partial-failure recovery are explicitly documented.
- Fixed the dormant schema gate's comparison of MariaDB unsigned integer metadata (`int(10) unsigned`, `bigint(20) unsigned`). Added deterministic type-matching coverage; 8/8 pass. No API writer semantics or feature activation changed.
- Classified SWA03/SWA04/SWA17 as stale static expectations versus the approved template authorization helpers; full suite remains 28/31. The unrelated tests and template handlers were not changed.
- Focused coverage policy 45/45, route/gate 12/12, schema gate types 8/8, scheduling authorization 23/23, M04 customization 11/11, Autolavado scope 19/19, assignment read scope 25/25 and worker membership 8/8 passed. No runtime writes, migration, grants, activation, production or commit/push.

## 2026-11-09 — Shift-template local-write authorization boundary

- **Root cause:** the global checador.plantillas.administrar path forwarded client scope=STATION and id_estacion to local template creation/versioning without station-template authorization or canonical locality validation.
- **Fix:** local writes now use the existing checador.turnos.estacion.administrar authorizer and validate the requested canonical locality against the server-resolved scope before returning write context. Encargado retains only its authorized local scope; Dirección remains read-only. Global catalog writes retain checador.plantillas.administrar and now return scope=GLOBAL with station_id=NULL, ignoring any client locality value.
- **Input handling:** invalid scope and non-integer/non-positive id_estacion are rejected before any writer is invoked.
- **Validation:** SWA 31/31; scheduling authorization 23/23; M04 station customization 11/11; Autolavado scope 19/19; assignment read scope 25/25; worker-membership coverage 8/8; Comodines policy 45/45, route/gate 12/12, schema gate 8/8; PHP syntax and git diff --check PASS. No live HTTP/DB write test was run.
- **Existing unrelated regression:** v2_effective_schedule_authorization_runtime_tests.php remains 17/20; ESA01, ESA05, and ESA20 still assert pre-addendum biometricos.* authorization expectations and were not changed.
- **Protected:** No contracts, Architecture Freeze, J1/J2, grants, database, migration, Comodines activation, Portal3, production, or other functional modules changed. No commit or push.


## 2026-11-09 — Comodines Stage 3 development schema migration

- **Authorization:** Explicit owner authorization applied only to local development database `bd_admongas`; approved Workplace Coverage addendum SHA-256 `0cd553e2dbb3eac43a9a221832bcdb5c51aa0a0d7f36b3af1f7e27eff10ef618`.
- **Backup:** Full development dump verified at `/tmp/checador-v2-comodines-backup-20261109_185535/bd_admongas.sql`, SHA-256 `510bd98acd701c7160334a80d166e9853c96740a3ef81019a40ed4ae5d8d2c5a`; directory mode 0700 and file mode 0600.
- **Schema:** Applied the three approved additive DDL statements from `docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_PROPOSAL_2026-11-09.sql`: create `op_rh_v2_worker_workplace_coverage_versions`; add nullable `id_cobertura_version`, index and FK to `op_rh_v2_turnos_asignaciones`; extend `op_rh_v2_turnos_audit_log.entity_type` with `WORKPLACE_COVERAGE`. Postflight verified InnoDB, column types, constraints, indexes, and zero coverage rows/linked assignments/coverage audit events.
- **Activation/data:** `CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED` remains unset/false. No grants, operational coverage rows, assignments, audit rows, memberships, templates, schedules, journeys, or incidence rows were written. Existing tables’ auto-increment values remained unchanged; no DML was executed.
- **Validation:** Development target and MariaDB 11.8.8 confirmed; every migration preflight check returned READY; no active InnoDB transaction or other active query on `bd_admongas` was present before execution. Coverage policy 45/45, coverage route 12/12, schema gate types 8/8, SWA 31/31, scheduling authorization 23/23, assignment replace audit 13/13, worker membership 8/8, and Portal3 Comodines focused regressions 50/50 passed. `v2_effective_schedule_authorization_runtime_tests.php` remains 17/20 with the previously known ESA01, ESA05 and ESA20 expectation failures. Destructive database schema/runtime suites were not run against the operational development database.
- **Protected:** No API/Portal3 functional code, permissions, feature flags, operational data, Architecture Freeze, J1/J2, production, preproduction, or Legacy tables changed; no commit or push.


## 2026-11-09 — Comodines Dirección-only V1.1 (development)

- **Approval:** The owner approved the Direction-only actor policy, same-user separate audited approval, and development-only implementation. V1.0 remains immutable. The final V1.1 companion is `docs/v2/CHECADOR_V2_COMODINES_DIRECCION_ONLY_ADDENDUM_DRAFT_V1.1.md`; its SHA-256 is recorded in the corresponding Portal3/API copies.
- **API:** Coverage policy now limits all four operations to authenticated position 13 with the operation-specific grant; position 6 is denied even if an old position grant remains. Request authorization checks both canonical home and coverage Workplaces against the current scope. Approval permits the same Direction user to authorize only through a separate `AUTHORIZE` transition; request creation remains `REQUESTED` and records its own audit event.
- **Portal3:** Coverage permission constants and a Direction-only grant helper back the Checador card, sidebar link, page route and internal handlers. Request, approval and cancellation actions are independently gated. Legacy Rol Comodines endpoints deny non-Direction actors.
- **Development ACL:** In `bd_admongas`, the two position-6 grants were explicitly deactivated; the position-13 request grant was added; the existing position-13 read/approve/cancel grants were preserved. No direct USER grant or unrelated ACL row was changed.
- **Data/gates:** No coverage request, approval, cancellation, assignment or other operational record was created. Feature gates may be re-enabled only in local development after security regressions pass; production and preproduction remain unchanged.
- **Validation:** Focused policy, route, Portal3 authorization/view/API-proxy tests, PHP lint and whitespace checks are recorded in the implementation report. Authenticated Chrome E2E is not claimed unless a valid QA session is available.

## 2026-11-11 — C01/C02 HTTP authentication status mapping

- **Root cause:** C01 and C02 treated the JWT helper's semantic `status` string as the numeric HTTP status. C02 also made that same inversion for authorization failures, so `http_response_code()` received `0` and the response retained HTTP 200.
- **Fix:** C01 and C02 now pass the helper's numeric `code` to the response helper and preserve `status` as the stable JSON error code. The response envelope and successful HTTP 200 path are unchanged.
- **Validation:** Focused status-mapping regression 13/13 PASS; C01 journey-read authorization regression 16/16 PASS; PHP lint PASS. Broader routing/404 regressions were blocked by missing development `DB_*` configuration (their API probes returned HTTP 500). A local HTTP server could not bind in this environment; real endpoint HTTP and authenticated C01/C02 readbacks remain unverified.
- **Authentication procedure:** Portal3 development login is `POST /login/acceso`; successful login returns the access JWT in the response's `data.token` and sets the access cookie. Use an active development test user and required 2FA, then send the token as `Authorization: Bearer <token>` to API V2. Do not log the credential or token. This checkout has no `DB_*` or `JWT_SECRET` process variables, so no authenticated request was made.
- **Protected:** No Portal3/Lector source, database, migration, production, gate, contract, commit, or push changed.
## 2026-11-23 — Sanitize ingestion error responses
- **Activity:** `API_PUNCH_PROCESSING_STATUS_ERROR_RESPONSE_FIX` on `origin/work` base `84bebae02287f545ae33d0b256ad7a2206db8875`.
- **Root cause and correction:** `IngestaPunchV2Controller` used the success response for failed `registrarPunchEvent()` results and read `processing_status` without checking it existed. The controller now handles only HTTP 200/201 as successful responses, preserves the contractual idempotency 409 body, uses safe defaults for optional success fields, and returns valid sanitized JSON for error results. Internal Level 2 HTTP 500 messages are also sanitized.
- **Security and persistence:** Mandatory HMAC failure remains fail-closed before raw INSERT; the HTTP 500 response does not include HMAC key identifiers, internal exception details, or PHP warnings. No HMAC, authentication, idempotency, schema, or contract behavior was changed.
- **Files:** `modelo/v2/IngestaPunchV2Controller.php`; extended `tests/v2_l2_false_success_controller_integration_tests.php`; this changelog.
- **Database:** Regression tests ran against rootless disposable MariaDB 10.11.19 at `bd_admongas_v2_test_20261002`; database name, generated container hostname, port, and version were verified before fixtures. The runner removed the disposable container. No real databases were accessed.
- **Tests:** Focused HTTP/controller and Level 2 regression suite 54/54 PASS, including JSON-valid HTTP 201/200/409/500 with `display_errors=1`, sanitized integrity/Level 2 failures, and zero raw or sidecar rows for mandatory HMAC failure. PHP lint, runner shell syntax, and `git diff --check` PASS.
- **Invariants:** Architecture Freeze V1.0 and ingestion contract unchanged; no Plesk, Portal3, Lector, production, migration, commit, or push changes.

## 2026-11-24 — Station biometric roster V1.1 implementation
- **Authorization:** Owner-approved for preproduction implementation. The reconciled V1.1 draft is the implementation basis; Architecture Freeze and frozen contracts are unchanged.
- **API:** Registered read-only `GET /api/v2/devices/station/biometric-roster` with concurrent Device Auth and Portal3 JWT, `biometricos.leer`, physical-to-canonical station mapping, active native worker filtering, one current device-specific identity mapping, huella-only selection, no-store headers, and template-free audit metadata. Legacy comodines are not inferred; first E2E may use native staff only until canonical coverage eligibility is verified.
- **Identity correction:** Temporary Access identity resolution uses UTC and exclusive `valido_hasta`, matching PunchEvent resolution. The isolated roster suite covers device-specific and expired identity resolution; full Temporary Access DB regression remains pending.
- **Files:** `index.php`; `modelo/v2/BiometricRosterV2Controller.php`; `modelo/v2/BiometricRosterV2Projection.php`; `modelo/v2/TemporaryAccessV2Service.php`; `tests/v2_biometric_roster_contract_tests.php`; `tests/v2_biometric_roster_mariadb_tests.php`; `docs/v2/CHECADOR_V2_STATION_BIOMETRIC_ROSTER_CONTRACT_DRAFT_V1.1.md`; Activity Ledger Entry 068; this changelog.
- **Tests:** Owner reports MariaDB 11.8.8 isolated integration 17/17 PASS on `bd_admongas_v2_biometric_roster_test_20261124`; Codex did not directly observe the run. Local focused/static tests 210/210 PASS and PHP lint PASS. Full API DB regressions, preproduction schema, Windows E2E, Plesk deployment, and authorized preproduction HTTP 200 remain unverified; see Activity Ledger Entry 068.
- **Protection:** No migrations, operational database writes, Plesk changes, deployment, legacy route changes, Lector source changes, commit, or push.

## 2026-11-24 — Initial device identity provisioning development
- **Scope:** Initial native workers for device 2 / station 1. Canonical identity registration locks device and worker rows and can participate in an existing transaction; provisioner validates history, preserves existing references and inserts UUID v4 only for workers without V2 identity history.
- **Gate:** CLI apply is restricted to the local disposable roster database. Preproduction apply remains disabled until runtime tests and Windows UUID compatibility are verified. The shared lock coordinates API writers using the canonical method; external direct SQL writers require separate operational exclusion.
- **Files:** `modelo/v2/PunchEventV2.php`, `modelo/v2/InitialDeviceIdentityProvisioner.php`, `scripts/provision_initial_device_identities.php`, `tests/v2_initial_identity_provisioning_mariadb_tests.php`.
- **Tests:** Owner reports provisioning suite 6/6 PASS on isolated MariaDB 11.8.8, including dry run, concurrency, persistent UUID v4, idempotence and rollback; Codex did not directly observe the run. PHP lint, diff check, and focused/static API checks 210/210 PASS. Roster integration after the canonical registration change and full Temporary Access MariaDB regression remain pending; no preproduction writes or migrations.

## 2026-11-24 — Temporary Access regression fixture correction
- **Evidence:** Owner reports roster 17/17, provisioning 6/6 and Temporary Access 60/62 on isolated MariaDB. Codex did not directly observe those runs.
- **Tests:** `tests/run_v2_temporary_access_tests.php` now prepares synthetic current ACL fixtures and checks functional permission denial, missing jurisdiction, successful scope and dependency failure independently. The removed noncontractual status route is exercised through `index.php` as a 404, rather than searching all source text for `status`.
- **Status:** PHP lint, diff check and standalone status-route 404 probe PASS. Full MariaDB Temporary Access rerun remains pending. No operational behavior or frozen contract changed.

## 2026-11-24 — Owner-confirmed final integration results
- **Validation:** Owner reports API focused regressions 210/210, biometric roster 17/17, identity provisioning 6/6 and Temporary Access 65/65 PASS, total 298/298, executed in Fedora. Codex did not directly observe those runs.
- **Governance:** Architecture Freeze V1.0 and Temporary Access contract remain unchanged. Provisioning CLI continues to refuse preproduction apply. Windows UUID compatibility, external writer coordination and deployment verification remain outstanding.

## 2026-11-24 — Device link and biometric grant V1.2 development
- **Authorization:** Owner approved development of Portal3 direct shared-token issuance, one-use API link, device-scoped biometric authorization and recovery via new token; scoped exception to the M11 API-only device boundary documented in V1.2 draft. Architecture Freeze and frozen contracts unchanged.
- **API:** Added feature-gated device linking and optional feature-gated device-specific biometric grant mode; both flags default off. Link consumes SHA-256 token atomically, rotates bcrypt device credentials and fails closed. Administrative PIN authorization remains unchanged.
- **Schema:** `docs/v2/CHECADOR_V2_DEVICE_LINK_SCHEMA_PROPOSAL_V1.0.sql` is a proposal only; no DDL has been applied. Portal3/Windows implementations, schema approval, runtime security tests and deployment remain pending.
- **Tests:** Local token tests, focused source regressions, route-disabled and method checks executed; isolated MariaDB link tests prepared but not executed because no DB was available in the Codex environment. No preproduction writes, deployment, commit or push.

## 2026-11-24 — Device link renewal and credential-bound biometric grant
- **Scope:** Portal3 issuance no longer activates a grant. API consumption locks token/device/station and atomically revokes the old credential and grant, inserts a new bcrypt credential and a grant bound to that exact credential, and consumes the token. The proposal adds a unique active grant per device. The response schema is unchanged.
- **Authorization:** Portal3 checks distinct token and biometric permissions and offers separately authorized pending-token, biometric and complete unlink operations. Complete unlink revokes active device credentials; no reader queue or raw punch is changed.
- **Rate limiting:** Feature-gated link requires an FPM-owned private flock-backed directory and limits 10 attempts per remote address per minute. Missing configuration fails closed; shared locking and proxy address configuration must be verified in runtime.
- **Validation:** API local unit 16/16 (including concurrent rate limit), roster contract 24/24, SEC-L03 42/42 PASS; Portal3 isolated SQLite 12/12 PASS. MariaDB cross-project, Plesk/FPM and Windows verification remain pending; owner-reported earlier 11/11 predates this change. Schema proposal not applied; no preproduction writes or deployment.

## 2026-11-25 — Single-worker preproduction identity provisioning guard
- **Scope:** Added a separate Plesk CLI path for exactly one selected active worker, device 2, station 1 and `bd_admongas_v2_preprod`. Dry-run validates and rolls back; apply requires the runtime opt-in `CHECADOR_ENABLE_IDENTITY_PROVISIONING_PREPROD=1` and an exact database/device/station/worker confirmation string. The existing bulk path remains restricted to the exact disposable localhost database.
- **Readiness:** Requires one active device credential and its current station-bound biometric grant, unique active physical-to-canonical locality mapping, active worker with matching station assignment and current bitemporal canonical membership, exactly one compatible base64 biometric template within the roster's 2,048-byte decoded limit, and conflict-free identity history. New references use the canonical writer in the same transaction with readback; current identities are preserved. No template or PIN is returned or logged.
- **Files:** Updated `modelo/v2/InitialDeviceIdentityProvisioner.php` and `scripts/provision_initial_device_identities.php`; added `tests/v2_preproduction_identity_provisioning_guard_tests.php`; this changelog. No route, contract, DDL, database, Portal3, Windows, Plesk, gate configuration or deployment changed.
- **Validation:** Provisioning guard checks 18/18, identity-sync policy 12/12, roster contract 24/24 PASS; PHP lint and `git diff --check` PASS. The MariaDB integration runner was invoked but exited at its exact-disposable-database guard before connecting because the required disposable DB environment was not configured; no tables were rebuilt and no database was accessed. Plesk target IDs, readiness and worker eligibility remain to be confirmed by the owner's read-only dry run.

## 2026-11-25 — Selective deployment and first-punch path readiness
- **Provisioner boundary:** The selected-worker path now depends only on the canonical identity writer, physical/canonical station resolver and worker-membership service; it does not load Temporary Access or administrative PIN code. Its result includes the canonical workplace ID needed by the journey-evaluation contract.
- **Ingestion to Motor:** UUID V4 remains a string in the existing roster DTO and is resolved by the unchanged PunchEvent identity reader. Punch ingestion persists the immutable raw event with `processing_status=RECEIVED`; by contract, it does not invoke P1/P2. The authorized on-demand `POST /api/v2/journeys/evaluate` materializes the scheduled shift and persists P1/P2 when an active schedule exists.
- **Portal3 read:** `Asistencia del día` reads raw events and already-persisted journey results; it does not call the Motor. No concrete code defect was found in the local ingestion → persisted journey read path. Plesk runtime/version and database readiness were not verified here.
- **Files and validation:** Updated only the selected-worker provisioner path, its CLI, focused guard test and this changelog entry. Provisioning guards 20/20, identity-sync policy 12/12, roster contract 24/24, Journey read authorization 16/16 PASS; lint and `git diff --check` PASS. MariaDB, Windows, HTTP, Plesk and actual attendance display checks remain owner-run. Local unrelated PIN/identity-sync changes remain unstaged and must be excluded from publication.

## 2026-11-25 — Biometric roster 503 diagnostics and timezone authority
- **Defectos corregidos:** El roster usaba `op_rh_v2_dispositivos.timezone` para crear el timestamp aunque la autoridad congelada es la zona horaria efectiva de `op_rh_localidades`; una zona ausente o inválida en metadatos del dispositivo podía convertir una lectura válida del catálogo en `503`. Ahora resuelve la autoridad canónica vigente por localidad. Un catálogo válido con cero trabajadores se verifica como respuesta de éxito `200`.
- **Diagnóstico seguro:** El `503 ROSTER_UNAVAILABLE` contractual se conserva. El log interno identifica únicamente etapa fija, tipo de excepción y código numérico del driver; no registra mensajes/SQL, cabeceras, credenciales, referencias personales, plantillas ni tokens. Errores de consulta del grant quedan distinguibles de ausencia de permiso.
- **Causa runtime:** La causa exacta del HTTP 503 observado en Plesk no puede confirmarse sin inspeccionar el log seguro después del despliegue de este diagnóstico. Si persiste, la etapa y el código permitirán comprobar permisos/esquema sin exponer datos.
- **Archivos:** `modelo/v2/BiometricRosterV2Controller.php`, `modelo/v2/DeviceBiometricGrantV2.php`, `tests/v2_biometric_roster_contract_tests.php`; este changelog. Sin cambios en autenticación, autorización, contrato, grants, Plesk o base de datos.
- **Pruebas:** Roster 30/30, Device Link/grant 16/16 PASS; PHP lint y `git diff --check` PASS. La suite runtime de autoridad horaria no pudo iniciar porque el entorno denegó su conexión local de MariaDB (`Operation not permitted`); no se conectó ni modificó una base. Plesk, privilegios SQL efectivos y el HTTP 200 real siguen pendientes del despliegue y verificación del propietario.

## 2026-11-25 — Device worker identity synchronization (route gated off)
- **Implementation:** Generalized the canonical identity provisioner for an explicit device/physical-station scope, partial conflict reporting, caller-owned transactions and readback. Added `POST /api/v2/devices/station/identities/synchronize` with Device Auth, credential-bound biometric grant, physical/canonical station validation and durable request replay.
- **Gate/schema:** `CHECADOR_IDENTITY_SYNC_ENABLED` must be exactly `1`; route remains off by default. `op_rh_v2_device_identity_sync_requests` DDL remains a proposal and is not applied. Do not enable the route until schema approval/application and MariaDB concurrency/rollback/readback tests pass.
- **Files:** `index.php` (sync route only), `modelo/v2/InitialDeviceIdentityProvisioner.php`, new `modelo/v2/DeviceIdentitySyncV2Controller.php`, sync API/DDL proposal, focused policy and MariaDB test sources, updated identity-provisioning MariaDB test, this changelog. Administrative PIN and inherited ACL routes/policies are excluded.
- **Validation:** Identity-sync policy 12/12, individual provisioning guard 20/20, roster 30/30, Device Link 16/16 PASS; PHP lint and diff checks PASS. MariaDB sync/provisioning runners were not executed because they create/drop fixture tables and the task prohibits destructive tests. No database, server, gate, Portal3, Lector, or Plesk changes.

## 2026-11-25 — Temporary Access validation security correction
- **Scope:** Bound lost-ACK recovery to its original device, station, worker identity, external reference, request, and PIN; current authorization is evaluated before historical consumption so a USED record cannot shadow a later PIN.
- **Transactional checks:** Revalidate the active device credential, physical station and unique canonical locality mapping, active worker's current physical-station assignment, and exactly one active identity for that device/reference before create or validation. Use existing tables only; no Shift Scheduling membership table dependency.
- **Coverage:** Added regression cases for cross-context lost ACK, changed PIN, later PIN after USED, retained history, revoked device/identity, and station/worker assignment scope. Preserve the existing SEC-L03 ACL and Device Auth boundaries.
- **Validation:** Scope guard 15/15, SEC-L03 regression 43/43, Admin PIN non-destructive policy/runtime contract checks 24/24, PHP lint and `git diff --check` PASS. MariaDB runner was not executed because it drops/recreates fixtures; no database, DDL, Plesk, or runtime endpoint was accessed.

## 2026-11-25 — Administrative PIN contract and IP limit
- **Scope:** Documented owner-approved administrative PIN rules and added a private, flock-serialized IP failure limiter with fail-closed storage. No route or gate activation.
- **Files:** Administrative PIN contract, `AdminPinIpRateLimit.php`, behavioral test and read-only schema inventory. Existing local controller and ACL changes remain excluded.
- **Validation:** IP limiter behavior 10/10 PASS including 70 concurrent processes, cross-process persistence, window expiration, corrupted storage and interruption; PHP lint and staged diff check PASS. No database connection, DDL or deployment.

## 2026-11-25 — Prepared inherited authorization proposal
- **Scope:** Added a proposed ACL addendum and an unconnected resolver and policy. Existing Temporary Access routes retain the approved SEC-L03 authorization. Administrative DDL is historical; the owner reports the three tables already exist in Fedora and Plesk.
- **Validation:** Prepared policy 13/13 and resolver 10/10 PASS; PHP lint and staged whitespace check PASS. No database changes, gate activation or deployment.

## 2026-11-25 — Administrative session revocation on credential rotation
- **Scope:** Credential rotation revokes outstanding administrative PINs and sessions in the existing rotation transaction, even while the administrative gate is off. A complete absent optional schema is tolerated only while the gate is off; partial schema and persistence failures fail closed.
- **Validation:** Controlled rotation behavior 8/8 PASS, including both gate states, subsequent activation, missing or partial schema, and propagated persistence failure; PHP lint and staged diff check PASS. Real MariaDB transaction validation remains pending before activation.

## 2026-11-25 — Administrative PIN API lifecycle
- **Scope:** Added default-off administrative session redemption, validation and idempotent close, requiring Device Auth, credential-bound biometric grant, current institutional authorization and specific PIN permission; IP and device limits remain independent.
- **Tests:** Controlled controller lifecycle 10/10, rotation 8/8, IP limiter 10/10, controller boundary 5/5 and policy/runtime checks 24/24 PASS; PHP lint and diff check PASS. Test doubles do not establish MariaDB transaction behavior. Existing-schema MariaDB runner requires explicit disposable-write opt-in; it was not run. Runtime validation remains mandatory before activation.

## 2026-11-25 — Administrative biometric contract proposal
- **Scope:** Consolidated proposed station worker list, biometric status, enrollment and replacement interfaces and explicit unresolved format, authorization, persistence, concurrency and idempotency decisions. No biometric write route or frozen contract changed.
- **Validation:** Existing roster contract tests 30/30 PASS; no MariaDB write or deployment. Administrative session and real biometric format require runtime verification.

## 2026-11-25 — Identity synchronization and roster lifecycle checks
- **Validation:** Non-destructive lifecycle behavior 7/7, identity sync policy 12/12 and roster contract 30/30 PASS. Tests cover identity classification and projection, not MariaDB transactions or a device's local cache.
- **Pending:** Durable synchronization request table remains a proposal; transfer and historical identity reconciliation require an approved rule. Active physical station roster filtering does not prove denial of historical raw-punch resolution or deletion of cached device templates. No gate, schema or runtime changed.

## 2026-11-25 — Biometric administration V1.1 and shared device operation ledger
- **Implementation:** Added gated admin-worker list/status and transactional template create/replace routes. They require Device Auth, active credential/grant, admin session, current existing `checador.dispositivos.biometria.administrar` permission and current station scope. Writes update only `op_rh_personal_acceso.huella`, require exactly one row, enforce an HMAC revision, and verify readback before commit.
- **Concurrency/replay:** Added monotonic per-worker biometric revisions and HMAC fingerprints in `op_rh_v2_device_operation_requests`; the same table replaces the sync-only idempotency proposal. Identity sync now revalidates canonical membership and uses the shared ledger. The legacy `/editar-huella` route is blocked while the V2 write gate is on.
- **Documents/DDL:** Added contract V1.1 and an identical Windows handoff copy; added one-table DDL proposal. No DDL executed. No Portal3 or Windows project files changed. Both route gates remain default-off.
- **Validation:** Isolated behavior/source checks 31/31, sync policy 12/12, worker lifecycle 7/7, roster contract 30/30, Admin PIN runtime contract 12/12, and provisioning guard 20/20 PASS (112 checks total). PHP lint and `git diff --check` PASS. No MariaDB transaction or physical ZKTeco SDK verification was run; SQL privileges and runtime remain unverified. No Plesk, database or deployment changes.

## 2026-11-25 — Biometric idempotent replay actor binding
- **Correction:** Biometric operation fingerprints now include the authenticated administrative actor, and a replay requires the persisted `actor_user_id` to match. Reuse of the same device/request ID by another authorized actor returns `409 IDEMPOTENCY_CONFLICT`; no original operation response is disclosed to a different actor.
- **Validation:** Biometric behavior/source suite 33/33 (including same-actor replay success and different-actor conflict), Admin PIN runtime contract 12/12, identity-sync policy 12/12, worker lifecycle 7/7, roster contract 30/30, and provisioning guard 20/20 PASS (114 total). PHP lint and diff checks PASS. No database, Portal3, Windows, Plesk, gate or deployment changes.

## 2026-11-25 — Biometric SQL privilege minimization
- **Correction:** Removed the unused `session_uuid` from the administrative-session lock query. The one-table DDL now lists only the device-operation ledger SELECT/INSERT, identity SELECT/INSERT, access-row SELECT plus `huella` UPDATE, and session-column SELECT plus activity-timestamp UPDATE requirements.
- **Validation:** Focused biometric suite 33/33, PHP lint and diff checks PASS. Effective grants were not queried and no SQL was executed; apply only privileges missing after operator preflight.

## 2026-11-25 — Institutional Checador authorization for administrative PIN
- API administrative PIN and biometric session checks use current Checador institutional edit permission, active Encargado station scope, and explicit individual denials; positive dedicated grants are not required. Device authentication, biometric device grant and session checks remain required.
- Portal3 commit dc1377e was compared using the actual authorization methods against the local database inside READ ONLY transactions: 37/37 matching decisions, including 32 authorized. Out-of-station and position-13 attempts were denied. No individual dedicated grant rows existed locally, so real denial-row behavior was not exercised.
- Biometric tests 33/33, PIN lifecycle 10/10, PIN runtime 12/12 and IP limiter 10/10 PASS; PHP lint and diff checks PASS. No database writes or deployment.

## 2026-11-25 — Administrative PIN fifteen-minute lifetime
- PIN issuance is coordinated with Portal3 at 900 seconds; API continues accepting unexpired five-minute authorizations during transition. Single use and five-minute session lifetime remain unchanged.
- Policy 13/13, controller lifecycle 10/10, IP limiter 10/10 and runtime checks 12/12 PASS; PHP lint and diff checks PASS. Actual rejecting runtime and PHP-FPM shared secret were not accessible; no operational database write or deployment.
# 2026-11-26 — Journey lock integration (local, incomplete)

- Materialization, pairing and calculation now require the canonical connection-owned advisory lock; the HTTP journey path coordinates the existing services.
- No database or contract changes, deployment, commit or push. MariaDB integration, direct-caller regressions and recovery across persisted P1/P2 remain unverified; do not activate a processor based on this change.
- Local isolated unit checks: coordinator 6/6 and P1 fingerprint 4/4; PHP lint and diff whitespace checks passed. The prepared MariaDB lock-only test was not executed.
- Owner-reported Fedora evidence: local bd_admongas, dev@localhost, advisory-lock test 7/7 PASS. This verifies that test only; integrated J1/J2 persistence and HTTP validation remain pending.

## 2026-11-26 — Batch Level 2 evaluation integration (local, gated)
- **Integration:** The existing batch execute path invokes `Level2ServerService::evaluarVentanaNivel2()` inside the shared worker lock, using the physical station mapped from the authorized workplace and the complete scheduled UTC interval with J1's existing four-hour attribution margins. The persisted evidence therefore covers the exact interval read by the existing J1 preflight and fingerprint. No Level 2 classifier or J1/J2 engine was duplicated.
- **Safety:** Batch dry-run only reads existing Level 2 evidence and does not create/update local checkpoint files or invoke the evaluator. Execution remains disabled by existing default-off gates. Open/unresolved windows and unpersisted Level 2 decisions fail closed before J1 can select stale evidence. Existing decisions are reused only when station, covering interval, policy, relevant device generations, and in-window source receipt times remain unchanged. Late punches outside the target interval no longer trigger needless reevaluation of older windows.
- **Files:** Updated `scripts/JourneyBatchProcessor.php`, `scripts/journey_batch_runtime.php`, and `modelo/v2/journey/JourneySharedExecutionService.php`; added `tests/v2_journey_batch_level2_tests.php`. This entry preserves preceding local changelog content.
- **Validation:** Controlled behavior/wiring tests: Level 2 batch 25/25, batch processor 23/23, J1 evaluation plan 21/21, coordinator 8/8; PHP lint and `git diff --check` passed. No MariaDB-backed integration, Level 2 writes, J1/J2 persistence, gate activation, cron, Plesk change, commit, or push was performed. Physical-station coverage and runtime SQL compatibility across all nine workstations remain unverified in MariaDB.

## 2026-11-26 — Journey automatic persistence completion (local, gated)
- **Execution:** Added Level 2 policy-aware execution to both the existing single-scope CLI and batch flow. The canonical schedule materializer and existing J1/J2 writers remain inside the shared per-worker lock. J2 consumes the exact P1 pairing ID. Retry after P1-only persistence reuses that P1 and completes its missing P2; unchanged fingerprints retain existing revisions.
- **Provisional/final:** An open V1.1 attribution window may proceed with explicit provisional UNKNOWN evidence and persists through the existing PENDING_SYNC_COMPLETION/PENDING_SYNC states. A closed window requires a persisted VERIFIED/UNKNOWN/INCOMPLETE Level 2 decision before J1; unresolved or non-persisted closed-window results fail closed. Historical V1.0 policy skips the automatic V1.1 Level 2 refresh and uses the existing V1.0 writer. No contract, M11, Architecture Freeze, or schema changed.
- **Scoped CLI:** The individual CLI now validates the configured station scope and confines the DB connection to local `bd_admongas`, then invokes the same shared materialization/J1/J2 flow. The existing local service config is private (0600), includes station 1, and has `execution_enabled=false`; no gate was changed. The batch scan/cursor recovery remains unchanged; dry-run remains read-only and does not save checkpoint state.
- **Files:** Updated `scripts/journey_processor.php`, `scripts/journey_batch_runtime.php`, `scripts/JourneyBatchProcessor.php`, `tests/v2_journey_batch_level2_tests.php`, and appended this changelog entry.
- **Validation:** Controlled functional/wiring tests: Level 2 + persistence lifecycle 31/31, batch pagination/recovery 23/23, J1 plan/idempotency 21/21, shared coordinator 8/8; lint and diff checks PASS. No real DB writes or execution, MariaDB end-to-end persistence, cron, gate activation, Plesk changes, commit, or push. Operator read-only preflight and real test remain pending.

## 2026-11-26 — Comodines service-principal authorization (local proposal, gated)
- **Compatibility:** Kept Freeze V1.0 and the frozen HTTP/J1/J2 contracts unchanged. The proposed delta is limited to an internal CLI SERVICE principal (`journey-local`) for `checador.comodines.leer`; USER/POSITION authorization and HTTP JWT behavior remain unchanged. The batch station allowlist only intersects institutional scope and cannot grant it.
- **Implementation:** Added fail-closed SERVICE grant, UTC validity, institutional `biometricos` station-scope and active physical/canonical mapping checks. The shared J1/J2 path passes the same authenticated coverage context through preflight and pairing; duplicate materialized journeys at competing workplaces remain blocked. No grant or gate was activated.
- **Documents/schema:** Added a separate addendum and additive schema proposal. The current grant migration supports only `POSITION`/`USER` and has no validity interval, so the proposal adds `SERVICE` and UTC validity columns; no SQL was run and no real grant was inserted. The historical coverage addendum's pending marker is superseded only for the SHA-approved base coverage slice recorded on 2026-11-09; service-principal authorization remains a separate proposal requiring cross-project approval and schema preflight.
- **Validation:** Service-principal behavior/wiring 20/20, coverage policy 51/51, coverage routes 12/12, writer-owner regression 6/6, batch processor 23/23, batch Level 2 31/31, J1 V1.1 plan 21/21, coordinator and competing-window checks passed; PHP lint and `git diff --check` passed. Pairing/calculation runtime tests could not start because `DB_HOST` is unset in this environment. No MariaDB query, SQL write, real J1/J2 processing, gate/cron activation, commit, push, or deployment.

## 2026-11-26 — Dedicated Comodines SERVICE scope (owner-approved API implementation)
- **Authorization:** The SERVICE authorizer now reads only `tb_modulos_config.modulo_key='checador_journey_service'`; it requires the exact approved `stations_only`/`localidades` configuration, `allow_all=0`, active state, and exactly the approved physical station IDs `[1,2,3,4,5,6,7,8,14]`. Each mapping must resolve uniquely to a canonical locality. Origin and destination must both intersect that institutional scope and the existing CLI canonical station allowlist. No fallback to `biometricos` remains for SERVICE. USER/POSITION code paths are unchanged.
- **Integration/governance:** The existing effective-workplace resolver and shared locked J1/J2 processor continue to receive the authenticated service context. The owner-approved addendum is recorded as API-approved; no API/Lector cross-approval is claimed. The coverage feature gate remains default-off.
- **SQL:** Owner reports the SERVICE grant schema migration already applied in `bd_admongas`; it was not repeated. Prepared separate read-only preflight, guarded inserts for the dedicated scope and SERVICE grant, and readback SQL with the exclusive expiry `2026-12-19 06:00:00 UTC`. SQL was not executed; pre-existing config or grant rows are never overwritten.
- **Validation:** SERVICE behavior/wiring 28/28, scope SQL/contract consistency 11/11, coverage policy 51/51, coverage route 12/12, writer-owner regression 6/6, batch processor 23/23, batch Level 2 31/31, and J1 plan 21/21 PASS. PHP lint and `git diff --check` PASS. No MariaDB runtime authorization/J1/J2 integration, SQL execution, gate/cron activation, commit, push, or deployment.

## 2026-11-26 — M08 human writer cutover preparation
- **Scope:** Added a centralized API human-writer guard before authorization, rejection and cancellation transactions. `CHECADOR_M08_HUMAN_WRITER` absent or `API` retains the existing writer; `PORTAL3` and invalid values deny mutations. Device operations are unchanged. All processes must be coordinated and drained before any future cutover.
- **Documents:** Formalized the owner-approved local-preparation addendum, preserving the draft and frozen contracts. Runtime activation and production approval remain pending.
- **Validation:** Guard behavior 21/21, inherited policy 13/13, validation guards 15/15; inherited resolver 12/13 with its existing admin-PIN authorization-path assertion failing. PHP lint and tracked diff check passed. No real MariaDB, HTTP, gate activation, commit, push or deployment.

## 2026-11-26 — M08 inherited resolver regression reconciliation
- Updated the stale test expectation for configuration PIN authorization to `authorizeAdminChecador`, as used by the existing controller and approved configuration PIN contract. No authorization logic changed.
- Inherited resolver 13/13 PASS; other non-destructive focused regressions passed. MariaDB integration and operational processing remain unverified; no database or runtime settings changed.

## 2026-11-26 — Journey CLI environment preparation
- Both CLI modes now require the approved development service identity `journey-local` and reject any explicit environment other than `development`; absence retains the existing local profile. The individual mode also validates every configured station ID. The existing local host and `bd_admongas` restrictions remain unchanged.
- Added a draft PREPROD authorization and server requirements; PREPROD and production remain unavailable. Effective SQL principal and server identity are not yet checked by the CLI; no PREPROD capability or grants are implied.
- Focused CLI environment tests 18/18, batch 23/23 and batch Level 2 31/31 PASS; lint and `git diff --check` PASS. Tests use synthetic local config and controlled dependencies, without real database writes. No runtime configuration, gates, scheduler or deployment changed.

## 2026-11-27 — PREPROD journey profile preparation
- Added a non-authorizing PREPROD profile recognizer and a domain-separated proposed checkpoint identity key. Both CLI consumers still deny PREPROD; the checkpoint key is not connected and Fedora checkpoint keys are unchanged.
- Updated the preparation addendum and added a secret-free private configuration template. `journey-preprod` institutional authorization, an authenticated connection-to-server binding, runtime SQL identity checks and real checkpoint isolation remain unimplemented and block activation.
- Isolated preparation tests 18/18, existing CLI boundary tests 18/18, batch 23/23, lint and tracked diff check PASS. No MariaDB or Plesk validation, grant, configuration installation, gate activation, commit or deployment.

## 2026-11-27 — Journey PREPROD local trust implementation
- Integrated a root-controlled profile and operation policy, explicit Unix socket connection, same-connection runtime identity checks, SERVICE authorization, and a separate PREPROD batch checkpoint key. The Fedora checkpoint key remains unchanged. No root policy, gate or SQL account was enabled.
- Trust is based on the administered host, root and MariaDB service user; socket and server attributes are not cryptographic identity. The owner must approve the trust model and separately authorize runtime activation.
- Controlled guard tests 17/17, profile 18/18, CLI boundary 18/18, batch 23/23, batch Level 2 31/31 and SERVICE 28/28 PASS; lint and diff check PASS. No Plesk connection or SQL write performed.

## 2026-11-27 — Work integration preparation
- Reconciled the PREPROD draft with the owner's report: the standalone PHP/MariaDB connection and M11 read were verified by the owner; the Motor dry-run, writes, cron and operational authorization remain pending. Fedora/PREPROD schema and SERVICE changes are reported already applied; historical SQL is marked not to rerun there.
- Checked 57 pending files for known secret patterns, 100 static `__DIR__` includes, and syntax of all 40 pending PHP files; no pattern matches, missing checked includes or lint errors. These checks do not prove absence of secrets or completeness of dynamic dependencies. Focused controlled regressions passed. No SQL executed, staging, commit, push or deployment.
# 2026-11-27 — Journey J1/J2 audit timestamp UTC correction

- Owner reports PREPROD MariaDB session `SYSTEM` (CST) with `NOW()` six hours behind `UTC_TIMESTAMP()`. J1/J2 used DATETIME `creado_at_utc` defaults based on session time; secondary audit timestamps were consequently stored in local time. This evidence does not independently prove every historical row or the correctness of all calculations.
- All J1 header/segment/association and J2 header/segment INSERTs now explicitly use `UTC_TIMESTAMP()`, including non-scheduled and unassigned paths. CLI individual/batch connections set and read back session timezone `+00:00`, failing closed if unsuccessful. No global timezone or schema change.
- The pre-existing non-scheduled `UNMATCHED` association bind listed three parameter types for two SQL placeholders and two values. Corrected the type string to `ii`; no classification rule changed.
- Historical rows, original punches, schedules and calculated data were not altered. Original classification, fingerprints and idempotency logic are unchanged. The owner-reported affected rows remain immutable; any historical interpretation or correction requires a separately authorized process.
- Validation: UTC-focused source/controlled-connection tests 12/12; J1 V1.1 plan 21/21, batch 23/23, Level 2 batch 31/31, coordinator 8/8 and PREPROD identity guards 17/17; PHP lint and diff check passed. No MariaDB execution, real persistence, Plesk change, commit or push. Session independence and insert persistence remain pending real MariaDB validation.
# 2026-11-27 — Batch preflight safety parity

- Batch execution now re-runs the existing read-only preview under the shared worker lock before Level 2, materialization or J1/J2 writes. BLOCKED previews fail closed; batch requires V1.1 and does not invoke the historical writer automatically. UP_TO_DATE still reaches the Level 2 refresh path so new evidence can be observed; J1/J2 reuse remains governed by existing fingerprints.
- Controlled parity tests 10/10, Level 2 batch 31/31, batch processor 23/23 and UTC guards 12/12 passed. MariaDB persistence, runtime parity and concurrent external input changes were not tested. In particular, Level 2 may persist after a READY/UP_TO_DATE preview and before subsequent J1 preflight; later rejection is not atomic with that write. PREPROD batch activation remains blocked pending authorized integration validation and resolution of that gap.
# 2026-11-27 — Batch safety isolated validation attempt

- Started a separate MariaDB 11.8.8 instance under `/tmp/checador-j1-validation-EMpPeF/data2`, `--skip-networking`, port 0; verified datadir/socket and created only a synthetic schema. Two real connections passed 4/4 advisory lock/exclusion/release checks. A temporary synthetic table confirmed `UTC_TIMESTAMP()` with session UTC−06 (0 seconds difference); this did not validate J1/J2 persistence.
- Existing isolated J1 runner stopped on synthetic baseline missing `tb_estaciones.es`; J2 runner stopped because it invokes J1 without its required lock. Neither runner established batch recovery, persistence or concurrency. The server was stopped; real databases and PREPROD were not touched.
- Controlled tests: batch preflight 10/10, Level 2 31/31, batch 23/23, UTC 12/12, J1 plan 21/21. No integrated T01–T17 PASS claimed. Independent Level 2 persistence and partial failure recovery require contract clarification and real integration evidence before PREPROD batch activation.
# 2026-11-27 — Isolated J1/J2 runner repair

- Recorded owner approval for independent durable Level 2 evidence when a previously eligible batch candidate is subsequently blocked by J1; no global transaction or deletion of evidence is introduced.
- Adapted the synthetic J1 station fixture to the existing baseline fields and wrapped J1/J2 test calls in the canonical worker advisory lock with `finally` release. In MariaDB 11.8.8 isolated under `/tmp`, J1 passed 18/18 and J2 passed 14/14, then 19/19 including five real-writer UTC checks under session UTC−06. The latter excludes an intentionally manually inserted orphan from the writer-only check.
- Controlled batch/Level 2/UTC tests remain 76/76. The T01–T17 batch integration matrix, including independent Level 2 failure/recovery and concurrent execution, is not complete; batch activation remains blocked. The isolated server was stopped and its temporary directory removed. No Plesk or real database writes.
# 2026-11-27 — Partial isolated batch integration runner

- Extracted the existing per-scope batch callback into a shared callable used by the real batch loop, preserving its locked preflight and V1.1 requirement. Added an isolated MariaDB runner with strict socket, schema, datadir and disabled-network checks before fixtures.
- On a separate MariaDB 11.8.8 instance with port 0 under `/tmp`, real batch preflight blocked a V1.1 DAY_OFF and a historical V1.0 DAY_OFF; database readback showed unchanged journey, J1, J2 and Level 2 counts (2/2). This does not validate a historical SCHEDULED journey or the positive persistence path.
- Controlled parity tests 10/10 and Level 2 tests 31/31; lint and `git diff --check` passed. End-to-end materialization, J1/J2 persistence, evidence concurrency, recovery and checkpoint interruption remain untested. The batch is not approved for PREPROD execution.
# 2026-11-27 — Batch T01 positive isolated MariaDB execution

- Extracted the batch page cycle as a shared callable; the CLI retains its original profile, database, gate and authorization checks before calling it. The isolated harness calls the cycle directly with an explicitly verified test socket and synthetic scope; this does not validate CLI authentication or PREPROD connectivity.
- MariaDB 11.8.8 isolated in `/tmp`, port 0: T01 dry-run returned READY/P1_MISSING without writes or checkpoint; the shared execution cycle materialized one SCHEDULED journey and persisted one V1.1 J1 and one corresponding J2, both revision 1. Level 2 remained UNKNOWN because the window was open, with provisional J1/J2; UTC readback matched UTC_TIMESTAMP, the worker lock was free and the checkpoint persisted cycle 1.
- Related controlled regressions: batch safety 10/10, Level 2 31/31 and batch processor 23/23; PHP lint and diff check passed. Other batch integration scenarios, operational CLI identity and PREPROD validation remain pending. No real database or Plesk writes, cron activation, commit or deployment.
# 2026-11-27 — Batch T02/T03 isolated idempotency

- Reused the T01 synthetic MariaDB fixture and actual shared batch cycle: T02 returned UP_TO_DATE with unchanged SQL snapshot and checkpoint. Five subsequent cycles retained identical full rows for shifts, J1/J2 headers and segments, associations and Level 2; checkpoint advanced through cycle 6 and each worker lock was free.
- Verified in MariaDB 11.8.8 isolated under /tmp with networking disabled. This does not validate CLI authentication, changed-input reevaluation, other batch scenarios or PREPROD.
# 2026-11-27 — Batch Level 2 closed-window isolated attempt

- Reused the T01/T03 evidence for an open window: UNKNOWN/WINDOW_OPEN, provisional PENDING_SYNC_COMPLETION/PENDING_SYNC, no persisted Level 2 evaluation and no duplicates in five later cycles.
- A synthetic closed window without telemetry was attempted in isolated MariaDB: preflight READY, batch RETRY_NEXT_CYCLE at JOURNEY_EXECUTION_LEVEL2, no persisted shifts, J1, J2 or Level 2, checkpoint saved and lock free. The underlying Level 2 error has not been diagnosed; this is not a completed T08 assertion. T07 remains unexecuted.
- Corrected two closed-window Level 2 source queries whose mysqli type signatures contained six types for five parameters. An isolated repeat reached the real evaluator: absent relevant devices yielded UNKNOWN/DISPOSITIVOS_RELEVANTES_DESCONOCIDOS with no persisted evaluation; batch retained RETRY_NEXT_CYCLE and no J1/J2. T07 and full T08 coverage remain pending.
# 2026-11-27 — Batch T07 isolated Level 2 verification

- On MariaDB 11.8.8 isolated in /tmp without networking, 37 healthy synthetic telemetry samples at 900-second intervals covered 2026-11-26 04:00–13:00 UTC. The real evaluator independently returned VERIFIED and the shared batch cycle generated a separate VERIFIED evaluation, materialized one journey, and persisted J1 and J2, both UNMATCHED_NO_PUNCHES with no invented work seconds. Checkpoint and lock release verified.
- This evidence is synthetic and does not validate CLI authentication or PREPROD. The isolated runner uses existing service calls and test-only telemetry receipt timestamps; T08 and other pending integration scenarios remain open.
# 2026-11-27 — Isolated T08-B and partial T09

- Real batch on isolated MariaDB with known device/generation and 19 samples spaced 1800 seconds against a 900-second coverage policy persisted INCOMPLETE and provisional J1/J2; lock and checkpoint verified. T08-A reuses the prior UNKNOWN/no-device readback.
- A later synthetic telemetry observation with actual server receipt produced a second INCOMPLETE Level 2 evaluation (time attribution DEGRADED) and J1/J2 revisions 2, retaining revision 1. It cannot establish VERIFIED. A further unchanged cycle created a third Level 2 evaluation while J1/J2 remained at two; same-second ambiguity in the existing reuse rule requires further investigation. T09 not passed.
# 2026-11-27 — T09 same-second stabilization in isolated MariaDB

- Re-ran the insufficient-coverage scenario in isolated MariaDB with one real-receipt late synthetic telemetry sample. Five additional batch cycles produced one conservative Level 2 reevaluation then four reuses; counts stabilized at three Level 2 evaluations and two J1/J2 revisions, with lock free and checkpoint advancing to cycle 7.
- The late observation remained INCOMPLETE/DEGRADED. The governed-punch gap recovery fixture and INCOMPLETE-to-VERIFIED transition remain unexecuted; T09 is not complete. No real database, PREPROD or deployment changes.
# 2026-11-27 — T09-A real HTTP sequence ingestion

- On isolated MariaDB with networking disabled and a local PHP HTTP server, three synthetic authenticated events passed integrity validation and were accepted in sequence order 1, 3, 2 with accepted-through watermarks 1, 1, 3. Real SQL readback found three original events and three metadata records; earlier rows were unchanged. The test fixture supports an interactive pause after sequence 3.
- No J1/J2, batch or Level 2 window evaluation was executed. No real database or PREPROD changes.
# 2026-11-27 — T09-B sequence recovery integrated

- Isolated MariaDB and authenticated local HTTP ingested synthetic sequences 1, 3, 2 with accepted-through 1 then 3. The real shared batch cycle persisted INCOMPLETE/VERIFIED/VERIFIED for the gap, then VERIFIED in all dimensions after sequence 2; one shift, two J1/J2 revisions, prior rows preserved. Five more cycles showed one same-second conservative Level 2 reevaluation and four reuses; worker lock free and checkpoint reached cycle 7.
- Real HTTP integrity seal readback validated separately; no production or PREPROD data used. Controlled Level 2 31/31 and batch safety 10/10 passed. No deployment, cron or commit.
# 2026-11-27 — T05 historical schedule and T16 snapshots

- Isolated MariaDB T05: a valid unmaterialized SCHEDULED assignment with historical V1.0 policy and all V1.1 parameters NULL was blocked at batch preflight; zero schedule, J1, J2 and Level 2 writes, checkpoint retained blocked result, worker lock free.
- T16: extended the existing T09-B runner to snapshot full initial raw events, Level 2 metadata and evaluation, J1/J2 headers, segments and associations, then compare them after recovery and five cycles. Real isolated run preserved historical rows and created matching J1/J2 revisions 2 with a single journey. No PREPROD or production writes.
# 2026-11-27 — T10 shared-service concurrent deactivation test

- A two-connection isolated MariaDB runner deterministically checked READY under the worker lock, committed synthetic worker deactivation from the independent connection, and observed the real second policy preflight reject the inactive worker. No shift/J1/J2 rows were written and the lock was released. The raw-event fixture was empty.
- The runner invokes the shared service with existing callbacks, not the complete batch cycle; it does not establish the behavior of the institutional deactivation writer or validate PREPROD. No production changes or deployments.
# 2026-11-27 — T11 independent Level 2 service validation

- In isolated MariaDB, two real connections and existing shared-service callbacks established READY under the worker lock, persisted real VERIFIED Level 2 evidence, then committed a synthetic worker deactivation and observed the subsequent real policy preflight reject it. The entire Level 2 row remained identical; zero shifts/J1/J2 were written and the lock was free.
- This test calls the shared service, not the complete batch cycle; checkpoint, institutional deactivation writer, and a legitimate recovery fixture remain unverified. No operational environment changed.
# 2026-11-27 — Deterministic batch concurrency harness

- Added a test-only mysqli statement observer that runs after the real Level 2 INSERT; the second MariaDB connection verified the committed VERIFIED row and worker lock ownership before committing a synthetic deactivation. No production callback, gate, endpoint or CLI option was added.
- The real batch cycle recorded RETRY_NEXT_CYCLE at POLICY_PREFLIGHT, saved a blocked checkpoint, released the lock, preserved the complete Level 2 row and wrote no shift/J1/J2. Institutional deactivation integration and legitimate recovery remain unverified.
# 2026-11-27 — T11 isolated connection-loss recovery

- In isolated MariaDB, test-only coordination confirmed a committed VERIFIED Level 2 row and then killed only the motor connection. The real batch saved RETRY_NEXT_CYCLE, left zero shifts/J1/J2 and released the lock. A new connection reused the same Level 2 row and checkpoint, persisted one shift and initial J1/J2, and an additional cycle created no duplicates. UTC readback and checkpoint cycles 1–3 verified.
- This technical failure recovery is distinct from recovery after lost eligibility, which was not exercised. No PREPROD, production, cron or deployment changes.
# 2026-11-28 — T12/T13 isolated J1-commit interruption

- With an isolated MariaDB and the test-only commit observer, the second connection observed committed J1 and segment rows then killed the motor connection before J2. Batch saved a blocked checkpoint and released its lock. A read-only preview identified P2_MISSING_OR_STALE; the next cycle reused J1 revision 1 and persisted J2 revision 1. Three further cycles retained one shift, J1 and J2.
- Fixture had no punches; association preservation is therefore vacuous. Level 2 was VERIFIED and reused but this runner did not compare its complete row. Further populated-punch and complete Level 2 snapshot checks remain pending.
# 2026-11-28 — Partial T14 checkpoint process check

- A standalone test used two real PHP processes and a Unix socket barrier to verify JourneyBatchCheckpoint exclusion and reacquisition. This did not execute batch or MariaDB and does not establish T14-A end-to-end, T14-B, or T17.
# 2026-11-28 — T14-B real worker-lock contention

- Two synthetic PHP processes executed the real shared batch cycle with distinct checkpoints and MariaDB connections against the same worker. A acquired the canonical lock; B returned JOURNEY_EXECUTION_LOCK with zero writes and saved a retry checkpoint. A completed; B's next cycle reused the result. Readback found one journey, J1 and J2, revision 1, linked correctly; lock free.
- MariaDB was isolated under /tmp with networking disabled. T17 and end-to-end checkpoint contention are outside this result; no production or PREPROD modifications.
# 2026-11-28 — T14-A shared-checkpoint batch exclusion

- On isolated MariaDB without networking, two PHP processes shared one scope, directory and checkpoint key. While A was paused inside the real batch cycle holding the worker lock and checkpoint, B was rejected at JourneyBatchCheckpoint with BATCH_ALREADY_RUNNING before reaching the worker lock; no rows had been written. A completed; B reopened the same checkpoint and completed the next cycle without duplicate shift/J1/J2.
- This validates the shared batch cycle and real checkpoint, not the full CLI configuration/authentication entry point. T17 remains pending. No real database, PREPROD or deployment changes.
# 2026-11-28 — T17 isolated checkpoint crash recovery

- In network-disabled isolated MariaDB, 102 synthetic candidates were discovered. The first real batch page persisted 100 and checkpointed its cursor; a second PHP process committed candidate 101 and was killed with SIGKILL before checkpoint advancement. The previous checkpoint and 101 committed snapshots remained intact; a new PHP process resumed the old cursor and completed 102 results. A full two-page reconciliation retained identical J1/J2 snapshots and all worker locks were free.
- Fixture contains no punches; this validates checkpoint recovery and does not remove the documented T12/T13 populated-association limitation. No real database, PREPROD, cron or deployment change.
# 2026-11-28 — R1 populated T12/T13 recovery

- Extended the isolated J1/J2 interruption runner with two integrity-sealed synthetic punches and real Level 2 metadata: J1 committed with ENTRY/EXIT associations before connection interruption; recovery reused J1 and persisted CALCULATED J2 with 3600 worked seconds. Three further cycles preserved J1, segments, associations and counts.
- Corrected the misleading Level 2 snapshot assertion to compare the entire persisted Level 2 row before failure and after recovery, alongside J1. MariaDB 11.8.8 isolated under /tmp without network; no operational data or production code changes.
# 2026-11-28 — R2 isolated regression execution

- Re-ran 13 batch runners covering T01–T14, T16 and T17 in network-disabled synthetic MariaDB; each returned exit 0. R1 returned PASS with 3600 seconds. Re-ran J1 18/18 and J2 19/19 including real-writer UTC assertions (T15) in an isolated synthetic schema.
- Initial J1/J2 attempts failed because the temporary setup lacked required policy/calculation and raw tables; after adding their existing DDL prerequisites to the temporary setup both passed. T08-A runner reports observations but lacks assertions; its exit code alone is not conclusive. No operational database, architecture, deployment or production change.
# 2026-11-28 — R2 T08-A assertion closure

- Converted the existing isolated T08-A runner to 12 mandatory assertions. The real closed-window Level 2 evaluator returned UNKNOWN / DISPOSITIVOS_RELEVANTES_DESCONOCIDOS without persisting evidence; the real batch returned RETRY_NEXT_CYCLE, preserved zero shift/J1/J2/Level 2 rows, saved its blocked checkpoint and released the worker lock. MariaDB 11.8.8 isolated in /tmp with networking disabled; 12/12 PASS, exit 0.
- With the other 16 scenarios previously executed in R2 on the same local code, the R2 scenario matrix is 17/17 within documented test scopes. No production code, operational database, cron or deployment change.
## 2026-11-28 — Level 2 temporal scope and reset-boundary review

- Activity: `LEVEL2_TEMPORAL_GENERATION_SCOPE_CONTRACT_REVIEW_V1`.
- Corrected Level 2 scope evaluation so a window crossing consecutive device generations records an unresolved reset boundary and cannot be `VERIFIED` without contractually sufficient durable-continuity evidence. The manifest continues to preserve each generation's own responsibility interval.
- Recorded contiguous station assignment handoffs as assignment facts without classifying them as formal device replacements. A gap bracketed by consecutive assignments to the same station is now a scope issue and prevents positive verification.
- Included assignment-transition facts in the batch's canonical scope comparison so transition-only changes invalidate reuse. Legacy flat generation lists remain readable but cannot satisfy the new interval-aware scope comparison.
- Corrected temporal MariaDB expectations T04 and T10 to require `UNKNOWN` across an unresolved reset; the prior evaluation remains append-only and a subsequent unchanged scope is reusable.
- Added a focused MariaDB-isolated integration runner for the real `journeyBatchRunCycle()` path with a stale historical flat-list evaluation, append-only temporal reevaluation, J1/J2 linkage, checkpoint, locks and second-cycle idempotence.
- Release scope: the experimental HTTP controller change remains local and is excluded from this release. V1.1 persistence remains CLI-only. The pre-existing HTTP Level 2 persistence limitation remains unresolved.
- Validation: T01–T12 temporal MariaDB runner (including T04/T10 reset rules and R02 assignment transitions): 24/24 PASS; real batch legacy-flat-scope integration: PASS, one new temporal evaluation and one SCHEDULED/J1/J2 revision, second cycle reused Level 2 and produced identical full SQL snapshots; batch/Level2 wiring regression: 37/37 PASS; Level 2 server API regression: 16/16 PASS; J1 pairing regression: 18/18 PASS; J2 calculation regression: 19/19 PASS including real-writer UTC checks in a non-UTC SQL session. PHP lint and `git diff --check` PASS. The server API runner now requires an empty synthetic schema and leaves immutable raw PunchEvents intact instead of attempting a prohibited cleanup delete. The J2 test fixture now dates its synthetic generation before its historical October windows; production registration timestamps remain unchanged.
- Compatibility inventory: API consumers support the new temporal evidence structure. Local Portal3 work 988982d732709cb32997d7b011f63ccdcc6ffa75 showed no direct JSON consumers in app, public or scripts. Deployed Portal3 compatibility remains to be verified.
- Files: `modelo/v2/Level2ServerService.php`, `scripts/JourneyBatchProcessor.php`, `tests/v2_journey_batch_level2_tests.php`, `tests/v2_journey_batch_level2_legacy_scope_mariadb_tests.php`, `tests/v2_level2_temporal_generation_scope_mariadb_tests.php`, `tests/v2_level2_server_api_tests.php`, `tests/v2_journey_calculation_runtime_tests.php`, this changelog.
- Architecture Freeze, frozen Level 2 contract, public HTTP response shapes, database schema, Portal3 and Lector were not modified. All test writes were confined to fresh R3-B disposable MariaDB instances with Unix sockets, `--skip-networking`, port 0 and the approved schema. No real database changes, production migration, deployment, staging, commit or push were performed.

## 2026-11-28 — Level 2 cross-assignment reset

- Corrected unresolved generation boundaries spanning consecutive assignment rows by comparing clipped responsibility intervals across assignments. The existing strict interior boundary rule is unchanged; a single generation across contiguous assignments remains eligible for verification.
- Isolated MariaDB temporal regression: 27/27 PASS, including F01–F04; real legacy-evidence batch integration PASS; batch Level 2 regression 37/37 PASS. Coverage policy 51/51, service authorization 28/28 and route checks 12/12 PASS. HTTP coverage integration was inspected but not exercised by an authenticated HTTP request in this run.
- No contract, schema, production data, deployment or Git index changes. Modified `modelo/v2/Level2ServerService.php` and `tests/v2_level2_temporal_generation_scope_mariadb_tests.php` in addition to this changelog; existing work was preserved.

## 2026-11-28 — Comodines effective coverage resolution

- Mapped the normalized weekly schedule into the internal coverage policy input and selected the persisted linked coverage revision ID. No coverage policy or public HTTP response was changed.
- Six MariaDB service regressions passed for exact coverage, missing revision, inconsistent schedule, day off, habitual assignment and historical cancellation; coverage policy 51/51 and static routes 12/12 passed.
- F05 experimental HTTP validation resolved effective coverage and persisted VERIFIED Level 2, but returned HTTP 500 before J1/J2 due to the existing CLI-only gate. The experimental controller and HTTP test files remain local and are excluded from this release. Canonical CLI acceptance is documented separately.

## 2026-11-28 — Comodines isolated canonical CLI acceptance

- Ran the real `journey_processor.php` batch CLI in a disposable Bubblewrap namespace with a private MariaDB socket and datadir, `--skip-networking`, port 0, isolated PID/network namespaces and a synthetic SQL principal. The private server and the connection used by mysqli were checked before execution; no host database or user home was mounted.
- The authorized SERVICE resolved origin 51 and coverage 52, with Level 2 VERIFIED at physical station 2. One shift, J1 and linked J2 were persisted; a second cycle retained complete result snapshots and advanced the checkpoint to cycle 2. Revoking the synthetic grant produced SERVICE_GRANT_DENIED with no result writes and the worker lock free. No punches were present in the synthetic fixture.
- Added `tests/run_v2_comodines_isolated_cli_acceptance.sh` and `tests/v2_comodines_isolated_cli_acceptance.php`. Production code, R3-B guard, contracts, gates, real databases and deployment were not changed in this acceptance run.

## 2026-11-28 — Worktree sanitization and release isolation

- Backed up and SHA-256 verified the ten pending files, restored the experimental HTTP controller to HEAD, and updated batch regression assertions to match the authorized HTTP route and CLI-only V1.1 gate.
- Updated the isolated F05 tests: human authorization and station scope remain exercised through HTTP; a test-only loopback probe calls the actual V1.1 gate under HTTP SAPI with both CLI flags set. A generic HTTP 500 is recorded as an observation, never accepted as proof of the gate.
- The release builder now archives only a single pinned HEAD commit; staged, modified and untracked runtime files cannot enter the artifact. Regression verifies the packaged router and controller match HEAD, excludes an untracked runtime file and validates artifact checksums.
- Known limitation remains: the published HTTP journey controller can persist Level 2 before V1.1 J1 is rejected. The isolated F05 fixture observed HTTP 500 with one Level 2 row and no journey/J1/J2 writes. This observation does not approve HTTP V1.1 persistence or resolve the limitation.
- Scope: `scripts/build_api_release_artifact.sh`, `tests/v2_journey_batch_level2_tests.php`, `tests/run_v2_f05_http_comodines.sh`, `tests/v2_level2_f05_http_comodines_tests.php`, `tests/v2_release_artifact_committed_tree_tests.sh`, this changelog; no frozen contract, J1/J2 algorithm, operational database, permission, deployment, staging, commit or push change.

## 2026-11-30 — Temporary access PunchEvent binding

- `TEMPORARY_CODE` ingestion now requires UUIDv4 `request_uuid` and `validation_uuid`, rejects PIN-bearing metadata, and verifies a `USED` authorization against the authenticated device, resolved station, canonical worker/reference, request, and validation IDs before inserting the immutable PunchEvent.
- The authorization row is locked in the caller's transaction. The existing raw-event metadata stores the contract-required correlation IDs; the raw event and Level 2 sidecar share the same transaction. The schema and public contracts were not changed.
- Request creation retries now compare the complete original request context/payload (device, station, worker, external reference, reason); incompatible reuse returns an idempotency conflict. Duplicate-key races read back and resolve only an identical request.
- Validation: isolated, network-disabled disposable MariaDB with two loopback HTTP servers: 43/43 binding assertions PASS, including concurrent reuse (one accepted, one conflict), consumed/pending authorization cases, event UUID replay/conflict, deferred delivery after PIN expiry, and rollback/retry after raw-event and Level 2 sidecar failures. The destructive legacy `run_v2_temporary_access_tests.php` also passed 71/71 in a second isolated schema on that disposable server; its test fixture was corrected to use the published `tb_usuarios` columns. Related non-destructive temporary-access and administrative-PIN suites: 112/112 PASS. PHP lint, shell syntax and `git diff --check` PASS.
- No operational database, Portal3, Lector, contract, Architecture Freeze, production migration, commit, push, or deployment was changed.

## 2026-11-30 — Cierre focalizado de bloqueos de seguridad de acceso temporal

- B01: la ingesta ahora valida la forma JSON de `metadata`, detecta nombres de campos sensibles también en objetos anidados para todos los métodos de captura, reserva `request_uuid` / `validation_uuid` para `TEMPORARY_CODE` y rechaza los identificadores correlacionados anidados. Los rechazos ocurren antes de persistir PunchEvent o metadata Level 2 y no incluyen valores recibidos en la respuesta. La suite HTTP aislada pasó 52/52; el runner legacy de acceso temporal pasó 71/71. La inspección por nombres de campo no puede reconocer un secreto arbitrario etiquetado con una clave inocua; una prohibición exhaustiva de valores requiere un esquema de metadata cerrado aprobado.
- B02: el experimento aislado con 200 000 eventos comparó la búsqueda actual JSON sobre metadata (`EXPLAIN` sin índice aplicable; mediana observada 167.829 ms, máximo 173.020 ms en 12 ejecuciones) con una búsqueda de igualdad sobre el índice único existente de `successful_validation_uuid` (estimación de una fila; mediana 0.050 ms, máximo 0.153 ms). Se preparó una propuesta aditiva para persistir estado y UUID enlazado en la fila de autorización, pero no se cambió esquema ni código. La propuesta, su tratamiento conservador de autorizaciones históricas `USED` y la reversión permanecen pendientes de aprobación expresa del propietario y validación MariaDB 10.11 en PREPROD; las mediciones sintéticas no son garantía de latencia operativa.
- B03: se corrigieron únicamente fixtures del runner destructivo. La tabla legacy de asistencia se crea en el esquema sintético con las columnas del modelo físico publicado; los trabajadores sintéticos incluyen su número explícito y los payloads de los casos HMAC contienen el envelope completo. La comparación con el commit base, usando el mismo fixture corregido y MariaDB desechable equivalente, terminó 18/18 en base y 18/18 en el árbol actual: los cinco fallos originales fueron omisiones/incompletitud del fixture, sin regresión de ingesta demostrada.
- Regresiones relacionadas: 112/112 en nueve suites de acceso temporal/PIN administrativo, además de 13/13 validaciones de UUID y 37/37 de política M11. PHP lint, sintaxis de shell y `git diff --check` pasaron. Las pruebas destructivas se ejecutaron solamente en MariaDB sintética con socket privado, red deshabilitada y puerto 0; los recursos temporales se eliminaron. No se ejecutó migración, grant, ni operación contra Fedora operativa, PREPROD o producción.
- Archivos modificados en esta intervención: `modelo/v2/IngestaPunchV2Controller.php`, `tests/v2_temporary_access_punch_binding_mariadb_tests.php`, `tests/run_v2_temporary_access_tests.php`, `tests/run_v2_tests.php` y este changelog; se conservaron `modelo/v2/TemporaryAccessV2Service.php` y los dos archivos nuevos del runner que ya formaban parte de los cambios locales previos. B02 queda `BLOCKED_PENDING_OWNER_SCHEMA_APPROVAL`; no se autoriza publicación ni despliegue con ese bloqueo pendiente.

## 2026-11-30 — Cierre local B02: vinculación indexada de marcación temporal

- Se implementó localmente la vinculación durable de autorizaciones de acceso temporal con el PunchEvent aceptado. La validación nueva consume la autorización como `USED/PENDING`; el controlador persiste PunchEvent, metadata Level 2 opcional y el enlace `LINKED` en la misma transacción/conexión. Reintentos requieren UUID y contexto exactos; las autorizaciones preexistentes quedan en `LEGACY_REVIEW`, sin backfill ni mutación histórica.
- La consulta operativa dejó de escanear `metadata_json` con `JSON_EXTRACT`: ahora busca `successful_validation_uuid` por el índice UNIQUE existente y bloquea únicamente esa autorización. La recuperación de una marcación histórica usa el índice compuesto existente `(id_dispositivo,event_uuid)`. No se añadió índice ni se alteró la tabla de marcaciones crudas.
- Se preparó la migración aditiva `migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql`, que añade únicamente `punch_binding_state` y `linked_punch_event_uuid`, y una nota de rollback no destructivo. El plan de corte incluye preflight, conciliación histórica de solo lectura, respaldo y orden de despliegue. Ninguna sentencia se ejecutó en una base operativa.
- Validación en MariaDB 11.8.8 sintética, desechable, con socket privado, `--skip-networking` y puerto 0: migración limpia y actualización; binding 76/76; acceso temporal legacy 71/71; ingesta general 18/18; limpieza del entorno confirmada. La prueba de 200 000 eventos observó `EXPLAIN` anterior sobre `PRIMARY` con acceso `index` y 2 filas estimadas frente a acceso `const` por `idx_successful_validation` y 1 fila estimada. En 12 mediciones, la búsqueda anterior tuvo mediana/máximo 163.406/167.653 ms y `Handler_read_next` 200012; la nueva tuvo 0.066/0.096 ms, `Handler_read_next` 0 y `Handler_read_key` 1. Doce transacciones HTTP completas tuvieron mediana/máximo 165.534/167.399 ms. Son mediciones sintéticas, no una garantía de producción.
- Compatibilidad MariaDB 10.11: el DDL usa sintaxis documentada compatible, pero la migración no se ejecutó con un servidor 10.11 ni en PREPROD. `ALGORITHM=INSTANT`, duración/metadata locks, disco, grants y esquema operativo deben verificarse en el preflight autorizado. No hubo DDL/DML operativo, cambio de contrato, Architecture Freeze, código de Portal3/Lector, staging, commit, push ni despliegue.
- B01 conserva su límite documentado: la detección de material sensible por nombre de campo no detecta secretos bajo una clave arbitraria e inocua; no se cerró el catálogo de metadata ni se alteró el contrato. B03 conserva sus fixtures y resultados previos.
- Archivos de esta fase: `modelo/v2/TemporaryAccessV2Service.php`, `modelo/v2/IngestaPunchV2Controller.php`, `tests/run_v2_temporary_access_tests.php`, `tests/run_v2_tests.php`, `tests/v2_temporary_access_punch_binding_mariadb_tests.php`, `tests/run_v2_temporary_access_punch_binding_mariadb_tests.sh`, `migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql`, `migraciones/v2/2026_11_30_000001_rollback_v2_temporary_access_punch_binding.sql`, `docs/v2/TEMPORARY_ACCESS_INDEXED_PUNCH_BINDING_MIGRATION_PLAN_V1.md` y este changelog. B02 queda implementado y validado localmente; la migración operativa y el corte siguen sin ejecutar y requieren autorización operativa independiente.

## 2026-11-30 — Validación final precommit B02 en MariaDB 10.11 y 11.8

- Se repitió la validación integrada en MariaDB sintética, desechable y sin red: MariaDB 10.11.19 pasó instalación limpia/actualización, vinculación de acceso temporal 76/76, regresión legacy 71/71 e ingesta 18/18. La suite independiente Level 2 pasó 16/16 en otro esquema sintético 10.11.19. MariaDB 11.8.8 pasó instalación limpia/actualización y las mismas suites: 76/76, 71/71 y 18/18. Los entornos aislados fueron eliminados al terminar. No se usó PREPROD/Fedora operativa.
- La migración solicita explícitamente `ALGORITHM=INSTANT`; el DDL completo de dos columnas pasó en ambas versiones. En 10.11.19, una prueba aislada adicional confirmó que un lector transaccional abierto retiene el metadata lock: el ALTER expiró con error 1205 al segundo configurado; después de liberar la transacción, el mismo ALTER instantáneo pasó. `INSTANT` evita copiar/reconstruir filas, pero no evita esperar por metadata locks. El tiempo/bloqueo del esquema PREPROD real sigue sin medirse.
- La prueba sintética de 200 000 eventos encontró antes acceso `index` por `PRIMARY`, estimación de dos filas, mediana/máximo de 167.516/176.260 ms, `Handler_read_next` 200012 y `Handler_read_key` 0; después, acceso `const` por `idx_successful_validation`, estimación de una fila, 0.059/0.089 ms, `Handler_read_next` 0 y `Handler_read_key` 1. Doce transacciones HTTP completas tuvieron 165.024/166.041 ms. En MariaDB 11.8.8 los valores correspondientes fueron 163.434/166.370 ms antes, 0.057/0.090 ms después y 165.945/167.389 ms para transacciones HTTP. Son resultados de fixtures sintéticos, no pronóstico de latencia en Plesk.
- El estado PREPROD de 40 marcaciones `BIOMETRIC`, cero `TEMPORARY_CODE`, cero autorizaciones `USED` y una `EXPIRED`, así como los grants reportados, procede exclusivamente del propietario y no fue consultado independientemente. Bajo ese snapshot no se indica conciliación/backfill histórica, pero los conteos deben repetirse inmediatamente antes de corte. Las definiciones completas de triggers siguen pendientes de inspección administrativa (`SHOW CREATE TRIGGER`); la cuenta runtime no podía leerlas.
- Se actualizó el plan para exigir drenaje de escritores, preflight inmediato, verificación de triggers, timeout corto revisado y ejecución de `ALGORITHM=INSTANT` sin fallback a copia. El rollback de código a la versión anterior no es seguro por sí solo: el writer publicado no impone el vínculo. La alternativa fail-closed propuesta es bloquear todo `POST /api/v2/punch-events` en el Apache/Nginx efectivo hasta restaurar código compatible; ese control no está configurado ni verificado y también interrumpe la ingesta biométrica.
- Verificación final: PHP lint, sintaxis Bash y whitespace check sin errores; Architecture Freeze y contrato de acceso temporal sin cambios. Los archivos locales continúan sin staging. No se ejecutó DDL/DML operativo, grant, staging, commit, push ni despliegue. Las migraciones y el corte permanecen pendientes de autorización y validación operativa.

## 2026-11-30 — Propuesta contractual de acceso temporal con doble origen

- Se agregó `docs/contracts/CHECADOR_V2_TEMPORARY_ACCESS_DUAL_ORIGIN_ADDENDUM_PROPOSAL_V1.0.md`, estado `DRAFT — PENDING OWNER APPROVAL`. Define el flujo de alerta de huella sin identidad y la generación directa supervisada, preservando el escritor API, Device Auth, alcance por estación/dispositivo, el binding PENDING/LINKED, el comportamiento de ingesta y las reglas M11/J1/J2.
- La propuesta diferencia lo documentado en V1.0 de lo no implementado: V1.0 narra tres intentos y define el motivo genérico, pero el API actual no recibe alertas biométricas sin trabajador; la solicitud actual requiere `external_worker_reference`, y la validación actual también la exige. El audit de Gatekeeper no es una fuente de fallos de huella ni admite eventos sin trabajador.
- Se documentaron como decisiones nuevas pendientes la entidad separada para alertas anónimas, el HMAC indexado para resolución PIN-only, el rate limit durable sin bloquear la autorización de otra persona, códigos de motivo, contratos HTTP y rollout. La propuesta identifica la aprobación arquitectónica adicional necesaria para persistir un objeto de alerta nuevo y no modifica Architecture Freeze ni contratos vigentes.
- Sólo se modificó documentación. No hubo cambios de PHP, Portal3, Lector, esquema, permisos, SQL operativo, pruebas, commit, push o despliegue. La implementación queda bloqueada hasta aprobación expresa del addendum y de sus decisiones de seguridad/arquitectura.

## 2026-11-30 — API-01A pruebas focalizadas de persistencia

- Se añadió un runner reproducible para MariaDB 10.11.19 sintética, sin red y con socket privado, que ejecuta las migraciones sobre esquemas limpio e incremental y utiliza dos conexiones y una cuenta runtime sintética. Cubre el repositorio de bloqueo y transición de alertas, preservación de vinculaciones históricas, identidad compuesta, unicidad, rollback y exclusión de locks. No cubre todavía emisión, validación ni limitador; API-01 continúa incompleta.
- La inicialización de la imagen usa un servidor temporal; el runner espera expresamente que termine antes de iniciar las pruebas. El primer intento detectó una desconexión durante el apagado de ese servidor; el runner se corrigió y se repitió sobre el servidor definitivo. La inspección de índices se realiza con la cuenta administrativa sintética porque la cuenta runtime sin privilegios sobre otras tablas no puede ver todos los índices.
- No se ejecutó SQL en bases operativas ni se modificaron contratos aprobados, Architecture Freeze, Portal3 o Lector. No se hizo staging, commit, push ni despliegue.

## 2026-11-30 — API-02A desafío HTTP

- Se conectó la ruta de desafío al Device Auth vigente, al gate deshabilitado por defecto, a la validación de UUID y a la reserva del límite bajo lock del dispositivo y transacción. La credencial y estación se revalidan dentro de la transacción; el token se devuelve sólo después del commit. Los reintentos inmediatos conservan la fecha de emisión y no aumentan la capacidad; no se renueva un desafío vencido.
- Se compara la clave de desafío con los secretos configurados de JWT, PIN administrativo, integridad raw, operación de dispositivo y lookup temporal, además del secreto Device Auth presentado; no se imprimen valores. La independencia respecto de secretos de otros dispositivos almacenados como hashes no se acredita mediante esa comparación.
- MariaDB 10.11.19 sintética sin red y dos servidores HTTP loopback: 14/14 aserciones HTTP PASS; fallo sintético de inserción produjo 503 sin fila persistida. La regresión de persistencia pasó 17/17; configuración 10/10 y desafío 8/8. No se modificó ingesta, J1/J2, M11, contratos compartidos, datos operativos ni se desplegó.

## 2026-11-30 — API-02B recepción HTTP de alertas

- Se añadió la ruta de creación de alertas sin trabajador: Device Auth, gate, validación del cuerpo, revalidación de credencial/estación bajo lock, comparación idempotente antes de comprobar el desafío, límite persistente y escritura transaccional. El HMAC de identidad del payload utiliza un anillo separado del desafío, con identificador de clave retenido para reintentos.
- En MariaDB 10.11.19 sintética sin red: 22/22 aserciones HTTP PASS con dos dispositivos, idempotencia, contenido divergente, contexto y firma inválidos, TTL, concurrencia y límite; error de inserción del registro de límite produjo 503 y rollback de la alerta. Regresión desafío HTTP 14/14, persistencia 17/17, configuración 10/10 y criptografía 8/8 PASS. Las comprobaciones de expiración física de una alerta ya guardada y dispositivos en estaciones diferentes permanecen pendientes; no se acredita activación operativa.
- No se cambió PunchEvent, J1/J2, M11, contratos compartidos o datos operativos; no se ejecutó migración operativa, commit, push ni despliegue.

## 2026-11-30 — API-02C expiración y aislamiento de alertas

- Un reintento idempotente de una alerta OPEN cuyo vencimiento llegó se transforma transaccionalmente en EXPIRED mediante el reloj UTC del servidor, conservando su vencimiento original. No se requiere tarea programada y ningún reintento reactiva el estado terminal.
- Se verificó con dos dispositivos autenticados en estaciones sintéticas diferentes, recuperación con HMAC de payload tras rotación conservando clave anterior, configuración de clave ausente y el límite temporal exacto con reloj controlado de sesión exclusivamente en MariaDB sintética. Se deniega reutilización detectable de la clave de payload con la del desafío o lookup; secretos Device Auth de otros dispositivos sólo están disponibles como hashes y su independencia no fue demostrada.
- Alertas HTTP 32/32 más rollback PASS; desafío HTTP 14/14 más rollback PASS; persistencia 17/17; configuración 12/12 y criptografía 8/8 PASS. Los permisos de la cuenta sintética se limitaron a las tablas usadas por Device Auth, locks, alertas y límites; no se examinaron grants operativos. MariaDB 10.11.19 sin red y sus contenedores se eliminaron. No se alteraron contratos, Architecture Freeze, bases operativas, Portal3, Lector ni PunchEvent; no hubo commit, push o despliegue.

## 2026-11-30 — API-03/04 avance parcial

- Se añadieron rutas de rechazo y cancelación de alertas por identidad compuesta, con JWT/ACL existente, comprobación de estación, lock de dispositivo y alerta y transición condicionada. El gate de alertas permanece deshabilitado por defecto. Sólo se verificó por HTTP el rechazo de solicitudes sin JWT; no se acreditó aún su recorrido administrativo autorizado ni el drenaje con el gate deshabilitado.
- Regresiones sintéticas: alertas HTTP 34/34 y rollback; desafío 14/14 y rollback; persistencia 17/17; configuración 12/12 y criptografía 8/8. Pruebas de política heredada 13/13, guard de validación 15/15 y gate escritor 21/21. Emisión directa, autorización desde alerta, colisiones y pruebas administrativas completas quedan pendientes; API-03/04 no está terminada.

## 2026-11-30 — API-03A-1 decisiones administrativas con JWT

- Se amplió el fixture HTTP aislado con dos estaciones, dos dispositivos y actores institucionales sintéticos. JWT real y ACL heredada: encargado autorizado rechazó y canceló alertas, actor sin edición y encargado de otra estación fueron denegados; con creación de alertas deshabilitada el rechazo continuó disponible. El readback confirmó actor, estados y alerta de la otra estación intacta.
- Suite HTTP de alertas 40/40 PASS más rollback; MariaDB 10.11.19 sintética sin red, contenedor eliminado. El primer arranque falló al no pasar stdin al cliente SQL del fixture; se corrigió y se ejecutó la suite satisfactoriamente. No se ejecutó emisión de PIN ni se modificaron bases operativas, contratos o Architecture Freeze.

## 2026-12-01 — Validación HTTP PIN temporal de origen directo

- Se incorporó una regresión HTTP aislada que emite por la ruta administrativa directa y valida el mismo PIN por Device Auth en modo PIN-only, usando la misma estación, dispositivo y llaves HMAC sintéticas. La ruta resolvió al colaborador canónico; se verificaron HMAC de búsqueda, bcrypt, expiración UTC, consumo único, reintento idempotente, rechazo de reutilización, intento incorrecto, estación/dispositivo manipulados y PIN con cero inicial. Las 13 aserciones HTTP pasaron.
- El guard de validación reportaba fallos por aserciones de forma/cadenas obsoletas, no por fallos reproducidos del flujo: se actualizaron a las consultas, helpers y respuestas centralizadas vigentes. Resultado: 17/17. Persistencia 17/17, configuración 15/15 y regresiones de desafío/diagnóstico 15/15; PHP lint, sintaxis de shell y `git diff --check` PASS. La prueba integrada usó MariaDB 11.8.8 desechable sin red y HTTP loopback; el entorno sintético se eliminó.
- No se modificó lógica productiva, contratos, Architecture Freeze, Portal3, Lector, bases operativas ni configuración de Plesk. La prueba física del propietario sigue pendiente: confirmar que el Lector envía exactamente `temporary_pin` y `validation_uuid` (sin `external_worker_reference`) y registrar sólo estado/código HTTP y hora de correlación, nunca el PIN ni credenciales. No hubo commit, push ni despliegue.

## 2026-12-01 — API08 clasificación batch de DAY_OFF

- El procesador batch ahora termina como `SKIPPED` con código 0 cuando el descanso explícito no tiene marcaciones sin atribuir ni trabajo J1/J2 pendiente. No materializa jornadas, no ejecuta Level 2 y no escribe pareos o cálculos para ese caso. Usa la zona horaria efectiva histórica, el intervalo local semiabierto convertido a UTC y la estación física canónica.
- Un descanso con marcaciones no atribuidas o con timestamp sin resolver queda `BLOCKED` para revisión y conserva los eventos crudos; no se inventan entradas, salidas, horas ni faltas. Un evento ya asociado a una jornada SCHEDULED nocturna no se reasigna al día de descanso. Se conservan las materializaciones DAY_OFF y el historial append-only; un J1 sin su J2 correspondiente continúa bloqueado. Las asignaciones no materializadas se vuelven a resolver en ciclos posteriores; una jornada materializada permanece como hecho inmutable.
- Pruebas focalizadas en MariaDB 11.8.8 sintética, privada, sin red y con puerto 0: T04/T05 existentes 2/2; suite API08 17/17; Level 2 batch 37/37; seguridad batch 10/10; procesador/paginación/checkpoint 23/23. El primer intento sandbox no pudo abrir el socket Unix (`Operation not permitted`); las ejecuciones aisladas autorizadas completaron el runner y eliminaron sus instancias temporales. El estado operativo del trabajador 541 no se consultó: se entrega una consulta de solo lectura para Plesk.
- No se modificaron contratos, Architecture Freeze, J1/J2, Level 2, M11, Portal3, Lector, Plesk, systemd ni bases operativas. La publicación y despliegue permanecen pendientes de revisión y autorización del propietario.

## 2026-12-02 — API 01/04 simulación funcional aislada

- Se corrigieron fixtures sintéticos T09-B y T12/T13 para que la generación del dispositivo preceda a las ventanas históricas evaluadas. No se modificaron las reglas temporales de Level 2 ni los escritores de J1/J2.
- La ruta HTTP sintética de PIN directo ahora valida el enlace de la marcación aceptada con `request_uuid` y `validation_uuid`, el reintento idempotente y el rechazo de reutilización con otro evento. El fixture añade el historial sintético de estación que requiere la resolución física canónica. El runner de enlace aplica las dos migraciones aditivas y configura llaves de prueba independientes.
- La suite heredada de acceso temporal ahora aísla escenarios posteriores del bloqueo de 60 segundos por dispositivo, verifica explícitamente ese bloqueo y verifica los campos acotados del diagnóstico sin secretos. En MariaDB sintética: acceso temporal 72/72, enlace HTTP de marcación 76/76, persistencia 17/17, ingesta 18/18, configuración 15/15, PIN guard 17/17, desafío 8/8 y diagnóstico seguro 7/7.
- Validación funcional adicional: telemetría Level 2 18/18; pareo J1 18/18; cálculo J2 14/14; incidencias de esquema 10/10; corte M06 13/13; cobertura 51/51; autorización SERVICE 28/28; batch DAY_OFF 17/17. Batch T09-B confirmó transición INCOMPLETE → VERIFIED y nuevas revisiones J1/J2; T12/T13 confirmó recuperación de J2 tras interrupción y 3,600 segundos trabajados. Comodines CLI pasó en su entorno aislado con Level 2 VERIFIED, una jornada efectiva, J1/J2 y segundo ciclo idempotente.
- Todas las instancias MariaDB sintéticas y servidores HTTP loopback se cerraron y retiraron. No se modificó PHP productivo, Architecture Freeze, contratos compartidos, Portal3, Lector, Plesk ni datos operativos. Las pruebas con Lector físico y la lectura operativa desde Portal3 siguen fuera de esta simulación.

## 2026-12-02 — Cierre de lectura de resultados de asistencia

- Se amplió el runner J2 sintético con readback SQL de llegada tardía (+600 s, 28,200 s trabajados) y salida anticipada (-900 s, 27,900 s trabajados). Ambos siguen siendo métricas factuales `CALCULATED`; no se emiten `RETARDO` ni una conclusión disciplinaria de salida anticipada. La suite J2 pasó 16/16, incluyendo turno nocturno, datos parciales, día de descanso, ausencia de marcaciones, idempotencia e inmutabilidad.
- P3G-D pasó 40/40 en MariaDB aislada y sin red. El readback confirmó FALTA de revisión 2 asociada a jornada y cálculo únicamente después de petición HTTP autorizada; una petición de resolución sin permiso fue rechazada. Sin autorización humana, la ausencia se conserva como `REVIEW_REQUIRED`/`PENDING_REVIEW`, nunca como falta automática.
- No se cambió PHP productivo, reglas J1/J2, contratos, Architecture Freeze, Portal3, Lector ni datos operativos. La instancia desechable fue eliminada. La lectura en Portal3/PREPROD y la escritura de incidencias M06 siguen sin validación operativa.

## 2026-12-02 — Cierre focalizado de regresiones administrativas

- Se corrigieron exclusivamente fixtures de prueba para usar la correspondencia canónica entre localidad y estación física, y para aportar evidencia Level 2 que los escenarios de evaluación administrativa requieren. P3G-D pasó 40/40 y `tests/v2_administrative_runtime_tests.php` pasó 10/10 en MariaDB 11.8.8 sintética y aislada.
- R01 y R11 quedaron verificadas con los IDs de localidad/estación coherentes. R19 ahora espera `REVIEW_REQUIRED` / `PENDING_REVIEW` sin autorización humana. P3G-D verificó por HTTP una FALTA final sólo tras autorización humana, incluida su relación de procedencia con la aplicación de incidencia activa; también pasó la regresión de no escritura en tablas legacy.
- No se modificó código productivo ni contratos. Los cambios locales de PIN, el perfil E2E, el ajuste API08 y los documentos operativos anteriores se conservaron fuera del conjunto de esta actividad.
- Level 2 permanece pendiente de decisión contractual: el contrato congelado define `source_timestamp` como base de atribución temporal y exige vigencias efectivas de política, mientras la implementación observada evalúa la atribución de telemetría con `observado_at_utc`/recepción y el esquema actual selecciona políticas por referencia activa sin rango efectivo. No se cambió algoritmo ni esquema; se requiere aclaración aprobada antes de afirmar conformidad integral.

## 2026-12-02 — Level 2: atribución de origen y snapshot de política

- El evaluador Level 2 ahora comprueba para marcaciones gobernadas relevantes que `source_timestamp_raw` y `effective_timezone` proyecten al `ocurrido_at_utc` persistido. Un dato de origen sin resolver o contradictorio no puede obtener `VERIFIED` por telemetría saludable. El tiempo de recepción no reemplaza la ocurrencia ni el indicador de diferencia por entrega tardía se trata como prueba de reloj incorrecto.
- El manifiesto Level 2 incorpora los parámetros exactos de la política aplicada y su digest los cubre. Si una referencia ya evaluada cambia sus parámetros, la evaluación falla cerrada sin persistir una versión conflictiva; el cambio debe usar una referencia nueva. No se agregaron tablas ni columnas. Las evaluaciones anteriores conservan su evidencia; las creadas antes del snapshot no contienen por sí solas los parámetros históricos.
- La suite focalizada en MariaDB 11.8.8 sintética aislada pasó 22/22, incluyendo fuente/ocurrencia inconsistente, timestamp gobernado irresoluble y modificación posterior de parámetros. El entorno temporal fue eliminado. Se preparó `docs/v2/CHECADOR_V2_LEVEL2_TEMPORAL_ATTRIBUTION_POLICY_SNAPSHOT_ADDENDUM_V1.0_DRAFT.md`; permanece borrador hasta aprobación y publicación contractual.
- No se modificó Architecture Freeze, el contrato Level 2 congelado, Portal3, Lector ni bases operativas. PHP lint y `git diff --check` pasaron.

## 2026-12-02 — Aprobación de adenda Level 2 y paquete de release

- El propietario aprobó la aclaración de atribución temporal y snapshot de política. Se formalizó `docs/v2/CHECADOR_V2_LEVEL2_TEMPORAL_ATTRIBUTION_POLICY_SNAPSHOT_ADDENDUM_V1.0.md` como adenda aprobada, complementaria al contrato Level 2 V1.1; el contrato base y Architecture Freeze permanecen intactos.
- La adenda registra la selección por referencia inmutable y fila activa, el snapshot de parámetros para evaluaciones nuevas y la limitación de reconstrucción de parámetros en evaluaciones anteriores al snapshot. No se añadieron vigencias temporales, tablas ni migraciones.
- La suite focalizada Level 2 pasó 22/22 y la regresión batch Level 2 37/37; `git diff --check`, PHP lint y sintaxis del runner pasaron. El runner E2E de ocho horas solicitado no está presente en este checkout y queda como verificación pendiente, no como PASS.
- No se hizo staging, commit, push, despliegue ni conexión a bases operativas.

## 2026-12-03 — M11 T11 configuración versionada por estación

- Se incorporó una suite reproducible HTTP para `POST /api/v2/attendance-policies` sobre MariaDB desechable y loopback, reutilizando JWT, permisos M11 y resolución canónica del alcance. Verifica dos estaciones con tolerancias, plazos y umbrales distintos, readback HTTP/SQL, fechas prospectivas, historial, idempotencia y rechazos por parámetro, permiso y alcance.
- La ejecución confirmó que un cliente anterior que omitía `possible_absence_threshold_minutes` creaba una versión nueva con `NULL`, descartando silenciosamente el umbral vigente de esa misma estación. El escritor ahora hereda ese campo de la versión precedente de la localidad; sin valor anterior conserva `NULL`. Si el valor heredado deja de superar la nueva tolerancia, no escribe la versión y responde `POLICY_THRESHOLD_INCOMPATIBLE` (422). No hay default global ni lectura cruzada entre estaciones.
- La suite pasó 24/24 aserciones en MariaDB 11.8.8 aislada, con servidor HTTP loopback, socket privado, `--skip-networking` y puerto 0. La regresión de configuración M11 existente pasó 22/22; PHP lint, sintaxis del runner y `git diff --check` pasaron. La instancia temporal se retiró. Architecture Freeze, políticas históricas y bases operativas no se modificaron.

## 2026-12-02 — E2E integrado API/Portal3 y aplicación M06 pendiente

- Se ejecutó el runner existente de ocho horas desde el repositorio Portal3, apuntándolo al checkout local de API. El runner creó MariaDB sintética aislada sin red y retiró el entorno al terminar. La ingesta HTTP recibió cuatro marcaciones; el CLI local produjo Level 2 `VERIFIED`, J1 `EXACT_PAIR`, J2 `CALCULATED` y 28,800 segundos para cada una de dos jornadas. Las lecturas diaria y semanal de Portal3 respondieron HTTP 200. El flujo PIN temporal pasó generación, validación, consumo, vínculo con marcación y rechazo de reutilización.
- El ciclo M06 autenticado persistió sus operaciones de ciclo de vida, pero la evaluación API HTTP 200 no creó la fila correspondiente en `op_rh_v2_incidencias_aplicaciones`; Portal3 mostró que no había incidencia aplicada. El runner terminó con código 0, pero no tiene una aserción que haga fallar por esta ausencia, por lo que la aceptación E2E de incidencias queda incompleta.
- El servicio administrativo API existente crea aplicaciones al crear/revisar una incidencia `ACTIVE` y la evaluación consume aplicaciones ya persistidas. El corte aprobado de M06 permite a Portal3 escribir maestro/revisiones, pero su addendum no autoriza aplicación automática. No se añadió un escritor ni se cambió código: queda pendiente confirmar expresamente si API puede materializar de forma idempotente la aplicación derivada durante la evaluación, sin alterar el maestro ni las revisiones que administra Portal3.
- El resultado de ocho horas y PIN valida el Level 2 local aprobado; no acredita PREPROD ni producción. No se modificaron Portal3, Lector, Architecture Freeze, contratos ni bases operativas; no hubo commit, push ni despliegue.

## 2026-12-02 — Aplicación derivada M06 durante evaluación canónica

- Conforme a la autorización expresa del propietario, `AdministrativeEvaluationService::evaluateCalculationRevision()` materializa y verifica aplicaciones derivadas para incidencias cuya revisión actual está `ACTIVE`, aprobada, dentro de su rango local y con alcance `WORKER` o `WORKPLACE` coincidente. La escritura y la evaluación usan la misma conexión/transacción; se reutiliza la identidad única existente por jornada y revisión. Alcances no resolubles y shifts no `SCHEDULED` fallan cerrados. Portal3 conserva la escritura única del maestro y revisiones; los seis POST administrativos del API siguen cerrados.
- La evaluación excluye revisiones canceladas/no actuales sin borrar sus aplicaciones históricas. No se agregó decisión automática de `FALTA`, endpoint, tabla ni migración. La adenda aprobada está en `docs/v2/CHECADOR_V2_M06_DERIVED_APPLICATION_API_ADDENDUM_V1.0.md`; Architecture Freeze permanece intacto.
- `tests/v2_administrative_runtime_tests.php`: 12/12 bloques PASS en MariaDB 11.8.8 aislada. El runner E2E Portal3, ejecutado contra el API local en MariaDB aislada, verificó por HTTP la aplicación `APPLIED` ligada a la jornada/revisión, repetición con nueva clave idempotente reutilizando la fila, exclusión de revisión cancelada, presentación semanal de “1 incidencia” y el flujo PIN asociado. El runner completo terminó con código 1 por dos verificaciones independientes del bloque M06: una `FALTA` autorizada no proyectada porque la membresía se leyó como `DATA_INVALID`, y una aserción de Comodines sin cobertura/J1/J2 en ese fixture. Esos fallos quedan registrados y no se declaran aprobados.
- PHP lint, `git diff --check` e integridad del Architecture Freeze PASS. Las instancias sintéticas fueron retiradas. No hubo cambios en bases operativas, Plesk, Portal3 productivo, Lector, commits, push ni despliegue.

## 2026-12-02 — M11 retardo automático: adenda y migración aislada

- Se registró la aprobación del propietario para la clasificación administrativa automática de retardo y los cinco campos aditivos, incluyendo detección durante una jornada abierta sin declarar definitiva una atribución no confirmada. Se preparó la adenda aprobada y una migración sobre `op_rh_v2_evaluaciones_administrativas`, sin backfill ni tabla nueva.
- El runner focalizado verificó en MariaDB 11.8.8 sintética y sin red las cinco columnas anulables, tres claves foráneas y conservación íntegra de una evaluación anterior con los campos nuevos en NULL. La instancia se eliminó. El E2E global existente pasó con código 0 sobre la implementación anterior; no cubre la nueva migración ni una clasificación de retardo.
- La clasificación, la integración batch y las pruebas funcionales de retardo siguen pendientes. J2 calcula delta para una entrada parcial, pero una ventana Level 2 abierta puede dejar la atribución provisional. No se aplicó la migración a bases operativas ni se modificó el Motor, Architecture Freeze, Portal3, Lector o registros reales. No hubo commit, push ni despliegue.

## 2026-12-03 — M11 clasificación automática de retardo integrada al batch

- Se conectó `AutomaticLatenessClassifier` después de persistir J2 dentro del recorrido compartido y manteniendo el lock canónico del trabajador. El batch sólo intenta esta evaluación en modo execute y desde `automatic_lateness_from_local_date`; sin fecha configurada, la función permanece inactiva. Se conserva identidad SERVICE, autorización de estación, J1/J2, las revisiones históricas y los flujos humanos. La clasificación lee el delta J2, la revisión J1, la entrada cruda vinculada y la política efectiva M11; persiste `RETARDO`, `SIN_RETARDO`, `INDETERMINADO` o `PROVISIONAL` con las cinco referencias/snapshots aditivos aprobados. No crea FALTA ni aprobación, y deja una FALTA o revisión humana existente intacta.
- Migración y clasificador: 21/21 aserciones PASS en MariaDB 11.8.8 aislada, privada y sin red. Verificó conservación de historial, política/tolerancia, límites (incluido el segundo exacto y uno después), falta/ambigüedad de política o entrada, revisión humana, justificación activa/pending/revocada, idempotencia y liberación del lock. Batch real compartido: PASS para entrada 06:35, tolerancia 20 minutos, sin salida y reloj local antes de las 14:00. Readback: delta 2,100 s, J2 `PENDING_SYNC` sin segundos trabajados, M11 `PROVISIONAL`, tolerancia 1,200 s; el evaluador devolvió `UNKNOWN/WINDOW_OPEN`, no persistió evidencia Level 2 prematura y liberó el lock. La salida se mantuvo pendiente porque no había ocurrido todavía; el caso de retardo con ventana cerrada se probó aparte sobre J1/J2 canónicos, no como el mismo ciclo batch.
- El E2E existente de Portal3 ejecutó el API local y migración nueva en una instancia aislada. Las aserciones M11 pasaron por `journeyBatchProcessScope` con identidad SERVICE sintética para jornada puntual/idempotente, retardo cerrado con Level 2 `VERIFIED`, jornada nocturna y entrada sin salida. La última ejecución del runner completo terminó con código 1 en `REPORT_PERSISTED_LOCAL_PUNCHES_NOT_DISPLAYED` (HTTP 200, dos filas y horarios vacíos), antes de los bloques M06/Comodines posteriores; no se declara aprobado el E2E global ni la cobertura efectiva M11 dentro de ese runner. Un intento anterior encontró además `CLEAN_ROUTE_FAILED` en reporte. Esos resultados no se atribuyen a M11 ni se corrigieron aquí.
- Suites batch Level 2 37/37 y seguridad/paridad batch 10/10 PASS. Los runners MariaDB cerraron sus directorios sintéticos. No se aplicó migración operativa, no se alteraron registros reales ni se modificaron Portal3, Lector, contratos aprobados o Architecture Freeze. Validación de permisos SQL del nuevo escritor y primer despliegue/activación operativa quedan pendientes; no hubo commit, push ni despliegue.

## 2026-12-03 — M11 indicación provisional de posible retardo

- Se añadió `indicacion_retardo_provisional` al resultado del clasificador y una proyección `CASE` al contrato SQL de lectura existente, usando únicamente el estado `PROVISIONAL`, las referencias persistidas, el delta J2 y el snapshot de tolerancia M11. Devuelve `POSIBLE_RETARDO` si el delta supera la tolerancia, `SIN_POSIBLE_RETARDO` si queda dentro o en el límite, y `NULL` si faltan datos o la clasificación ya es definitiva. El estado persistido permanece `PROVISIONAL`; no se cerró Level 2 ni se añadió esquema.
- MariaDB 11.8.8 sintética: clasificador/migración 26/26; batch real antes de la salida mostró delta 2,100 s contra tolerancia 1,200 s, estado `PROVISIONAL`, indicador `POSIBLE_RETARDO`, `UNKNOWN/WINDOW_OPEN` y J2 sin segundos trabajados. La proyección de límite exacto retornó `SIN_POSIBLE_RETARDO`. Regresiones batch Level 2 37/37, seguridad/paridad 10/10, PHP lint y `git diff --check` PASS.
- La transición de la misma jornada y marcación desde provisional hasta definitiva no se ejecutó: la ventana técnica sigue abierta en el reloj real. No se simuló el reloj ni se forzó Level 2. No había imagen MariaDB 10.11.19 local disponible; sólo se probó 11.8.8. Persisten los bloqueos documentados del E2E global y de cobertura M11 efectiva; no se modificaron Portal3, Lector, Architecture Freeze, PREPROD ni datos operativos. No hubo commit, push ni despliegue.

## 2026-12-03 — Validación final M11 y cobertura Comodines

- La misma jornada sintética, marcación de entrada y política de 20 minutos pasó por el batch real con reloj virtual limitado al proceso CLI de pruebas: ventana abierta produjo `PROVISIONAL` + `POSIBLE_RETARDO`; después de completar telemetría saludable mediante el servicio real y cerrar la ventana, Level 2 produjo `VERIFIED` y M11 pasó a `RETARDO`. J1/J2 conservaron sus revisiones, los 1,500 segundos trabajados y la decisión humana `PENDING_REVIEW`; la repetición fue idempotente y el lock/checkpoint se verificaron. No se alteró el reloj del servidor ni se forzó Level 2.
- El escenario de cobertura efectiva de Comodines pasó en MariaDB aislada: origen 51, destino efectivo 52, estación física 2, la misma entrada, política M11 y tolerancia 1,200 segundos; la transición provisional `POSIBLE_RETARDO` → definitiva `RETARDO` fue generada por evaluación Level 2 real. La cobertura, autorización SERVICE, checkpoint y controles de concurrencia/revocación quedaron en el alcance del runner.
- El runner global de Portal3 terminó con código 0 sobre MariaDB desechable y el candidato API local `ed528717e00c441c1209d196fcbb30330b8f58ec` más cambios M11 locales, y el candidato Portal3 local `a98beb64a8ab0d3a44c28c7e3d3d29de99cdcfc4` más sus cambios locales. La regresión del lector M11 de Portal3 fue 7/7; el runner global verificó además M06, falta autorizada, PIN, Comodines y lectura semanal. No se aplicó migración operativa ni se modificaron PREPROD, Plesk, Lector, Architecture Freeze o registros reales.
- **Precisión de cierre:** una ampliación posterior del runner global añadió el caso M11 de retardo con cobertura efectiva de Comodines. Esa corrida terminó con código 1 antes de completar la lectura Portal3: la identidad de la base aislada pasó la atestación E2E, pero el fixture no contiene el grant SERVICE vigente ni la configuración institucional `checador_journey_service` requeridos por el contrato. Se añadió a `WorkplaceCoverageAuthorizationService` la aceptación exclusiva de la base E2E ya atestada (`CHECADOR_E2E_ISOLATED=1`, `APP_ENV=test`, CLI, socket local, `port=0`, networking deshabilitado y datadir/proceso temporal); la identidad operativa `journey-local` sigue fijada a `bd_admongas`. La suite SERVICE pasó 28/28 y el runner aislado Comodines pasó con denegación correcta tras revocar el grant, pero el E2E global ampliado sigue pendiente porque no se sembraron grants ni alcance artificiales y no se modificó Portal3.
- La versión local disponible fue MariaDB 11.8.8; MariaDB 10.11.19 no estaba instalada y el runtime rootless de Podman no pudo consultar imágenes porque `/run/user/1000/libpod` es de sólo lectura en el entorno. La compatibilidad específica 10.11.19 queda pendiente de ejecutar en una instancia descartable con imagen `mariadb:10.11.19`, sin red ni puerto publicado. No hubo commit, push ni despliegue.

## 2026-12-03 — Guard de base sintética para batch E2E

- Se extendió `journey_batch_runtime.php` para aceptar `checador_batch_isolated_v1` exclusivamente con el perfil E2E existente (`CLI`, `CHECADOR_E2E_ISOLATED=1`, `APP_ENV=test`, `DB_HOST=localhost`), transporte Unix y atestación efectiva de `ChecadorE2EIsolation`. La ruta operativa `bd_admongas`, PREPROD, los gates, la autorización SERVICE, el alcance institucional, locks y checkpoints conservan sus verificaciones existentes. El perfil E2E restaura una contraseña vacía sólo cuando PHP `proc_open()` omitió el valor vacío del entorno hijo; fuera del predicado E2E no normaliza la variable.
- Se documentó la extensión autorizada en `CHECADOR_V2_BATCH_E2E_ISOLATION_ADDENDUM_V1.0.md` y se amplió la suite del entorno CLI: 28/28 PASS. Paridad batch: 10/10 PASS; autorización SERVICE: 28/28 PASS; PHP lint y `git diff --check`: PASS.
- El runner global Portal3 se ejecutó contra MariaDB desechable con el API actual, pero terminó con código 1. El batch sí devolvió `EXECUTED` para el trabajador sintético de Comodines con Level 2 `UNKNOWN/WINDOW_OPEN` y resultado M11 `PROVISIONAL/POSIBLE_RETARDO`. El runner se detuvo en su aserción provisional antes del readback SQL y de la etapa de cierre/lectura; el resultado batch coloca `worker`, `station` y `date` dentro de `scope`, mientras el selector del fixture Portal3 busca esos campos en el nivel superior. Por la restricción de no modificar Portal3, quedan sin acreditar en esta corrida el readback SQL, el retardo definitivo, el badge y `STRICT_E2E_ASSERTIONS failures=[]`.
- No se modificaron Architecture Freeze, J1/J2, Level 2, clasificador M11, Portal3, Lector, PREPROD ni Interlomas. La instancia sintética se eliminó; no hubo commit, push ni despliegue.

## 2026-12-03 — Aceptación E2E de publicación M11

- Con el árbol candidato API staged y la fixture Portal3 vigente, el runner `tests/run_checador_e2e_eight_hours.sh` terminó con código 0 y `STRICT_E2E_ASSERTIONS failures=[]` sobre MariaDB desechable. El readback del trabajador sintético de Comodines confirmó `PROVISIONAL/POSIBLE_RETARDO` durante `WINDOW_OPEN`, transición a `RETARDO` después de Level 2 `VERIFIED`, revisión J1/J2 2, 3,000 segundos trabajados e idempotencia sin duplicados. Portal3 devolvió HTTP 200 con badge `Retardo`; alcance SERVICE autorizado y seis negativas pasaron. La instancia se retiró.
- Candidatos usados: API base `ed528717e00c441c1209d196fcbb30330b8f58ec` más los 18 archivos autorizados; Portal3 HEAD `a98beb64a8ab0d3a44c28c7e3d3d29de99cdcfc4` más sus cambios locales verificados. Esta corrida sustituye, para esta aceptación final, el fallo anterior del selector de la fixture. No se modificó Portal3, Lector, Architecture Freeze, Plesk ni PREPROD.

## 2026-12-03 — Cierre focalizado de matriz temporal M11

- Se ampliaron las aserciones del runner batch M11/M06 existente, sin cambiar código productivo: límites temporales exactos T01, replay/reutilización J1/J2 T02/T03, recuperación de entrada tarde T05 y simulación temporal de turno nocturno T09. T07 usa dos heartbeats reales en los extremos de la ventana y conserva la interrupción de 57,600 s: Level 2 persiste `INCOMPLETE` / cobertura operativa `INCOMPLETE`, mientras el estado J1 conserva `PENDING_SYNC_COMPLETION`; la alerta temporal sigue `POSIBLE_FALTA`, sin FALTA ni decisión humana.
- Ejecución integrada en Podman con MariaDB `10.11.19-MariaDB-ubu2204`, instancia desechable con `--network=none`, socket privado, puerto 0 y sin publicación de puertos: exit code 0. Readback confirmó T01 `06:20:00` pendiente, `06:20:01` vencida, `06:59:59` vencida y `07:00:00` posible falta; T05 recuperó `POSIBLE_FALTA` → `ENTRADA_RECONOCIDA` con delta 2,100 s / `POSIBLE_RETARDO`, timestamp original e idempotencia; T09 conservó la fecha laboral inicial sobre medianoche, con una jornada en la fecha de inicio y cero en la fecha civil siguiente.
- La misma corrida revalidó A05, A06, A07 y A10 junto con reconciliación M06 y políticas por estación; se conservaron las decisiones humanas, el gate contra FALTA automática, los datos originales y la idempotencia. `v2_device_entry_policy_m11_tests.php`: 37/37 con dependencias controladas. La aserción T08 sin obligación devolvió `NO_APLICA`; la suite previa del clasificador M11 26/26 contiene el caso SQL ambiguo `AMBIGUOUS_PAIRING` → `INDETERMINADO`. T11/T12 y A01–A10 restantes reutilizan evidencia previa sin repetir sus suites.
- PHP lint, Bash syntax y `git diff --check` PASS; Architecture Freeze SHA-256 sin cambio. Sin modificaciones productivas, migraciones operativas, E2E oficial desde HEAD, commit, push ni despliegue. El contenedor y sus datos sintéticos fueron eliminados.

## 2026-12-03 — M11 escritura operativa por localidad

- El escritor M11 conserva autenticación, permisos efectivos, alcance, transacción, idempotencia y vigencia prospectiva en los entornos operativos; acepta los tres parámetros J1 explícitos o hereda los tres de la última versión válida de la misma localidad.
- Archivos: `modelo/v2/AttendancePolicyV2Controller.php`, `tests/v2_m11_policy_http_tests.php`, `tests/run_v2_m11_policy_http_tests.sh` y adenda `docs/v2/CHECADOR_V2_M11_OPERATIONAL_POLICY_WRITE_ADDENDUM_V1.0.md`.
- Sin migraciones ni cambios de tablas operativas. Pruebas HTTP y MariaDB desechable: local, dev, preprod y production, 45 comprobaciones y cero fallos por ambiente; integración Portal3/API aislada con CSRF, permisos y seis parámetros, código 0.
- Sin despliegue ni validación visual. Las políticas reales y Architecture Freeze permanecen sin modificar.
## 2026-12-04 — B02 late exit for a canonically open overnight journey

- Connected the authorized exception through the device gate, real HTTP ingestion, canonical J1 attribution/plan, Level 2 scope and batch reevaluation. Eligibility requires the latest J1 V1.1 revision to contain one open segment with a valid original entry and no exit; the extension ends at the single received candidate and is rechecked under the existing worker lock. The original work date and PunchEvent fields remain unchanged.
- Synthetic authenticated HTTP E2E: temporary PIN entry validated and linked as TEMPORARY_CODE, 07:45 BIOMETRIC exit admitted after the ordinary 4-hour edge, exact pair persisted to the prior overnight journey, same-UUID replay idempotent, and no next-date journey created. Level 2 stayed `PENDING_SYNC_COMPLETION` and J2 stayed `PENDING_SYNC` because the fixture did not provide sufficient telemetry; neither was promoted or calculated artificially. Relevant gate, classifier and plan regressions passed.
- No migration or Architecture Freeze change. No operational data was used.

## 2026-12-04 — B03 authenticated administrative adjustment façade (local candidate)

- B03 adds an authenticated POST façade at `/api/v2/administrative-adjustments`, reusing the existing adjustment writer and administrative evaluator. It takes actor identity only from JWT, requires module `checador-v2-ajustes.editar` and resolved station scope, locks the exact shift, pins the latest calculation revision, uses an actor-scoped idempotency UUID, appends corrections/revocations, and commits adjustment plus evaluation link atomically. Missing-entry/exit operations record administrative `OVERRIDE_STATUS` without making raw punches or hours. No schema migration was added.
- Isolated HTTP/SQL candidate tests passed for missing entry/exit, correction, revocation, scope and permission denial, concurrency, rollback and idempotency. B03 files remain a separate uncommitted workstream.

## 2026-12-05 — F03 automatic reevaluation from post-window evidence

- `scripts/journey_batch_runtime.php` now detects new capture-frontier observations, durable sequence-audit events, device-generation registrations, and newly received raw events whose original or stored UTC time can affect the already evaluated technical window. The detector is limited to device/generation pairs authoritative for that window; Level 2 still validates the evidence and retains its existing status and operational-coverage rules. An unchanged selected frontier/ACK manifest is reused so an identical later heartbeat does not create new historical evaluations or J1/J2/M11 revisions.
- The existing isolated F02 MariaDB runner gained F03 scenarios for prior-day pending results followed by next-day frontier-only recovery, conflict invalidation, same-frontier replay, a post-window event, and the real batch preflight JSON. The preflight fixture now provides the required synthetic `no_colaborador` value and asserts `preflight.reason` plus `preflight.blockers`.
- MariaDB `10.11.19-MariaDB-ubu2204`, socket-only container with `--network=none`, port 0 and temporary datadir: F03 next-day recovery PASS (J1 revision 2 `EXACT_PAIR`, J2 `CALCULATED` 23,191 seconds, M11 `RETARDO`, delivery `VERIFIED`, operational coverage `INCOMPLETE`); identical heartbeat replay preserved all counts; post-window unrelated event, stale/missing frontier, sequence gap, conflict, no-punch/no-coverage, legacy `VERIFIED`, and preflight JSON checks PASS. Conflict-after-closure produced a new pending J1 revision, retained the two original raw punches, and remained idempotent on replay. The preflight batch retained exit code 2 and included `SHIFT_NOT_MATERIALIZED` plus its blocker; the assertion runner itself exited 0.
- PHP lint, runner Bash syntax and `git diff --check` passed. No migration, Portal3/Lector/Plesk/PREPROD or operational-data changes. The 13 historic Plesk preflight rejections remain undiagnosed pending read-only runtime evidence. No commit, push or deployment.

## 2026-12-05 — Fixture alignment for M11/F03 regression runner

- Updated `tests/run_v2_m11_lateness_batch_mariadb_tests.sh` to install the existing B01 attribution migration and isolated access-audit schema required by its current F03 scenarios. The access-audit migration is schema-rewritten only for the disposable test database.
- M11 policy HTTP runner: 73 assertions PASS. M11/F03 batch runner and F02/M06 regression runner: PASS on private MariaDB with network disabled, port 0, and temporary data removed. M06 cutover regression: 13/13 PASS.
- No production service logic, API contract, migration definition, ACL, Portal3, Lector, or operational database was changed. Per-type authorization configuration and direct Encargado M06 authorization remain pending their consolidated contract/schema approval.

## 2026-12-07 — Prompt 05/10: M06 effects, rest-day authority, and persisted reads

- The existing canonical batch now has isolated P01/P02 acceptance fixtures for an authorized early departure and official mission. Readback verified the linked applied incidence and reevaluation; early departure preserved the physical exit delta and original punches, while official mission created neither a physical punch nor worked seconds. Replay was idempotent. Revocation retained its historical application and returned the journey to review without changing factual punch data.
- Formalized the owner-approved Direction-only retrospective rest-day scheduling exception on the existing M03 route and audit table. P03 authenticated HTTP matrix: Direction retrospective exception 201 with actor/station/worker/reason audit; Encargado retrospective 403; out-of-locality manager 403; ordinary future in-scope manager scheduling 201. No raw punch or M06 category is created by the exception.
- P06/P07 exercised the daily and weekly `GET /api/v2/journeys/persisted` reads using an isolated MariaDB 10.11.19 account with table-level SELECT only. Both reads returned HTTP 200 and the persisted evaluation; INSERT to derived evaluation and UPDATE to M06 master were denied. The first run exposed a test-schema omission: the fixture had not applied the approved B01 durable human-decision attribution migration, so the existing projection query lacked `revisado_por_usuario_id`. The runner now applies that existing migration after M06 table creation; no product query or schema definition was changed. Credential hashes are redacted from grant diagnostics.
- P04/M11, B03 HTTP/SQL integration, and the expanded P03/P06/P07 runner passed: 84 assertions, zero failures, exit code 0. The P01/P02/M06 isolated regression runner passed exit code 0, including the already-approved nine M06 negative provenance cases. Both MariaDB instances were disposable, socket-only, network-disabled and removed after execution.
- Product files in this candidate: authenticated scheduling authority/audit and persisted journey read projection; no new tables or columns. The only new operational migration is the owner-authorized Direction-only ACL seed; its rollback companion is retained separately. No Plesk, PREPROD, Portal3 or Lector changes, and no production migration/deployment were performed.

## 2026-12-07 — Prompt 08/10: coordinated M11 writer transfer and operational closure

- Added the explicit API cut gate for `POST /api/v2/attendance-policies`: when `CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1`, the route returns HTTP 410 `M11_WRITER_TRANSFERRED` before controller/database work. The existing GET remains available. The controller retains the same fail-closed fallback. API engine reads, M11 classification and batch responsibilities are unchanged.
- Synchronized `CHECADOR_V2_PROMPT08_COORDINATED_TRANSPORT_ADDENDUM_V1.0.md` byte-for-byte with Portal3. Portal3 keeps the sole SQL M11 version writer behind both cut and writer-enable flags, preserving authenticated actor, ACL, station scope, prospective effective date, same-station J1 parameter carry-forward, transaction, idempotency, audit and readback. No real policy or grant was changed. Isolated MariaDB 10.11.19 test: API HTTP M11 86 assertions / 0 failures, Portal3 SQL writer 11 / 0, and B01 partial-repair variants 7 / 0; actual version `10.11.19-MariaDB-ubu2204`, exit code 0, disposable instance removed.
- Expanded only synthetic fixtures: station-policy HTTP fixtures now include the canonical authorization-rule snapshot required to create prospective versions; the batch worker-565 case pins its synthetic 2026-12-04 station timezone/policy while preserving the original 08:29:06 and 14:55:37 punch timestamps; P01/P02 M06 fixtures use an isolated synthetic station and canonical sidecar/frontier evidence so the P10 device generation cannot contaminate their Level 2 scope. M06 batch runner on MariaDB 10.11.19: exit code 0; P10 worker 565, P01 early departure, P02 official mission, replay/revocation and raw-punch preservation assertions passed. No operational data changed.
- Portal3 focused regressions: P3-G administrative/FALTA authority 50/50, M11 policy write 21/21, audit history 11/11, M11 read 13/13, canonical M11 read 9/9, daily SQL projection 37/37, weekly projection 13/13, M06 SQL incidence 73/73, and M03 SQL schedule writer 29/29. Direction-only human FALTA remains on the existing authenticated B01 API/evaluator path; the shared B01 row is not repurposed as a competing Portal3 SQL decision writer. Historical unattributed rows remain NULL.
- Deployment prerequisites, sequencing, minimal M11 SQL privileges, existing 2026-12-07 migration/partial-B01 preflight and rollback safeguards are in the synchronized addendum. No schema or API contract migration was introduced for this cut. Architecture Freeze SHA-256 is unchanged. No Plesk/PREPROD/real-data operation, deploy, commit, or push was performed.
## 2026-12-07 — Diagnóstico estructurado del preflight del procesador
- **Actividad:** Hotfix de observabilidad para `JOURNEY_EXECUTION_BATCH_PREFLIGHT` y fallos del dry-run individual.
- **Cambio:** El CLI y el JSON de resultados del batch ahora registran trabajador/estación/fecha, etapa, clase de excepción, código de dominio y, para `mysqli_sql_exception`, SQLSTATE y errno MariaDB. Los bloqueos tipados conservan `preflight.reason` y `preflight.blockers`. No se emiten mensajes de excepción, consultas, credenciales ni secretos; los estados de salida, gates y ejecución funcional permanecen iguales.
- **Validación:** Procesador 29/29, CLI/environment 28/28 y paridad de seguridad batch 10/10 PASS; PHP lint y `git diff --check` PASS. El diagnóstico enmascara mensajes no reconocidos, conserva sólo códigos de dominio permitidos y expone SQLSTATE/errno para excepciones mysqli.
- **Límites:** Diagnóstico local; no se ejecutó ni modificó Plesk/PREPROD. Los cambios locales ajenos se preservan.
- **Archivos:** `scripts/JourneyBatchProcessor.php`, `scripts/journey_processor.php`, pruebas focalizadas y este changelog.

## 2026-12-10 — API-CIERRE-01: regularización documental, pruebas y AUD-A01

- **Pruebas existentes:** Se completaron los fixtures M06 con la procedencia M11 vigente y reglas sintéticas fijadas; la suite administrativa pasó 21/21 en MariaDB 10.11.19 aislada. El runner de Comodines instala el esquema de auditoría requerido dentro de su fixture sin red. El runner M11 aplica la migración de procedencia de incidencias y el clasificador fija la política y revisión sintéticas; migración/clasificador pasó 26/26.
- **AUD-A01:** Se preparó un verificador CLI de solo lectura que usa `PunchEventIntegrityService`, valida perfil/cuenta/esquema, lee en snapshot consistente de solo lectura, informa conteos agregados y referencias mínimas de hallazgos, y falla cerrado ante configuración o lectura incompleta. Suite MariaDB aislada: 13/13; ninguna consulta contra PREPROD.
- **Documentación:** Se incorporaron addenda B02/B03, captura/frontier, autonomía M06, borrador M11, resiliencia offline y preparación operativa de Interlomas. Sus etiquetas `CANDIDATE`, `DRAFT`, `NO-OP`, `no aprobado` y `no ejecutado` se conservan. No se promueve un candidato a contrato ni se implementa funcionalidad descrita por esos documentos.
- **Validación:** Comodines aislado PASS; administración 21/21; integridad 16/16; M11 migración/clasificador 26/26; AUD-A01 13/13; Gatekeeper M11 37/37 y API-01 20/20; autorización SEC-L03 43/43, contrato de autorización de scheduling 36/36 y scheduling 26/26; deadline/política M11 22/22. La suite POL01–POL15 ejecutada en la instancia desechable terminó 2/15 (13 fallos); queda reportada como fallo no resuelto y no se modificó código de producto para ocultarlo. PHP lint, `bash -n` y `git diff --check` PASS.
- **Límites:** Architecture Freeze conserva SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`. No se consultó ni modificó PREPROD, Plesk o datos reales; no se ejecutó el verificador institucional, no se hicieron migraciones, despliegues ni cambios en Portal3/Lector o código operativo.

## 2026-12-10 — API-CIERRE-03: corrección y revalidación POL01–POL15

- **POL fixture:** El test aplica la migración canónica de permisos sólo a su base sintética y agrega una denegación explícita para el usuario sintético POL02. POL02 valida 403 `FUNCTION_PERMISSION_DENIED`; POL12 alcanza el mapeo duplicado y valida 403 `WORKPLACE_SCOPE_DENIED`. Se agregó una regresión para confirmar 503 fail-closed cuando falta el almacén de permisos.
- **Autorización de zona horaria:** Una denegación de alcance ahora es terminal; sólo un rechazo funcional permite probar la siguiente política de autorización. Esto conserva el motivo de alcance ambiguo en POL12 y evita que una política alternativa oculte la decisión de fail-closed. Se eliminó la llamada redundante y obsoleta `ReflectionMethod::setAccessible()`.
- **Arnés CGI/POL14:** El parser rechaza respuestas incompletas, cabeceras inválidas, diagnósticos PHP en cabeceras y JSON inválido; el status 200 implícito sólo se acepta con cabeceras CGI válidas y JSON válido. CGI se ejecuta con `display_errors=Off`, `log_errors=On` y errores capturados aparte. POL14 verifica el cutover M06 503 y, mediante invocación directa del controlador sólo en el fixture sintético, la denegación ACL 403. Se comparó el snapshot del esquema y sus conteos antes y después de ambas solicitudes; no hubo cambios.
- **Pruebas:** POL01–POL15: 15/15; regresiones focalizadas adicionales (parser, dependencia ausente y M06): 13/13, MariaDB 10.11.19 aislada. API-01 20/20; API-02 20/20; SEC-L03 43/43; scheduling authorization 26/26; scheduling contract 36/36; Admin PIN 12/12; cutover M06 13/13; Comodines CLI y HTTP PASS; integridad HMAC 16/16; ingesta con sello 9/9; AUD-A01 13/13; runtime administrativo 21/21; F02/M06 PASS; F02/M11 HTTP 103 assertions, cero fallos. PHP 8.5.13 lint y suites CGI PASS; PHP 8.2, 8.3 y 8.4 no están instalados en este entorno. `bash -n` y `git diff --check` PASS.
- **Runner secundario antiguo:** `run_v2_m11_policy_http_tests.sh` falló dos expectativas de transferencia del escritor M11 y su subfixture B02 no crea `op_rh_v2_marcaciones_intentos_auditoria`. La suite mantenida `run_v2_f02_m11_http_1011.sh` pasó. No se modificó el runner secundario ni se usó para ocultar fallos.
- **Límites:** Architecture Freeze conserva SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`. No hubo acceso a PREPROD/Plesk, datos reales, migraciones institucionales, integración ni despliegue.
- **Archivos:** `modelo/v2/WorkplaceTimezoneReadV2Controller.php`, `tests/v2_operational_authorization_policy_tests.php` y este changelog.

## 2026-12-11 — CHECADOR-STABILITY-03B: diagnóstico de preflight

- `JourneyBatchProcessor::failureDiagnostic()` conserva el motivo explícito `BLOCKED` en el diagnóstico de preflight; los demás motivos siguen sujetos a la lista de códigos seguros. Los bloqueos específicos se preservan y los datos no reconocidos siguen sanitizados. No cambia la decisión de J1, el procesamiento, el reintento ni el código de salida.
- Contadores batch: `processed` cuenta resultados de la página actual, sin afirmar que se ejecutaron correctamente ni que sean trabajadores únicos. `blocked_in_cycle` acumula en el ciclo los estados `BLOCKED` y `RETRY_NEXT_CYCLE`; `ready_in_cycle` acumula `READY`. `retry_next_cycle` cuenta solo `RETRY_NEXT_CYCLE` en la página actual, por lo que está incluido en la contribución de esa página a bloqueados y no debe sumarse a ese acumulado. Los acumulados reinician al comenzar otro ciclo después de alcanzar el fin del cursor; el estado se conserva en el checkpoint de ejecución.
- Pruebas: batch 31/31; plan J1 26/26; principal SERVICE 28/28; entorno CLI 28/28; Comodines CLI aislado PASS, con denegación, salida 2, checkpoint y replay; PHP lint y diff check PASS. Sin cambios de J1, permisos, timer, datos institucionales ni migraciones.

## 2026-12-15 — CHECADOR-CONFIG-02B-CLOSEOUT: migraciones de reconciliación AUTH

- Se prepararon `2026_12_15_000001_reconcile_permission_grant_validity.sql` y `2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql` en el repositorio API, propietario de `op_rh_v2_permission_grants` y la tabla base de auditoría M11. Son reconciliaciones de la forma requerida y no afirman cómo se instalaron originalmente las columnas locales.
- Los DDL aceptan ausencia completa, no-op sobre forma exacta, y rechazan forma parcial/incompatible. Sólo añaden columnas nullable; no escriben grants, fechas, auditorías ni filas de política. La segunda reutiliza la propuesta JSON M11 de Portal3 y acepta únicamente el CHECK exacto `JSON_VALID(permission_change_json)`; rechaza expresiones más permisivas que permiten texto JSON inválido.
- Runner Portal3 `tests/run_checador_config02b_schema_reconciliation.sh`: matriz de ambas migraciones en MariaDB 10.11.19 y 11.8.8; ausencia/correcto/parcial/incompatible/repetición; hash de filas sintéticas previas y validación de JSON PASS. La secuencia estructural existente M11/TA/M06 también PASS. Sólo se escribieron bases de datos desechables; `bd_admongas` fue consultada en READ ONLY.
- Se preparó un script local de respaldo y verificación de restauración aislada. No se ejecutó, no se copió contenido de la base a contenedores y no se ejecutaron migraciones sobre una base real. Sin cambio en J1/J2, Lector, permisos o Architecture Freeze.
- Estado: preparado para aprobación separada de respaldo y de instalación local; activación institucional NO autorizada.

## 2026-12-16 — API-RELEASE-FIX01: fixtures AUTH y arnés HTTP M11

- AUTH-02C publica reglas nuevas usando `ACTIVE_TYPES`; `OFFICIAL_MISSION` queda reservado a las pruebas de compatibilidad histórica. AUTH-02D conserva sus fixtures activos y la prueba histórica dedicada sigue cubriendo lectura sin permitir altas nuevas.
- El entry point `tests/run_v2_m11_policy_http_tests.sh` delega al arnés aislado mantenido, que aplica la estructura canónica de auditoría al fixture, separa servidores writer/read-only/cut y habilita el cut sólo para el servidor de prueba que lo requiere. No cambia controles ni configuración operativa.
- Validación del candidato: AUTH-02C 47/47; AUTH-02D 63 PASS, 0 FAIL, 0 BLOCKED; HTTP M11 104 assertions, 0 failures en MariaDB 10.11.19 aislada. La repetición posterior del wrapper en este entorno fue bloqueada antes de las pruebas porque Podman no puede escribir su runroot de host; no es un fallo de aserciones. Bash syntax y `git diff --check` del fixture pasaron.
- CONFIG-02B: el runner oficial conserva su guard de esquema y se rehúsa a continuar si `DB_DATABASE` no es exactamente `bd_admongas`; no se eludió ni se consultó una base operativa. Las matrices sintéticas independientes de las dos reconciliaciones pasaron, pero queda pendiente cobertura contra un snapshot completo del esquema autorizado equivalente a la instalación objetivo.
- No se modificó código funcional del API, permisos, políticas ni esquema operativo. No hubo escrituras, migraciones, commits, push ni despliegue. Architecture Freeze conserva SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.

## 2026-12-16 — STABILITY-01B: diagnóstico seguro M06/M11 y LATENESS

- `JourneyBatchProcessor::failureDiagnostic()` usa una lista exacta de códigos del materializador de incidencias M06/M11 y de `AutomaticLatenessClassifier`; ya no admite códigos `INCIDENCE_*` desconocidos por prefijo. Añade `failure_class` (`ADMINISTRATIVE_REVIEW_REQUIRED`, `TECHNICAL_TRANSIENT`, `DETERMINISTIC_CONFLICT` o `UNCLASSIFIED`) y conserva etapa, cadena de excepciones y los códigos específicos permitidos. Los mensajes libres, SQL y secretos siguen fuera del JSON.
- La clasificación es únicamente diagnóstica: el estado de procesamiento, `RETRY_NEXT_CYCLE`, reintentos, checkpoint, código de salida, J1/J2 y persistencia no cambian. El bloqueo M11 por reglas inválidas sigue fail-closed.
- Propuesta pendiente, no implementada: dar a los bloqueos administrativos deterministas un resultado batch explícito `PENDING_ADMIN_REVIEW`, separado de los reintentos técnicos, y definir cómo afecta contadores, `complete` y exit code. Los contratos actuales admiten estados administrativos como `PENDING_REVIEW` en evaluaciones persistidas, pero el contrato del batch aún convierte las excepciones de ítem en `RETRY_NEXT_CYCLE`.
- Pruebas: procesador 36/36; PHP lint de servicio/pruebas y `git diff --check` PASS. Sin escrituras de base de datos, migraciones ni cambios operativos.
- Architecture Freeze sin cambios; SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.
- Archivos: `scripts/JourneyBatchProcessor.php`, `tests/v2_journey_batch_processor_tests.php` y este changelog.

## 2026-12-16 — STABILITY-01B.2: visibilidad segura de triggers M06

- El gate de esquema M06 conserva sus verificaciones de tablas y columnas, y valida los 21 triggers mediante `m06_required_trigger_count()`. La función SQL fija y sin parámetros consulta únicamente `INFORMATION_SCHEMA.TRIGGERS` y devuelve el conteo; cualquier trigger faltante, rutina no disponible o resultado incompleto mantiene el bloqueo fail-closed. El estado de esquemas históricos sin marcadores M06 permanece sin cambios.
- Migración aditiva preparada localmente para instalar la rutina `SQL SECURITY DEFINER` y conceder sólo `EXECUTE` a `checador_motor_preprod@localhost`; rollback acotado. La rutina debe ser creada por una cuenta administradora con visibilidad de los triggers. No se concedió `TRIGGER`, DML o DDL al motor y la migración no fue aplicada en PREPROD.
- Reproducción y regresiones aisladas: MariaDB 11.8.8 local con `skip_networking=1`, datadir/socket en `/tmp`, cuenta sintética restringida; 20/20 aserciones PASS. Incluye identidad efectiva de la cuenta de prueba, esquema completo y parcial, trigger/tabla/columna ausente, rutina ausente, esquema histórico, metadatos ocultos y denegación de creación/eliminación de triggers. No se obtuvo una imagen local MariaDB 10.11.19; su comportamiento se confirma en las notas oficiales desde 10.11.16 (MDEV-37474), pero el ensayo local no fue con esa versión exacta.
- Portal3 permanece sin cambios: sus servicios de responsabilidad M06 verifican tablas/columnas, no `INFORMATION_SCHEMA.TRIGGERS`; el diagnóstico general de auditoría enumera triggers y puede mostrar una lista incompleta bajo metadatos restringidos. No es un gate operativo de autorización y queda como observación de lectura, fuera del alcance.
- PHP lint, `bash -n` y `git diff --check` PASS. PREPROD no fue consultado; no hubo escrituras reales, despliegue ni cambios en J1/J2. Architecture Freeze conserva SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.
- Archivos: `modelo/v2/journey/AdministrativeEvaluationService.php`, migración y rollback M06 del probe, suite y runner aislados M06, y este changelog.

## 2026-12-16 — STABILITY-01C.1 — Competencia por salida tardía J1

- El preflight propagaba excepciones de jornadas vecinas antes de establecer si compartían evidencia. La ampliación B02 reincorporaba marcaciones intermedias ajenas y el plan descontaba incluso una candidata tardía compartida por varias jornadas abiertas.
- Modificados *JourneyLateExitEligibility.php*, *JourneyV11OperationalContext.php* y *JourneyV11EvaluationPlan.php* en *modelo/v2/journey/*. El plan conserva la evidencia ordinaria y la candidata excepcional individual, verifica los IDs disputados, mantiene el bloqueo ante un escaneo incompleto y busca otras jornadas abiertas anteriores al intervalo habitual cuando el objetivo se amplía. Una salida persistida se contrasta con evidencia recibida hasta esa salida. Se mantienen las cuatro horas, el alcance temporal de Level 2 y las protecciones del último J1 y el J1 consumido por J2.
- Creado *tests/v2_journey_late_competition_fixture.php* e incorporado desde *tests/v2_journey_batch_day_off_mariadb_tests.php*. En datos sintéticos se recuperan los planes del 01 y 03 de diciembre del trabajador 1 y del 01 de diciembre del 565. Siguen bloqueadas las dos jornadas con candidatas 61/72/75/108, el descanso y las tres jornadas que comparten 62. La fecha de 108 en la prueba es ficticia.
- Pruebas locales sin fallos finales. J1 en memoria 79/79, batch 2/2 y descanso/competencia 34/34 (14 nuevas, MariaDB 11.8.8 aislada), integración HTTP T11 con B02 104/104 (MariaDB 10.11.19 sin red), lint PHP y git diff --check. Se corrigió una aserción del fixture que leía la clave anterior a la proyección del dry-run.
- Sin migraciones ni cambios operativos. Architecture Freeze intacto. Pendientes de verificación tras una publicación autorizada los resultados reales, la procedencia de 108 y la resolución de las ambigüedades restantes. Sin despliegue ni escritura en PREPROD.

## 2026-12-23 — CHECADOR-API-POSTDEPLOY-01: validación funcional Journey/M06

- Revisión contra el commit desplegado `230a577ecdbb791d1d711100c5bbd33913cd5d58`. No se reprodujo un defecto en la lógica de Journey. Los conflictos de atribución permanecen bloqueados y aislados; el único `J1_WINDOW_NOT_OPEN` se conserva como espera normal, mientras que una espera combinada con otro impedimento mantiene el error batch.
- Corrección de pruebas solamente: la fixture V1.2 ya usa entrada sintética 08:07:31, pero la aserción conservaba números de la hora anterior. Se actualizó a 28,349 segundos trabajados, 451 segundos de diferencia factual y 07:52:29 de trabajo. Se añadieron negativas sintéticas para motivos NULL en VACATION y AUTHORIZED_LATENESS, incluido el caso con aplicación existente; rechazo exacto `INCIDENCE_POLICY_PROVENANCE_INVALID`.
- Validación: arnés HTTP/Journey 108/108 en MariaDB 10.11.19 aislada sin red; instalación limpia PRODUCTION_API_02 66 tablas en MariaDB 10.11.19 aislada; M06/histórico 12/12 negativos y descanso/competencia 34/34 en MariaDB 10.11.19 aislada; batch 46/46, plan J1 26/26, límites V1.2 29/29, contrato de catálogo biométrico 30/30 y checkpoint multiproceso PASS. Suites adicionales de batch/M06 en MariaDB 11.8.8 aislada PASS.
- No se modificaron lógica productiva, migraciones ni datos. No se ejecutaron acciones en Plesk, PREPROD o producción; no hubo push ni despliegue. Las 16 apariciones de `CHECADOR_V2_BIOMETRIC_ROSTER_READ` no prueban fallos: ese evento se emite al completar una lectura satisfactoria.
