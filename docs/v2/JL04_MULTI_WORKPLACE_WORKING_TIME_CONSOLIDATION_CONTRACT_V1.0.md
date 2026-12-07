# ADMON GAS — JL04
# Contrato de Consolidación de Tiempo Laboral entre Workplaces V1.0

**Status:** OWNER-APPROVED FOR SCOPED JL04 IMPLEMENTATION; legal interpretations remain pending
**Fecha de auditoría:** 2026-12-07
**Branch de preparación:** `feature/jl04-multi-workplace-working-time`
**Worktree:** `/tmp/checador-v2-api-jl04`
**Base:** `b076bf9fc7e1afb719c38d588904f3471dd2046a` (JL01 publicado)
**Architecture Freeze V1.0:** sin modificar; `IMPLEMENTATION_AUTHORIZED: NO`
**Alcance:** consolidación técnica y de reporte; no decide cumplimiento laboral ni nómina

## 1. Objetivo y límites

Definir un servicio puro y determinista que reciba snapshots de resultados persistidos y genere una vista por trabajador y periodo de reporte, con horas programadas, intervalos trabajados técnicamente completos, evidencia provisional o desconocida, descansos, incidencias, solapamientos, empleador verificable y desglose por Workplace/estación.

El servicio no consulta la base de datos ni invoca servicios operativos. No vuelve a parear marcaciones, no recalcula J1/J2, no modifica coberturas ni horarios, no adjudica conflictos y no determina horas extra pagaderas. Una agregación técnica no establece que la ley acumule horas de dos establecimientos, ni declara cumplimiento o incumplimiento legal.

Este borrador autoriza únicamente su preparación documental en la rama indicada. La aprobación del contrato y una autorización complementaria específica son gates distintos para cualquier código.

## 2. Auditoría focalizada de fuentes canónicas

La revisión fue estática sobre código y contratos en el commit base. No se consultaron bases de datos ni se accedió a datos reales.

