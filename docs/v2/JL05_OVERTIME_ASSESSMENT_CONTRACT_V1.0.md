# ADMON GAS — JL05
# Contrato técnico de evaluación de excedentes y tiempo extraordinario V1.0

**Estado:** APROBADO PARA IMPLEMENTACIÓN AISLADA bajo la autorización complementaria registrada en Entry 087
**Fecha:** 2026-12-07
**Rama/worktree propuestos:** `feature/jl05-overtime-assessment` / `/tmp/checador-v2-api-jl05`
**Base:** `5cef807fa1f00f45c2e5466ad27202ab0a8fcc3c`
**Architecture Freeze V1.0:** intacto; SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`; `IMPLEMENTATION_AUTHORIZED: NO` fuera de autorizaciones complementarias expresas.

## 1. Objetivo y alcance

Definir un componente aislado que compare evidencia persistida de jornada contra referencias explícitas de programación, contrato individual (cuando exista fuente aprobada) y política JL01 versionada. El resultado identifica diferencias técnicas y elementos que requieren revisión; no determina si una diferencia constituye jurídicamente tiempo extraordinario pagadero, no calcula nómina y no declara cumplimiento.

El componente implementado `LaborOvertimeAssessmentService` es puro, determinista, sin persistencia ni acceso a base de datos. Recibe snapshots explícitos y emite resultados trazables por trabajador, jornada, periodo técnico y fuente. No vuelve a parear marcaciones, no recalcula J2, no consolida estaciones por segunda vez y no modifica JL01 o JL04.

Esta V1.0 es un contrato aprobado para la implementación aislada indicada por su autorización complementaria. La aprobación no resuelve ninguna interpretación legal pendiente ni permite integración operativa.

## 2. Auditoría focalizada y fuentes reutilizables

Auditoría estática de código y contratos en el commit base; no se consultaron bases de datos ni datos reales.

| Fuente existente | Capacidad comprobada | Límite para JL05 |
|---|---|---|
| JL01 `LaborWorkingTimePolicyService` y contrato JL01 V1.0 | Snapshots normativos versionados por fecha; jornada ordinaria semanal gradual, máximos ordinarios diarios diurno/nocturno/mixto y umbrales normativos de tiempo extraordinario; comparaciones candidatas en segundos; resultados provisionales; evaluación pagadera deshabilitada. | No obtiene contrato individual. Semanas que cruzan vigencia y atribución multiestablecimiento siguen pendientes. JL05 consumirá snapshots explícitos, sin llamar a JL01 ni cambiar sus resultados históricos. |
| J2 `JourneyCalculationService` y `CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.0.md` §§6–8 | Persiste segundos programados y trabajados por jornada/segmento, estado de cálculo, delta entrada/salida, segundos candidatos fuera de horario y excedente neto de tiempo trabajado sobre lo programado. Los candidatos describen resultados técnicos; J2 no autoriza ni calcula pago. | Es la fuente de cálculo técnico existente. JL05 no recalcula ni suma `outside_schedule_candidate_seconds` y `overtime_candidate_seconds` como si fueran categorías disjuntas. Consume revisión efectiva y referencias persistidas explícitas. |
| JL04 `LaborWorkplaceConsolidationService` y contrato JL04 V1.0 | Conserva trabajador canónico, desglose por estación/localidad, segundos completos/provisionales/desconocidos, procedencia, duplicidades, solapamientos e identidad patronal sólo si se verifica. | JL04 no decide extraordinario o pagadero. El snapshot que JL05 reciba debe conservar trazas a JL04 y a los J2 efectivos. Fuentes incompletas o conflictos impiden presentar un total como completo. |
| M06 `AdministrativeEvaluationService`, contrato de incidencias y addenda B03/M06 | Revisiones administrativas append-only, referencia a J2, estados y procedencia; incidencias rechazadas/revocadas/supersedidas no son decisión vigente. Ajustes de falta de marcación no fabrican una marca física ni segundos trabajados. | No se encontró un contrato/modelo canónico de autorización de tiempo extraordinario. Una aprobación de incidencia o ajuste no se reinterpretará como autorización de horas extra. |
| M11 política de asistencia | Tolerancia de retardo, plazo de incidencia y umbral opcional de posible ausencia. | No configura horas extraordinarias ni modifica segundos J2; no usar tolerancias M11 para crear/eliminar tiempo. |
| JL02 | No implementado en el repositorio auditado. | No existe interfaz de contrato individual aprobada. No inventar clase, campos persistidos, endpoint ni semántica. Mientras no haya fuente aprobada, jornada contractual individual = `UNKNOWN / CONTRACT_SOURCE_UNAVAILABLE`. |

### 2.1 Semántica ya disponible en J2

J2 conserva el delta firmado entre primera entrada y horario y entre horario y última salida; `outside_schedule_candidate_seconds` refleja tiempo candidato antes/después del horario; `overtime_candidate_seconds` refleja el excedente neto entre segundos trabajados y programados. Una llegada anticipada puede compensar una salida anticipada en el neto sin borrar los deltas factuales. Estas proyecciones se reportan separadas, con su revisión J2 de origen; no se convierten en autorización ni conclusión laboral.

Los resultados J1/J2 son revisables e históricos. La selección de una revisión efectiva corresponde al snapshot persistido que entrega el caller. JL05 rechazará/aislará versiones efectivas duplicadas o inconsistentes, conservará referencias históricas como procedencia y nunca sumará revisiones pasadas.

## 3. Principios de interpretación

1. **Evidencia antes que autorización:** si J2/LJ04 respaldan tiempo efectivamente trabajado, la ausencia de autorización previa no elimina ni reduce esos segundos. El dato permanece separado de cualquier decisión administrativa.
2. **Autorización no es pago:** una decisión administrativa puede documentarse como un dato independiente, si existe un snapshot de fuente aprobado; por sí sola no implica que el tiempo sea jurídicamente pagadero.
3. **Fuera de horario no equivale a extraordinario:** se distinguen deltas de entrada/salida, tiempo fuera del horario y excedente neto trabajado sobre programación.
4. **Contrato inferior al máximo:** si existe una referencia contractual individual verificada, se compara aparte del máximo legal. No se presume que cada persona tenga jornada máxima legal. Sin fuente contractual aprobada, el comparativo es desconocido, no igual al máximo.
5. **No sumar comparativos:** los excedentes contra programación, contrato, tope ordinario diario/semanal y límites extraordinarios son lentes potencialmente superpuestos. No se suman entre sí ni se publican como un único total.
6. **Desconocido no es cero:** datos ausentes, nulos, incompletos, solapados o de procedencia no verificable quedan `UNKNOWN` o `PARTIAL`; sólo un cero explícito, completo y semánticamente válido se representa como cero.
7. **La evidencia no se reescribe:** marcaciones y resultados originales/revisiones permanecen inalterados y trazables.
8. **Sin conclusión jurídica o de nómina:** `candidate`, `excess`, `review` y `authorization` son estados técnicos descriptivos; no producen `payable_seconds`, salarios, cumplimiento/incumplimiento ni instrucción de pago.

## 4. Contrato del servicio propuesto

Nombre: `LaborOvertimeAssessmentService`
Archivo: `modelo/v2/labor/LaborOvertimeAssessmentService.php`
Pruebas: `tests/v2_labor_overtime_assessment_tests.php`.

Operación implementada: `assess(array $periodSnapshot, array $workerSnapshots, array $policySnapshots): array`. Es una interfaz local JL05; no es una interfaz de JL02/M06 ni autoriza un adapter. Las entradas son datos inmutables ya seleccionados por una fuente llamadora. El servicio no requiere otros módulos, base de datos, reloj, red, filesystem, variables de entorno ni servicios globales.

Todas las duraciones, límites, deltas y offsets se expresan en segundos enteros (`int`). Los valores UTC, fecha local de jornada, timezone, versión de regla y vigencia se conservan como referencias distintas. Invalidar entrada no entera o inconsistente es preferible a coerción silenciosa.

### 4.1 Snapshot de jornada

El contrato lógico requiere, cuando estén disponibles:

- Identidad canónica del trabajador; IDs de jornada programada, localidad/estación; fecha local, timezone y periodos UTC de programación.
- Segundos programados y segmentos por jornada, con origen y versión de programación.
- Resultado JL04 trazable (ID/fingerprint de consolidación, bucket completo/provisional/desconocido, localidad/estación y referencias J2/J1 originales) si la evaluación es entre estaciones.
- Resultado J2 persistido efectivo: ID/revisión, vínculo a J1/jornada, estado, segundos trabajados/programados por segmento, deltas de entrada/salida, `outside_schedule_candidate_seconds`, `overtime_candidate_seconds` cuando existan, eventos fuente referenciados y fingerprint.
- Estado de integridad: `COMPLETE`, `PROVISIONAL`, `UNKNOWN` o `REVIEW_REQUIRED`, según evidencia de origen; no inferido por ausencia.
- Referencias M06 vigentes e históricas separadas, con actor/estado/fecha sólo si forman parte de un snapshot permitido. No contienen salario.
- Snapshot contractual opcional sólo después de que un contrato/API aprobado lo defina. En V1.0 no se afirma formato ni dependencia JL02; si falta, el componente marca `CONTRACT_SOURCE_UNAVAILABLE`.
- Snapshot de regla JL01 por fecha, versión y fingerprint, si se provee. Ninguna regla ausente se reconstruye ni se adivina.

El servicio no acepta o necesita marcaciones raw para emparejarlas otra vez. Puede mantener sus identificadores como procedencia cuando vengan en resultados persistidos autorizados.

### 4.2 Resultados separados

Por trabajador/jornada/periodo técnico el resultado expone campos separados, cada uno en segundos enteros o `null` con razón:

- `scheduled_seconds`: programación ordinaria conocida, con fuente.
- `contractual_seconds`: jornada individual conocida en el alcance del periodo, o `null` y razón de fuente ausente/ambigua.
- `worked_seconds_complete`, `worked_seconds_provisional`, `worked_seconds_unknown`; no se mezcla provisional con completo ni desconocido con cero.
- `entry_early_seconds`, `exit_late_seconds`, `outside_schedule_candidate_seconds` y `net_over_schedule_candidate_seconds`, si J2 los aporta. No son aditivos ni concluyen extraordinario.
- `excess_vs_schedule_seconds`: comparación matemática contra programación, sólo si ambos valores son completos y comparables.
- `excess_vs_contract_seconds`: sólo con snapshot individual verificado y periodo/base compatibles; en otro caso `null`.
- `ordinary_daily_limit_candidate_seconds`, `excess_vs_contract_daily_seconds` y `daily_combined_limit_candidate_seconds`: comparaciones agrupadas una sola vez por trabajador y fecha local, no por cada turno individual. Sólo proceden si evidencia, categoría y ventana de regla son suficientes; noche cruzando medianoche queda pendiente.
- `ordinary_weekly_limit_candidate_seconds`, `excess_vs_contractual_weekly_seconds` y comparaciones de umbral extraordinario: proyecciones independientes para una ventana técnica de siete días expresamente marcada. La política JL01 debe cubrir toda la ventana. Estas no son una semana legal adjudicada ni un cálculo de pago.
- La etiqueta `candidate` no adjudica jornada ni obligación. Las comparaciones por programación, contrato, límite ordinario o umbral extraordinario no se suman.
- `administrative_authorization`: `NOT_PROVIDED`, `UNKNOWN`, `PENDING`, `APPROVED`, `REJECTED`, `REVOKED` u otro estado únicamente si lo define una fuente específica aprobada; autorización es metadato separado.
- `review_status`: integridad/procedencia, conflictos y razones reproducibles.
- `legal_classification`: `PENDING_COUNSEL`; `payable_seconds` y valores salariales no forman parte del esquema.

Una semana que cruza año, regla o periodo de vigencia no se parte ni atribuye automáticamente. Devuelve revisión pendiente con los snapshots/reglas que se recibieron y la razón de que falta una regla aprobada de atribución. No se proyectará un total legal semanal cuando la base temporal/patronal aún no esté resuelta.

### 4.3 Idempotencia y no duplicidad

- La identidad de resultado incluye trabajador, periodo técnico, jornada/segmento, revisión efectiva J1/J2, fingerprint JL04 y fingerprints JL01/snapshots de contrato/administración efectivamente provistos.
- Repetir exactamente los mismos snapshots normalizados en cualquier orden produce el mismo resultado y fingerprint.
- Duplicados idénticos por ID estable se contabilizan una vez. Mismo ID con contenido diferente, revisiones efectivas múltiples, vínculos J1/J2 incompatibles o un mismo evento atribuido a dos jornadas producen conflicto/revisión; nunca se elige una fila por orden de llegada.
- El resultado conserva la procedencia del dato y el motivo de cada `null`, `UNKNOWN` o comparación pendiente.

### 4.4 Normalización de entrada JL05 V1.0

La operación se concreta como `assess($periodSnapshot, $workerSnapshots, $policySnapshots)`. Es una proyección de entrada propia de JL05; no define ni presume un API, tabla o interfaz de JL02, M06, JL01 o JL04.

- `periodSnapshot`: `period_start_local`, `period_end_local_exclusive`, `timezone_id`, `period_basis` y opcional `weekly_comparison_window=true`. Esta bandera sólo pide una comparación matemática contra el periodo técnico exacto de siete días; no declara que sea la semana legal.
- `policySnapshots`: lista de snapshots JL01 con vigencia inclusiva (`effective_from_local_date`, `effective_through_local_date`), `effective_date`, `policy_version`, `rule_fingerprint_sha256`, `daily_max_seconds`, `ordinary_weekly_max_seconds`, `article66_extraordinary_weekly_max_seconds`, `article66_max_extraordinary_daily_seconds`, `article68_additional_extraordinary_weekly_max_seconds` y `ordinary_plus_extraordinary_daily_max_seconds`. Para la comparación semanal, un único fingerprint debe cubrir todo el periodo; una regla no disponible o un cruce de vigencia deja el comparativo pendiente.
- `workerSnapshots`: lista de snapshots con `worker_id`, `source_completeness_state` (`COMPLETE`, `INCOMPLETE` o `UNKNOWN`), `journeys`, opcional `jl04_snapshot`, `individual_contract_snapshot` y `administrative_decision_snapshot`. IDs del trabajador han de coincidir en el padre y las jornadas.
- Cada jornada identifica `scheduled_shift_id`, `work_date_local`, opcionales `workplace_id` y `physical_station_id`, `scheduled_seconds`, `evidence_state`, `j1_revisions`, `j2_revisions`, `shift_category`, banderas contextuales `rest_day`/`statutory_holiday`, referencias administrativas, `work_segments` y `source_trace`. J1/J2 revision arrays llevan `id`, `revision_no`, booleano `is_effective`, `status` y fingerprint cuando exista. El único J2 efectivo suministra `worked_seconds`, `outside_schedule_candidate_seconds` y `overtime_candidate_seconds`; el servicio selecciona esa revisión, conserva referencias históricas y no recalcula sus campos. Más de una revisión efectiva falla cerrado.
- Cada work segment sólo se usa para procedencia, identificación de eventos y detección de solapamiento: `segment_id`, `start_utc`, `end_utc`, `worked_seconds`, `status`, `source_event_ids`. No se reconstruye el total J2 sumando segmentos.
- Snapshot contractual JL05 normalizado opcional: `status=VERIFIED`, `source_ref`, fechas de vigencia, `daily_limit_seconds`/`weekly_limit_seconds`. Este es un DTO conceptual del caller; no afirma el contrato futuro de JL02. Debe cubrir la fecha/ventana. Si no existe o no cubre, comparación contractual `null` con razón.
- `administrative_decision_snapshot` sólo se considera decisión candidata separada cuando lleva `decision_kind=OVERTIME`, estado explícito y `source_ref`. No se infiere a partir de M06 ni se declara que haya una fuente operativa existente. Las demás referencias administrativas permanecen trazas no autorizantes.

Todos los segundos son enteros no negativos o `null`. `UNKNOWN` requiere `worked_seconds=null`; `COMPLETE` requiere valor J2 explícito. Un intervalo UTC faltante para segundos positivos impide afirmar que el total laboral agregado entre jornadas está completo. Duplicidad de punch IDs o solapamiento hace que el total agregado quede desconocido y en revisión; cada resultado original por jornada sigue visible.

## 5. Ventanas y política JL01

JL01 define snapshots normativos versionados por fecha. Para los límites semanales ordinarios documenta la transición 2026: 48 h; 2027: 46 h; 2028: 44 h; 2029: 42 h; 2030: 40 h. La reforma publicada también define topes extraordinarios transitorios por año. JL05 puede mostrar una comparación técnica contra un snapshot JL01 explícito, pero no atribuye automáticamente una jornada nocturna a día/semana legal, no resuelve semanas que atraviesan vigencia y no infiere que tiempo sobre el tope sea pagadero.

JL01 ya define máximos ordinarios diarios de 8 h diurnas, 7 h nocturnas y 7.5 h mixtas, así como metadatos de límites extraordinarios; JL05 no duplicará ni reescribirá ese motor. Sus resultados históricos se conservan. La aplicación de artículo, clasificación diaria/semanal y eventual relación entre exceso y pago queda limitada a lo confirmado y aprobado, y a las interpretaciones pendientes indicadas en §10.

## 6. Salidas no autorizadas

La salida no incluirá cálculo de salario, prima, tarifa, nómina, pago estimado, `overtime_payable_seconds`, decisión de cumplimiento, calificación de infracción, alerta disciplinaria ni autorización operativa. Tampoco cambiará asistencia, incidencia, evaluación M06, jornada, marcación o resultado J2/JL04.

## 7. Dependencias y límites de consumo

- **JL01:** sólo snapshot de política versionado y su fingerprint; lectura explícita, sin modificar el servicio ni delegar en JL05 nuevas reglas legales.
- **JL04:** snapshot consolidado y trazas; sin modificar JL04 ni volver a consolidar. Las reglas legales de acumulación por empleador/localidad permanecen pendientes.
- **J2/J1:** snapshots efectivos persistidos suministrados externamente. JL05 no invoca ni modifica sus motores; `outside_schedule_candidate_seconds` y `overtime_candidate_seconds` se preservan como proyecciones separadas.
- **JL02:** aún no implementado. No hay API/datos/contrato asumidos; no se construye integración contractual ni se sustituye el vacío con máximo estatutario.
- **M06:** sólo metadatos/referencias administrativas según contratos existentes. No se crea una entidad de autorización de tiempo extraordinario ni se reutiliza una incidencia genérica como tal.
- **M11:** ninguna dependencia para horas extraordinarias; sus tolerancias no modifican tiempo.
- **JL03/JL06/AS01:** no existe dependencia aprobada. No se consumen ni modifican.

Cualquier adapter/lector, integración runtime, endpoint, proceso batch, presentación en Portal3, escritura o flujo de autorización requiere un contrato y autorización separados. La aprobación JL05 no lo permite.

## 8. Obligación de registro electrónico — límite del contrato

El decreto de reforma a la LFT publicado el 1 de mayo de 2026 adiciona el artículo 132, fracción XXXIV: registro electrónico individual de jornada con hora de inicio y término, entrega a la autoridad cuando sea requerido y disposiciones de STPS sobre ámbito y excepciones; la entrada en vigor indicada para esas disposiciones generales es 1 de enero de 2027. En búsquedas focalizadas del DOF y del sitio/indexado de STPS al 2026-12-07 no se identificó una publicación específica que implemente ese mandato. Esto no certifica inexistencia de una publicación por otra vía ni sustituye validación jurídica. JL05 no convierte sus snapshots en el sistema legal de registro, no define cumplimiento ni presume que el componente satisface la obligación. Antes de cualquier uso operativo, asesoría laboral deberá validar ámbito, sujetos, excepciones, forma de registro y disposiciones STPS aplicables a la fecha.

## 9. Matriz de pruebas ejecutada

| ID | Caso | Resultado exigido |
|---|---|---|
| T01 | Jornada ordinaria completa dentro de programación | Excesos cero explícitos sólo con evidencia completa; ningún candidato extraordinario positivo. |
| T02 | Llegada anticipada sin más trabajo neto que lo programado | Preservar delta y proyección fuera de horario; no afirmar horas extraordinarias. |
| T03 | Salida tardía con segundos trabajados verificados | Preservar evidencia aunque no haya autorización previa; candidato separado de pago. |
| T04 | Exceso diario de programación | Comparativo diario técnico, sin sumar con semanal. |
| T05 | Exceso semanal de programación | Comparativo de periodo sólo con ventana y cobertura explícitas; semana legal pendiente si ancla no aprobada. |
| T06 | Contrato individual verificado inferior al máximo | Exceso contractual independiente del máximo JL01. |
| T07 | Contrato desconocido (JL02 no disponible) | Comparación contractual `null/UNKNOWN`; nunca sustituir por máximo legal. |
| T08 | Personal comodín cubriendo otra estación | Agrupar identidad canónica y preservar detalle de estaciones; cobertura no es prueba de trabajo. |
| T09 | Varias estaciones mismo periodo | Consumir JL04 una vez; preservar buckets y revisar identidad patronal/solapamientos. |
| T10 | Jornada nocturna cruza medianoche | Segundos y UTC intactos; asignación legal de fecha/semana se marca pendiente. |
| T11 | Jornada mixta | Política del snapshot JL01 correcto; no reclasificar por reloj de pared sin fuente suficiente. |
| T12 | Descanso semanal trabajado | Evidencia separada; no mapear automáticamente a extraordinario pagadero. |
| T13 | Día festivo con trabajo | Etiqueta/contexto separado; interpretación y pago pendientes, sin nómina. |
| T14 | Marcaciones incompletas | Segundos ausentes continúan `null`; salida provisional/desconocida, nunca cero inventado. |
| T15 | Resultado J2 provisional | Separar de tiempo completo y no concluir cumplimiento. |
| T16 | Solapamiento entre jornadas/estaciones | `REVIEW_REQUIRED`; no duplicar suma ni adjudicar propiedad del intervalo. |
| T17 | Autorización administrativa aprobada | Conservar referencia/estado separado; no marcar automáticamente pagadero. |
| T18 | Tiempo trabajado sin autorización previa | Segundos evidenciados permanecen; autorización reportada ausente/pendiente. |
| T19 | Incidencia M06 rechazada o revocada | No tratar como autorización efectiva ni cambiar segundos J2. |
| T20 | Revisión histórica más revisión efectiva | Sólo la efectiva se evalúa; la antigua se conserva como procedencia. |
| T21 | IDs duplicados idénticos | Conteo único e idempotente. |
| T22 | Mismo ID con contenido/versiones incompatibles | Error/conflicto explícito; sin selección arbitraria. |
| T23 | Semana cruza vigencia anual | `PENDING_COUNSEL`; sin prorrateo/atribución automática. |
| T24 | JL04 incompleto / empleador desconocido | Totales desconocidos/parciales; ningún cumplimiento patronal. |
| T25 | Orden de snapshots permutado / replay | Resultado y fingerprint idénticos. |
| T26 | Ausencia de fuente M06 de autorización extraordinaria | `NOT_PROVIDED`/`UNKNOWN`; no inventar interface de M06. |
| T27 | M11 contiene tolerancia | Tolerancia no crea ni elimina segundos/excedentes. |
| T28 | Sólo máximo legal disponible, sin contrato individual | Máximo normativo y contrato permanecen campos distintos. |

La matriz aprobada se ejecutó junto con casos de borde adicionales: **97 aserciones en 45 casos, PASS**. Se verificaron PHP syntax y `git diff --check`. La suite técnica no valida interpretación legal.

## 10. Decisiones pendientes

### Laborales / asesoría

1. Tratamiento jurídico de minutos/intervalos efectivamente trabajados, pausas, disponibilidad y espera frente a los segundos calculados técnicamente por J2.
2. Atribución de jornadas nocturnas y mixtas que cruzan medianoche, semana legal, año o entrada en vigor; prorrateo u otra regla de transición.
3. Ancla de semana legal y agregación entre diferentes estaciones/localidades y empleadores; identidad patronal verificable e historia efectiva.
4. Relación legal entre contrato individual/colectivo inferior, programación y límites constitucionales/LFT; alcance de distribución diaria de la jornada semanal.
5. Clasificación y efectos de descanso semanal trabajado, festivos y situaciones excepcionales (incluido artículo 65) frente a la categoría técnica JL05.
6. Alcance de personas/situaciones con restricciones especiales, incluyendo prohibición de trabajo extraordinario de menores de edad, sin utilizar datos personales no necesarios.
7. Efecto de autorización previa, órdenes posteriores, tolerancia del patrón y evidencia en la calificación jurídica. JL05 preservará evidencia aunque no haya aprobación previa.
8. Obligación de registro electrónico del artículo 132 XXXIV: población obligada, excepciones, campos, conservación, forma de entrega y disposiciones STPS. El artículo delega ámbito/excepciones a STPS y fija entrada en vigor en 2027; no se encontró disposición STPS aplicable en la búsqueda puntual del DOF consignada en el expediente, lo que no demuestra que no exista otra publicación.
9. Cualquier criterio para declarar pago, prima, horas pagaderas o cumplimiento. Todos permanecen fuera de V1.0.

### Empresariales / producto

1. Quién puede emitir una autorización administrativa válida de tiempo extraordinario y con qué referencia/estado/revisión efectiva.
2. Definición de revisión humana versus estado técnicamente completo/provisional de J1/J2/JL04.
3. Si se desea mostrar candidatos a supervisores y qué aviso/revisión se espera. No se diseñará presentación ni flujo Portal3 en JL05.
4. Fuente contractual individual que eventualmente proporcione JL02 y el permiso para consumir un snapshot. JL05 no define su interfaz.

### Técnicas

1. Definir esquema versionado final del snapshot de JL02 y de cualquier decisión de autorización, en proyectos separados y aprobados.
2. Resolver qué dataset autorizado garantiza cobertura completa de jornadas/estaciones para un periodo; JL05 no agrega lecturas de base de datos.
3. Acordar si se requiere un consumidor posterior de JL05; queda prohibida su invocación operativa por este diseño.

Hasta resolución formal, estas reglas quedan `PENDING`, no se codifican como defaults, y las salidas relevantes quedan `UNKNOWN`, `PARTIAL` o `PENDING_COUNSEL`.

## 11. Archivos acotados de JL05

1. `docs/v2/JL05_OVERTIME_ASSESSMENT_CONTRACT_V1.0.md`
2. `modelo/v2/labor/LaborOvertimeAssessmentService.php`
3. `tests/v2_labor_overtime_assessment_tests.php`
4. `docs/v2/JL05_OVERTIME_ASSESSMENT_AUTHORIZATION_ADDENDUM_V1.0.md`

La aprobación futura sólo permitirá los cuatro archivos listados. Las actualizaciones indispensables de Activity Ledger, Current Status, Delivery Roadmap y API Changelog serán registro de esta línea y no autorización para ampliar alcance. No se modifican Freeze, JL01, JL04, J1, J2, M03, M06, M11, processor, API, Portal3, Lector, Asistencia semanal, JL02/JL03/JL06 ni sus contratos.

## 12. Autorización complementaria literal aprobada

El propietario aprobó expresamente el siguiente texto el 2026-12-07; se registra sin modificar su alcance:

> I authorize implementation of the independent JL05 overtime assessment component, limited exclusively to the four files listed in §11, on branch `feature/jl05-overtime-assessment` in `/tmp/checador-v2-api-jl05`, based on commit `5cef807fa1f00f45c2e5466ad27202ab0a8fcc3c`. This authorization applies only to the pure deterministic `LaborOvertimeAssessmentService` and its isolated technical tests using explicit persisted-source snapshots. It does not modify or supersede Architecture Freeze V1.0, whose global `IMPLEMENTATION_AUTHORIZED` value remains `NO` for all other Checador work. It authorizes no runtime invocation, operational integration, database access or persistence, real data, salaries, payroll calculation, tables, migrations, JL01/JL04 changes, J1, J2, M03, M06, M11, processor, Portal3, Lector, Asistencia semanal, JL02/JL03/JL06 adapters or changes, deployment, commit, push, or merge. JL02 contract data and overtime-authorization interfaces are not invented or assumed. No prior administrative authorization is a condition for retaining technically supported worked-time evidence; any administrative authorization remains separate from legal classification or payment. Legal interpretations identified as pending in the JL05 contract remain unimplemented, and no legal compliance or payable-time conclusion is authorized. Approval is limited to these four JL05 files and does not authorize operational integration or publication.

Esta es la autorización complementaria de implementación JL05 y no una autorización general. Publicación de rama, integración, despliegue y cualquier modificación fuera de los cuatro archivos requieren gates separados.

## 13. Referencias normativas oficiales consultadas

1. **Decreto de reforma al artículo 123 constitucional**, DOF, edición vespertina de 3 de marzo de 2026, especialmente artículo 123, apartado A, fracciones IV y XI y transitorios de reducción gradual: <https://dof.gob.mx/nota_detalle.php?codigo=5781417&fecha=03/03/2026>.
2. **Decreto de reforma a la Ley Federal del Trabajo**, DOF, 1 de mayo de 2026, especialmente artículos 58, 59, 61, 66, 68, 69, 71, 132 fracción XXXIV, 994 fracción IV Bis y transitorios: <https://dof.gob.mx/nota_detalle_popup.php?codigo=5786537>.
3. Búsqueda puntual en el índice oficial DOF para “registro electrónico de la jornada”, realizada el 2026-12-07: <https://dof.gob.mx/busqueda_detalle.php?textobusqueda=registro+electr%C3%B3nico+de+la+jornada>. Resultado negativo de esa consulta únicamente; no es una certificación de inexistencia de otras reglas o publicaciones.

La publicación oficial y artículos específicos son referencia para diseñar el snapshot de política; su aplicación a hechos individuales, efectos de pago y obligaciones de registro requiere validar texto vigente y asesoría laboral al momento de cualquier uso.