| Dato | Fuente canónica identificada | Semántica y límite para JL04 |
|---|---|---|
| Trabajador | `op_rh_personal.id`; contrato P3-G §4.1. Los resultados J1/J2 y asignaciones usan `id_personal`. PunchEvent resuelve identidades externas antes de Journey. | Usar este ID como clave técnica común. No unir por nombre, `no_colaborador`, correo, usuario Portal3 ni referencia de biométrico. |
| Workplace/localidad | `op_rh_localidades.id`; contrato P3-G §4.2. | Es la clave canónica de centro/localidad para asignaciones y Journey. |
| Estación física | `tb_estaciones.id`; `WorkplacePhysicalStationResolver` valida el mapeo uno-a-uno vía `numlista` entre localidad y estación activa. PunchEvent conserva `id_estacion_resuelta`. | Conservar localidad y estación física como dimensiones distintas. Nunca asumir que sus IDs numéricos coinciden. Mapeo inexistente o ambiguo produce `PLACE_UNRESOLVED`. |
| Horario habitual/temporal | `op_rh_v2_turnos_asignaciones`, plantillas, membership versionada y `ScheduleResolutionService`; M03/M04 Addendum V1.0 §3. | Asignación/plantilla describe programación efectiva. No sumar sus segundos además de la jornada materializada. Día libre debe ser explícito; ausencia de fila no es día libre. |
| Jornada programada | `op_rh_v2_jornadas_programadas`, materializada por `ScheduledShiftMaterializationService`; incluye `id_personal`, localidad `id_estacion`, fecha laboral local, UTC de inicio/fin, zona horaria, tipo y segmentos. | Una fila materializada es el origen de programación para esa jornada. Conservar timezone y fecha laboral de origen; no reconstituirlos con la timezone actual. |
| J1 / pareo persistido | `op_rh_v2_pareos_jornada` y `op_rh_v2_pareos_segmentos`; J1 Pairing Contract V1.1 §“Cierre y competencia ratificados” y modelo físico §5.2. Revisiones append-only por `id_jornada_programada`; status incluye exacto, parcial, sin marcaciones, ambiguo, mismatch y pendiente de sincronización. | Consumir una sola revisión efectiva por jornada; conservar IDs de revisión/segmento y eventos fuente. Los eventos físicos tienen asignación exclusiva; competencia se reporta como conflicto, no se resuelve de nuevo. |
| J2 / cálculo persistido | `op_rh_v2_calculos_jornada` y `op_rh_v2_calculos_segmentos`; Journey Calculation Contract V1.0 §§6–8. P2 referencia un J1 concreto y persiste segundos por segmento. `segundos_trabajados` puede ser `NULL`; datos parciales no inventan intervalos. | Fuente de segundos técnicos trabajados/programados. Una revisión histórica por la revisión efectiva; no sumar revisiones. `NULL`, fila ausente o fuente incompleta no equivale a cero. |
| Resultado visible persistido | `PersistedJourneyReadV2Controller`; exige un `workplace_id`, scope autorizado, rango y paginación, y devuelve el J2 más reciente por jornada dentro de esa localidad. Calcula cobertura contra jornadas programadas, no a partir de ausencia de resultados. | Es la lectura por localidad, no una API de consolidación entre localidades. La capa JL04 propuesta recibe snapshots completos ya autorizados; no amplía alcance ACL. |
| Evaluación/resultado administrativo | Evaluación M06 vinculada a `id_calculo_jornada`, con revisión humana, estado y aplicaciones de incidencias. | Mantener una referencia separada. La decisión humana o incidencia no reescribe los segundos J2 ni confirma por sí sola el tiempo trabajado. |
| Cobertura Comodines/M03 | El código de API modela `op_rh_v2_worker_workplace_coverage_versions` con UUID/revisión, origen, destino, vigencia y estatus; el resolver distingue cobertura `AUTHORIZED`. El addendum de cobertura en el repo está marcado **DRAFT** y documenta que no debe presumirse una tabla disponible. | Una cobertura autorizada aporta procedencia/alcance de horario; no prueba presencia ni horas trabajadas. No tratar una propuesta, autorización de usuario o assignment temporal como J1/J2. En JL04 sólo se adjunta como contexto cuando el registro y su estado estén verificados. |
| Palo Solo / Autolavado | `ShiftSchedulingAuthorizationService`: constantes localidad 2 (Palo Solo) y 9 (Autolavado); para Encargado, la extensión exige exactamente alcance de estación Palo Solo y departamento Autolavado explícito a nivel usuario. No hereda ese alcance desde el puesto. | Es una excepción de autorización de lectura/programación, no evidencia de lugar efectivo de trabajo, cobertura aprobada, relación laboral ni identidad patronal. Debe probarse que el identificador geográfico no se use para atribuir horas. |
| Empleador | No se encontró `employer_id`/`id_empresa`/`id_empleador` en las interfaces J1/J2, asignación o lectura persistida revisadas. | La identidad legal del empleador no queda acreditada por worker, Workplace, usuario/puesto ni marca ADMON GAS. Sin fuente maestra verificable, `employer_identity=UNKNOWN`; no emitir subtotal legal por empleador ni afirmación de acumulación patronal. |

### 2.1 Estado de módulos y artefactos relacionados

- La secuencia operativa V2.7 continúa siendo el milestone activo en Current Status; JL01 está registrado como línea independiente. Este status no registra aún JL04.
- El Architecture Freeze permanece globalmente `IMPLEMENTATION_AUTHORIZED: NO`. La autorización JL01 es específica a cuatro artefactos y no se transfiere a JL04.
- No se identificaron contratos/servicios JL02 o JL03 en `docs/` del repositorio a la fecha de auditoría. Sus interfaces quedan desconocidas, no asumidas.
- JL06 vive en Antigravity y no se inspeccionó desde este repo. No se establece dependencia ni contrato compartido con JL06.
- `CHECADOR_V2_M03_AGGREGATED_SHIFT_ASSIGNMENT_SNAPSHOT_READ_ADDENDUM_DRAFT_V1.0.md` es un borrador distinto para lectura de asignaciones agregadas; no es fuente aprobada de resultados J1/J2 y no se usa como contrato de entrada JL04.

## 3. Contrato técnico propuesto

### 3.1 Servicio y pureza

Nombre propuesto: `modelo\\v2\\labor\\LaborWorkplaceConsolidationService`, compatible con el namespace JL01. Archivo propuesto: `modelo/v2/labor/LaborWorkplaceConsolidationService.php`.

El servicio acepta arrays/DTOs normalizados y explícitos. No usa mysqli/PDO, reloj, filesystem, red, variables de entorno, servicios globales ni tablas. Duraciones, offsets y límites son segundos enteros. Fechas locales, timestamps UTC e IANA timezone permanecen campos separados.

Operación propuesta: `consolidate(array $period, array $journeys, array $policies = []): array`. Igual entrada canónica y mismo orden normalizado producen byte-equivalente contenido y el mismo SHA-256 de entrada/reglas. El servicio no guarda el resultado.

### 3.2 Entradas de snapshot

Cada jornada de entrada debe traer al menos:

- Worker ID canónico; locality ID canónico; physical station ID y estado del mapeo.
- ID de jornada programada; fecha laboral local; timezone snapshot; intervalos UTC programados; `seconds_scheduled` como entero o `NULL`; tipo de jornada y segmentos/rest explícitos.
- ID/revisión J1 efectiva y estado de pareo/completitud; segmentos con IDs, IDs de marcaciones de entrada/salida y timestamps persistidos si fueron incluidos por la lectura autorizada.
- ID/revisión J2 efectiva, vínculo al J1 y a la jornada, estado de cálculo y segundos programados/trabajados por segmento. Valores `NULL` se conservan como desconocidos.
- Referencia separada a la evaluación M06 vigente para ese J2, revisión humana/estado e incidencias con `effect_current`; no modificar horas por estas referencias.
- Referencia opcional a cobertura M03 (UUID, revisión, home/destination, vigencia, estatus y membership version) sólo cuando su fuente/aprobación esté verificada.
- `employer_id` y referencia de fuente/validez sólo si existe una fuente maestra autorizada y verificable. De otro modo `null` + razón `EMPLOYER_IDENTITY_UNVERIFIED`.

Los snapshots deben provenir de lectores/autorizaciones existentes y representar filas persistidas. El componente no consume marcaciones raw para volver a formar jornadas. Un adaptador de lectura entre múltiples Workplaces es una actividad futura separada, con autorización y paginación/completitud verificadas.

### 3.3 Selección de resultados y clases de evidencia

- Por cada `scheduled_shift_id`, se consume una sola revisión efectiva de J2 y el J1 exacto al que referencia. Revisiones históricas/supersedidas permanecen para auditoría y jamás se suman.
- La normalización rechaza o marca duplicidad si se reciben dos supuestas revisiones efectivas para la misma jornada. No elige una basándose en orden de llegada del array.
- `EVIDENCE_COMPLETE` es una etiqueta técnica propuesta: J1 no ambiguo y completo; la completitud de fuente requerida está verificada; J2 es calculado y todos los intervalos computables tienen segundos. No equivale a aceptación humana, autorización laboral, pago o cumplimiento legal.
- `PROVISIONAL` conserva únicamente las duraciones que estén presentes y enlazadas en el resultado persistido parcial. Una duración ausente permanece `null`; no se rellena con cero, inicio/fin programado ni estimación.
- `UNKNOWN` representa fuente ausente, incompleta, conflicto, mapeo ambiguo o falta de identidad. Cero se usa sólo para un valor explícito persistido que semánticamente sea cero (por ejemplo, descanso `DAY_OFF_RECORDED`), nunca por ausencia de evidencia.
- `human_review_status` e incidencias se muestran como referencias separadas. Una revisión `PENDING_REVIEW`, vacaciones, falta u otra incidencia no se convierte en segundos trabajados ni en cero horas por regla implícita.

### 3.4 Unicidad, versiones y solapamientos

- Clave de jornada: `scheduled_shift_id`; clave de cálculo: `calculation_revision_id`; clave de segmento: `calculation_segment_id`; evidencia original: IDs de evento que ya están referenciados por el J1 persistido.
- Misma revisión J2 o segmento repetido por lectura/paginación se deduplica por ID estable y fingerprint exacto. Si el mismo ID llega con contenido distinto, el agregado falla con `SOURCE_ID_CONFLICT`.
- Una marcación usada por más de una jornada efectiva, o un evento/segmento repetido con atribuciones distintas, produce `EVENT_OWNERSHIP_CONFLICT`; no se vuelve a asignar ni se escoge estación.
- Dos intervalos distintos que se traslapan se conservan ambos en el desglose por estación, se informa `overlap_seconds` y se marca `OVERLAP_REQUIRES_REVIEW`. El agregado puede exponer la unión geométrica de intervalos como métrica descriptiva (`unique_elapsed_union_seconds`), separada de la suma de registros; la unión no adjudica el empleador, el Workplace real ni un total laboral legal.
- Cuando faltan extremos UTC persistidos para comprobar solapamiento, la suma multiestación queda `CONSOLIDATION_INDETERMINATE`, aunque existan duraciones individuales.
- La huella usa IDs y revisiones efectivas, datos normalizados, política/versiones aplicables y orden canónico. No se reescriben resultados históricos si una revisión posterior aparece.

### 3.5 Forma de salida

La respuesta propuesta contiene:

- `worker_id`, `employer_identity` (`VERIFIED`/`UNKNOWN`) y fuente de identidad.
- Periodo técnico local explícito y `period_basis`; no se le llama semana legal si no hay regla aprobada.
- `scheduled_seconds_by_workplace`, `scheduled_seconds_known`, y referencias de jornadas programadas.
- `technically_complete_worked_seconds_by_workplace`, `provisional_worked_seconds_by_workplace`, `unknown_work_seconds_by_workplace`; cada total puede ser `null` si la fuente no ofrece una duración computable.
- Unión descriptiva de intervalos y solapamientos, IDs y revisiones de origen; estatus general `COMPLETE`, `PROVISIONAL`, `UNKNOWN` o `REVIEW_REQUIRED`.
- Descansos explícitos, jornadas incompletas, estados J1/J2, evaluaciones/incidencias M06 efectivas y cobertura M03 como procedencia, no como horas.
- Política JL01/version/fingerprint si se suministra; `legal_week_evaluation: PENDING_COUNSEL` mientras subsistan las preguntas de la sección 4.

No se entrega `overtime_payable_seconds`, nómina, `COMPLIANT`, `NON_COMPLIANT` ni semáforo legal.

### 3.6 Periodo y reglas JL01

El periodo técnico se recibe explícitamente, con fecha inicial/final y timezone/reporting basis. No se asume que lunes-domingo, Workplace, jornada laboral local ni semana ISO sean el ancla jurídica. Si no hay ancla empresarial aprobada, la salida es reporte técnico con `legal_week_evaluation=PENDING_COUNSEL`.

Integración futura con JL01 será unidireccional: el caller puede pasar el snapshot de reglas de `LaborWorkingTimePolicyService::policyForDate()` y conservar `policy_version`/fingerprint. JL04 no modifica JL01 ni llama a `evaluateWeeklyOrdinarySeconds()` para declarar límites consolidados entre Workplace hasta que la asesoría laboral resuelva expresamente la acumulación patronal y la atribución semanal. Semanas que cruzan vigencia continúan pendientes según JL01.

## 4. Decisiones pendientes

### Laborales / RH

1. Si la agregación de horas entre centros aplica a los mismos límites para el empleador jurídico; qué entidades patronales y qué relación laboral la determinan.
2. Fuente verificable del empleador y su historia efectiva para cada trabajador/localidad.
3. Semana legal/ancla, atribución de nocturnas y jornadas que cruzan medianoche o semana.
4. Definición empresarial aprobada de “confirmada” frente a completitud técnica J1/J2, cierre Level 2 y revisión humana M06.
5. Tratamiento empresarial de solapamientos, doble registro y horario simultáneo entre localidades; el servicio sólo marca conflictos.
6. Fuente aprobada de descansos, permisos e incidencias para reporte; su efecto laboral no se infiere.
7. Estado documental y fuente operativa autorizada de coberturas M03/Comodines; el borrador de cobertura no se trata como autorización vigente.

### Técnicas / de gobierno

1. Confirmar snapshot DTO de entrada y qué lector autorizado garantizará completitud multiworkplace; el lector actual de Journeys filtra por un Workplace.
2. Confirmar si “total semanal” significa suma de registros o unión de intervalos. Este borrador propone exponer ambos separadamente y no adjudicar conflictos.
3. Confirmar cómo participarían JL02/JL03 cuando se definan sus contratos y si JL06 necesita sólo un export read-only. Ninguna integración se infiere.
4. Owner aprueba este contrato V1.0 y el addendum de autorización antes de implementar archivos fuente.

## 5. Matriz de pruebas propuesta

| Caso | Preparación | Resultado esperado |
|---|---|---|
| Un trabajador/una localidad | Una jornada efectiva, J1 exacto/J2 completo | Totales técnicos por fuente y por localidad; IDs conservados. |
| Comodín en varias estaciones | Mismo `op_rh_personal.id`, dos localities, cobertura aprobada efectiva | Separar Workplace y atribución física; cobertura sólo como procedencia. |
| Cambio de localidad en una semana técnica | Revisiones distintas en días distintos | Mantener cada localidad/timezone/work_date; no reatribuir jornada histórica. |
| Mapeo localidad/estación duplicado o ausente | Resolver inválido | `PLACE_UNRESOLVED`; no mezclar estaciones ni imputar localidad. |
| Palo Solo / Autolavado | Alcance user-level explícito y alcance heredado no autorizado | La ACL no crea hecho de trabajo ni cobertura; localidad/horas quedan según resultado persistido. |
| Identidad empleador verificada | Identificador/source válido por fechas | Grupo técnico separado por employer ID, sin convertirlo en regla legal aprobada. |
| Identidad empleador ausente/ambigua | Sin source verificable | `UNKNOWN`; no afirmar mismo empleador ni evaluar acumulación legal. |
| Doble lectura del mismo J2/segmento | Mismos IDs y fingerprint | Una sola contribución; salida idempotente. |
| Revisión histórica más revisión actual | Dos J1/J2 revisions para mismo shift, una efectiva | Sólo efectiva entra en agregado; historia queda referenciada, no sumada. |
| Duplicidad de evento entre journeys | Mismo punch ID en dos revisiones efectivas | `EVENT_OWNERSHIP_CONFLICT`; sin doble conteo ni arbitraje. |
| Solapamiento entre estaciones | Intervalos UTC distintos, parcialmente coincidentes | Desgloses preservados, overlap/unión reportados y status `REVIEW_REQUIRED`. |
| Intervalos sin UTC | Sólo segundos persisted sin extremos | Mantener horas fuente por estación; total único `null`/indeterminado. |
| J1/J2 incompleto | Entrada o salida faltante, `PARTIAL_DATA` | Segundos faltantes permanecen `null`; no se completan con horario. |
| Provisional y Level 2 pendiente | J1/J2 persistidos no finales | Buckets provisionales separados; no se reportan como cero ni confirmados. |
| Jornada sin resultado | Schedule existe, J1/J2 faltan | Estado desconocido/faltante; jamás cero horas trabajadas. |
| Descanso | `DAY_OFF_RECORDED` explícito versus ninguna fila | Sólo el explícito produce cero programado; ausencia = desconocido. |
| Jornada nocturna local | J2 intervalos UTC cruzan medianoche | Segundos exactos y `fecha_jornada_local` snapshot; asignación legal día/semana pendiente. |
| Incidencias M06 | Eval vigente y otra histórica/supersedida | Sólo referencia/estado efectivo; no altera horas trabajadas. |
| Semana cruza 1 enero | Registros con reglas JL01 de dos años | Periodo técnico visible; evaluación legal `PENDING_COUNSEL`. |
| Orden de entrada distinto | Permutaciones equivalentes | Salida y fingerprint deterministas. |

## 6. Archivos propuestos después de aprobación

Para implementación futura limitada a JL04:

1. `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_CONSOLIDATION_CONTRACT_V1.0.md`
2. `modelo/v2/labor/LaborWorkplaceConsolidationService.php`
3. `tests/v2_labor_workplace_consolidation_tests.php`
4. `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_AUTHORIZATION_ADDENDUM_V1.0.md`

No se autoriza por este borrador modificar J1/J2, M03/M04/M06/M11, procesador, Portal3, Lector, Asistencia semanal, JL01, JL02/JL03/JL06, Freeze, contratos compartidos, esquema, migraciones, DB real, endpoints, adaptadores de lectura o deploy. La actualización de ledger/status/roadmap/changelog sólo se hará bajo el procedimiento documental una vez aprobados los gates.

## 7. Dependencias y gates requeridos

- **JL01:** dependencia opcional y read-only al snapshot/version de reglas; no change a su código ni conclusión patronal mientras esté pendiente.
- **JL02/JL03:** no publicados en el repositorio auditado; interface/alcance desconocido, no dependencia del prototipo.
- **JL06:** proyecto externo Antigravity; no se consume ni modifica hasta que exista contrato read-only autorizado.
- **J1/J2/M03/M06/M11:** únicamente fuentes persistidas por contratos existentes; no cambiar/invocar procesadores ni motores.
- **Gobierno:** aprobar contrato; aprobar addendum companion con alcance de cuatro archivos; registrar actividad JL04 por procedimiento canónico, reconciliar hashes de ledger/status/roadmap sin alterar Freeze; mantener explícita la prohibición de integración automática.
- **Integración futura:** requiere contrato/API de lectura multiworkplace, autorización por estación/localidad y alcance de usuario, decisión patronal/legal y aprobación separada. Esta fase no diseña ni crea ese adaptador.
