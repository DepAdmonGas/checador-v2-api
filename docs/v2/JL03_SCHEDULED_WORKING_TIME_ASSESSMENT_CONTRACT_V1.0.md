# JL03 — Contrato de evaluación de programación y jornada laboral V1.0

**Proyecto:** ADMON GAS — Gestión de Jornada Laboral 2027–2030
**Estado:** IMPLEMENTACIÓN AISLADA AUTORIZADA Y VALIDADA; INTEGRACIÓN OPERATIVA NO AUTORIZADA
**Base auditada:** `5a487143e310e7b35d0a1754e648b0b413a2814f`
**Rama/worktree de diseño:** `feature/jl03-scheduled-working-time-assessment` / `/tmp/checador-v2-api-jl03`
**Architecture Freeze V1.0:** `IMPLEMENTATION_AUTHORIZED: NO`; SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`

## 1. Objetivo y alcance

Proponer una evaluación preventiva, determinista y reproducible de las horas que una programación efectiva asigna a una persona durante un periodo semanal. El servicio compara, cuando la evidencia lo permite, tiempo programado con la jornada contractual individual verificada de JL02 y con la referencia fechada de JL01.

JL03 evalúa tiempo programado. Sus resultados no son evidencia de asistencia, tiempo trabajado, autorización de horas extra, pago, nómina, cobertura operativa ni certificación jurídica. No cambia ni crea horarios, asignaciones, descansos o políticas.

La unidad interna será el segundo entero. Las cantidades se reportan por persona y se conservan desglosadas por día, localidad laboral (`id_estacion` canónica) y referencia de origen. La estación física, cuando esté disponible, se informa por separado.

## 2. Auditoría estática focalizada

No se consultaron bases de datos, registros personales ni salarios. Se inspeccionaron en el commit base los contratos, servicios y reglas estáticas citados en §3.

### M03, M04 y fuente canónica de programación

- El contrato congelado `CHECADOR_V2_SHIFT_SCHEDULING_SERVICE_API_CONTRACT_V1.0.md` separa catálogo de plantillas versionadas, asignaciones de jornada con vigencia, resolución efectiva por persona/localidad/fecha y materialización diaria.
- M04 aporta plantillas y segmentos versionados (`WORK`, `BREAK`, etc.); una plantilla por sí sola no es una asignación.
- M03/`ShiftAssignmentService` aporta asignaciones por `id_personal`, `id_estacion`, día de semana y vigencia semiabierta. Las revisiones previas no se sustituyen silenciosamente.
- `ScheduleResolutionService` distingue `SCHEDULED`, `DAY_OFF`, `UNSCHEDULED` y `UNKNOWN`. `DAY_OFF` requiere declaración explícita. `UNSCHEDULED` significa que no hay asignación en el alcance consultado; no prueba descanso semanal. `UNKNOWN` conserva casos como trabajador no mapeado o periodo previo al corte.
- La fuente canónica más concreta para evaluar días ya materializados es `op_rh_v2_jornadas_programadas`, con persona, localidad, fecha laboral local, zona horaria, segmentos y referencias de asignación/plantilla de origen. Sus filas son hechos históricos inmutables y su materialización es idempotente por persona/localidad/fecha.
- Para planeación aún no materializada, el único concepto definido es una salida explícita de resolución efectiva. No existe en esta propuesta un snapshot semanal agregado ni una interfaz de exportación semanal aprobada. Su ensamblado queda fuera del servicio y requiere contrato/adaptador aprobado por separado.
- Los intervalos se materializan como timestamps UTC junto con la zona horaria laboral autorizada. Los segmentos soportan `dia_offset_inicio`/`dia_offset_fin`, múltiples intervalos y cruces de medianoche.

### Identidad, revisiones, descansos, estaciones y comodines

- La identidad disponible en la programación es `id_personal`; la localidad laboral es `id_estacion`. Las referencias físicas se mantienen separadas. JL03 no traduce identidades ni infiere empleador.
- Una plantilla o patrón semanal, una asignación vigente, una resolución para una fecha y una fila materializada son artefactos distintos; solo la asignación/resolución efectiva del alcance y fecha consultados define programación. Una materialización histórica conserva su payload y origen.
- El contrato impide asignaciones solapadas por persona/localidad/día de semana. Permite asignaciones en varias localidades; la resolución debe detectar una colisión temporal de la misma persona entre ellas y no sumar el solapamiento como tiempo independiente.
- El addendum M03/M04 documenta excepciones temporales con precedencia sobre el patrón habitual dentro de su intervalo y un día libre explícito. No se debe contar el patrón reemplazado además de la excepción.
- La cobertura de comodines y membresías de lugar documentan alcance/procedencia y autorizaciones. No contienen por sí mismas segmentos trabajables y no constituyen programación adicional. Solo una asignación/resolución efectiva enlazada puede entrar al cálculo; cobertura y asignación duplicadas deben deduplicarse por referencia efectiva.
- Ausencia de asignación, ausencia de fila materializada, ausencia de horario y descanso explícito son estados diferentes. El servicio no puede declarar una semana completa sin una declaración explícita de alcance y completitud de fuentes.

### Responsabilidades ya cubiertas

- M03/M04 mantienen plantillas, asignaciones, excepciones, vigencias, resolución diaria y materialización; JL03 no los reemplaza.
- JL01 versiona límites por fecha y ofrece `policyForDate()` y `classifyElapsedInterval()`. Sus evaluadores reciben expresamente segundos *trabajados*; JL03 no los llamará con programación ni etiquetará el resultado como trabajado.
- JL02 resuelve snapshots contractuales explícitos mediante `resolveSnapshot()` y conserva estados desconocidos/parciales/conflictivos. JL03 no deriva un contrato desde horario, puesto, localidad ni límite normativo.
- JL04 consolida resultados persistidos de jornada trabajada entre localidades; JL05 evalúa tiempo con evidencia persistida. Ninguno es motor de programación y JL03 no los recalcula ni los alimenta con horas programadas como si fueran trabajadas.

## 3. Fuentes canónicas revisadas

- `docs/v2/CHECADOR_V2_SHIFT_SCHEDULING_SERVICE_API_CONTRACT_V1.0.md` §§1–2, 5–6 y 6.5–6.8: plantillas, asignaciones, resolución, estados, vigencia, segmentos, cruces de medianoche, materialización, idempotencia y solapamientos.
- `docs/v2/CHECADOR_V2_M03_M04_LOCAL_TEMPLATES_AND_HABITUAL_TEMPORARY_SCHEDULE_ADDENDUM_V1.0.md`: plantillas locales, habitual/temporal, precedencia, descanso explícito e historia.
- `docs/v2/CHECADOR_V2_M04_SQL_READ_WRITE_UNIFIED_ADDENDUM_V1.0.md`: alcance y trazabilidad del catálogo M04; no convierte plantillas en programación efectiva.
- `docs/v2/CHECADOR_V2_COMODINES_WORKPLACE_COVERAGE_ADDENDUM_DRAFT_V1.0.md` y `modelo/v2/shift/WorkplaceCoverageService.php`: revisión estática de referencias de cobertura; el addendum es borrador y no se eleva a una autoridad normativa.
- `modelo/v2/labor/LaborWorkingTimePolicyService.php`; `docs/v2/JL01_LABOR_WORKING_TIME_POLICY_CONTRACT_V1.0.md`.
- `modelo/v2/labor/LaborContractualWorkingTimeService.php`; `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_CONTRACT_V1.0.md`.
- `modelo/v2/labor/LaborWorkplaceConsolidationService.php`; `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_CONSOLIDATION_CONTRACT_V1.0.md`.
- `modelo/v2/labor/LaborOvertimeAssessmentService.php`; `docs/v2/JL05_OVERTIME_ASSESSMENT_CONTRACT_V1.0.md`.
- `docs/architecture/CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md`; documentación canónica de status y roadmap en el commit base.

## 4. Servicio propuesto

**Nombre:** `modelo/v2/labor/LaborScheduledWorkingTimeAssessmentService.php`
**Forma:** servicio PHP puro, estático o sin estado, determinista, sin DB, reloj, filesystem, red, framework ni mutaciones. Recibe snapshots explícitos. No requiere dependencias nuevas.

Interfaz candidata:

```php
LaborScheduledWorkingTimeAssessmentService::assess(
    array $periodSnapshot,
    array $workerScheduleSnapshots,
    array $contractSnapshots,
    array $policySnapshots
): array
```

Los nombres son propuesta JL03 y no declaran una interfaz existente en M03/M04. Para la implementación aislada se congelan las siguientes formas de snapshot JL03; un productor/adaptador de M03/M04 no está incluido ni autorizado.

### Forma de entrada implementable

- `periodSnapshot`: `period_ref`, `period_start_local`, `period_end_local_exclusive` (siete fechas civiles consecutivas), `workweek_anchor_local` (igual a la fecha inicial, declarada por quien arma el snapshot), `timezone_id`, `period_basis = WEEKLY_SCHEDULE` y `as_known_at_utc` opcional. El servicio no elige el ancla legal.
- Cada `workerSnapshot`: `worker_ref` canónica opaca, `source_completeness_state`, lista explícita `expected_workplace_refs`, `schedule_snapshots` y `coverage_refs` sólo para trazabilidad.
- Cada `schedule_snapshot`: `source_ref`, `source_kind` (`MATERIALIZED` o `EFFECTIVE_RESOLUTION`), `revision_ref`, `revision_state` (`EFFECTIVE` o `HISTORICAL`), `worker_ref`, `workplace_ref`, `physical_station_ref` opcional, `scheduled_local_date`, `timezone_id`, estado M03/M04, `segments_complete` booleano, referencias de asignación/plantilla y su versión, vigencia efectiva, fecha `recorded_at_utc` y segmentos.
- Cada segmento: `segment_ref`, `type` (`WORK` o `BREAK`), `start_utc`, `end_utc`, `may_leave_status` (`ALLOWED`, `NOT_ALLOWED`, `UNKNOWN`). Filas históricas quedan en trazabilidad, pero sólo `EFFECTIVE` puede aportar duración. Una fila `SCHEDULED` con `segments_complete=false` conserva subtotal conocido y hace incompleta la evaluación.
- `contractResults`: filas `worker_ref`, `local_date` y `result` producidas por JL02 `resolveSnapshot()` para cada día civil. El servicio sólo acepta `VERIFIED` para comparar; `snapshot` debe conservar `snapshot_ref` y `working_time` de JL02. Se requieren siete días verificables y una sola referencia contractual para una comparación semanal. Versiones distintas hacen que el comparativo semanal quede pendiente.
- `policySnapshots`: snapshots de JL01 `policyForDate()` con `effective_date`, vigencia, `policy_version`, `ordinary_weekly_max_seconds`, `daily_max_seconds` y `rule_fingerprint_sha256`. No se copian tablas de límites a JL03.

Una colisión del mismo `worker_ref` + `workplace_ref` + `scheduled_local_date` con payload distinto es `CONFLICTED`; payload idéntico desde dos tipos de fuente se deduplica preservando todas las referencias. Si las fechas/localidades declaradas como esperadas no tienen un estado por día, la fuente completa se degrada a parcial/desconocida. El total queda `null` cuando no existe evidencia de programación; una suma parcial lleva explícitamente estado parcial.

### Snapshot semanal

- `period_ref`, `period_start_local`, `period_end_local_exclusive`, `workweek_anchor_local`, `as_known_at_utc` opcional, `period_basis` y declaración `source_completeness_state` (`COMPLETE`, `PARTIAL`, `UNKNOWN`). El ancla y la zona/semana legal solo se aceptan como datos explícitos; no se deducen.
- Por persona: referencia canónica `id_personal`; lista de resoluciones diarias por `id_estacion`, fechas, zona horaria, estado y fuente; lista de asignaciones/plantillas/segmentos de origen; referencias de revisión/registrado y vigencia; y cualquier cobertura temporal enlazada solo como procedencia.
- Por intervalo programado: identificador/referencia inmutable; tipo de segmento; inicio y fin UTC; fecha local y zona laboral originales; referencias de segmento, asignación, plantilla y versión. `WORK` y `BREAK` se conservan separados. Estado de permiso de salida durante pausa, cuando se conozca, se representa como dato distinto; no se infiere.
- Por día sin `WORK`: estado de resolución explícito. `DAY_OFF`, `UNSCHEDULED` y `UNKNOWN` no son intercambiables.
- Contrato: resultado versionado de JL02 para la misma persona y fecha, conservando estado, vigencia, referencia, distribución/descansos y fingerprint. Solo una jornada verificada puede habilitar su comparativo; estados faltantes, desconocidos, parciales o conflictivos permanecen así.
- Política: snapshots versionados de JL01 obtenidos para las fechas aplicables, con vigencia y fingerprint. JL03 no contiene una segunda tabla de límites 2026–2030.

## 5. Cálculo y protección de resultados

1. **Validación y canonización.** Validar fechas, enteros no negativos, intervalos UTC crecientes, referencias, versiones, zona horaria y enums. Ordenar entradas por claves estables y calcular fingerprint SHA-256 del periodo, snapshots, versiones JL01/JL02, fuentes y versión de servicio.
2. **Revisiones.** Resolver únicamente la revisión efectiva/as-known indicada por las fuentes y el corte de conocimiento. Revisiones anteriores se conservan en procedencia, nunca se agregan como otros turnos. Misma referencia y mismo contenido se deduplica; misma referencia con contenidos diferentes genera `CONFLICTED`.
3. **Horas programadas.** Sumar una vez intervalos `WORK` únicos con duración `end_utc - start_utc`, y reportar por separado pausas/segmentos `BREAK` y presencia programada total. Un intervalo incompleto o no validable deja el total afectado como desconocido/parcial, nunca cero. La interpretación de pausas como tiempo normativo no se infiere sin fuente verificable.
4. **Solapamientos.** Comparar intervalos de una misma persona en UTC, incluso entre localidades. Solapamiento parcial o completo causa `REVIEW_REQUIRED`; no se suma dos veces el tramo concurrente ni se selecciona arbitrariamente una asignación. Solapamientos idénticos ligados a la misma fuente se identifican como duplicado, conservando el original y referencia descartada.
5. **Comparativo contractual.** Comparar día/semana solo si JL02 entrega jornada verificada y sus límites/distribución cubren ese periodo. Jornada desconocida no se sustituye por programación o máximo legal. Desglose diario y semanal no se suman entre sí.
6. **Comparativo normativo.** Consumir el snapshot JL01 correspondiente. Referencia semanal propuesta: 48, 46, 44, 42 y 40 horas para 2026–2030, tomada de JL01, nunca recopiada en JL03. Excedente programado contractual y excedente programado normativo son comparativos separados, no acumulables. La comparación no certifica cumplimiento.
7. **Día/noche/mixto y medianoche.** Usar zona horaria laboral y límites de segmentos explícitos. `classifyElapsedInterval()` de JL01 clasifica un intervalo transcurrido y advierte que no es evidencia trabajada; no resuelve por sí solo varios segmentos discontinuos atribuidos a un día. Hasta aprobar un adaptador multisegmento de clasificación o regla explícita de atribución, categoría/límite diario es `UNKNOWN` para jornadas partidas o nocturnas que exijan una atribución no definida. Se reportan las duraciones programadas y bandas horarias calculables sin afirmar una categoría legal.
8. **Semana que cruza una vigencia.** Reportar los snapshots JL01 antes/después del cambio. No escoger límite semanal, prorrateo ni fecha de atribución: `normative_weekly_comparison = PENDING_POLICY` hasta aprobación jurídica/empresarial. La fecha de vigencia diaria no autoriza por sí sola una regla semanal.
9. **Completitud.** Una semana sólo se marca `COMPLETE` si los snapshots afirman explícitamente completitud para persona, todas las localidades y fechas del periodo y no existen fuentes desconocidas, intervalos incompletos, conflictos ni comparativos requeridos sin datos. Sin adaptador de semana completa definido, el default es `PARTIAL` o `UNKNOWN`, no cero ni “cumple”.
10. **Naturaleza del resultado.** Nunca emitir tiempo trabajado, asistencia, extraordinario trabajado/pagadero, nómina, autorización, recomendación automática de cambio, cumplimiento legal o cobertura garantizada. Mostrar únicamente evaluación técnica de horas programadas y límites de sus fuentes.

## 6. Estados y campos de salida

- Estado global/persona: `COMPLETE`, `PARTIAL`, `UNKNOWN`, `CONFLICTED`, `REVIEW_REQUIRED`.
- Estado por día y localidad: `SCHEDULED`, `DAY_OFF`, `UNSCHEDULED`, `UNKNOWN`, `INCOMPLETE`, `CONFLICTED`.
- Estado contractual separado: `VERIFIED`, `UNKNOWN`, `INCOMPLETE`, `CONFLICTED`, `NOT_APPLICABLE` (según resultado JL02; no normalizar los desconocidos a cero).
- Comparativo diario/semanal separado para `CONTRACTUAL` y `NORMATIVE`: `WITHIN_REFERENCE`, `EXCEEDS_REFERENCE`, `UNKNOWN`, `PENDING_POLICY`, `NOT_COMPARABLE`.
- Segundos programados por día, semana, localidad y tipo de segmento; referencias, conflictos, solapamientos y duplicados.
- Para cada exceso, segundos contra una sola referencia identificada, sin total combinado de excedentes.
- Trazabilidad: `service_version`, `period_ref`, IDs/revisiones y fingerprints fuente, referencia/fingerprint de snapshot contractual y política, `as_known_at_utc`, estado de completitud, reglas aplicadas y `input_fingerprint_sha256`.
- Metadatos obligatorios: `worked_seconds: null`, `attendance_evidence: false`, `overtime_or_payable_conclusion: null`, `legal_compliance: null`.

## 7. Dependencias y límites de integración

Flujo unidireccional propuesto:

```text
M03/M04 (resolución efectiva / materialización) ─┐
JL01 (snapshot de política vigente) ──────────────┼─> JL03 evaluación preventiva ──> JL06 futuro (sólo si se aprueba)
JL02 (snapshot contractual verificado) ──────────┘

JL04 (consolidación de tiempo trabajado) ─── independiente, no dependencia
JL05 (excedente sustentado en tiempo persistido) ─ independiente, no dependencia
```

- JL03 no llama el motor de programación ni escribe resultados en M03/M04.
- No existe todavía contrato de exportación semanal efectivo de M03/M04 hacia JL03. Un lector/adaptador o integración de runtime requiere diseño y autorización separados.
- JL01 y JL02 servicios actuales resuelven un día/snapshot; los contratos de batch para una semana son de JL03. Cualquier método nuevo en esos componentes queda fuera del alcance.
- JL04/JL05 no reciben la programación como evidencia trabajada. JL06 no se modifica ni se asume interfaz; eventual consumo requiere contrato propio.
- No se consultaron fuentes de empleador legal ni se determinó si varias localidades corresponden al mismo empleador.

## 8. Matriz de pruebas JL03

Se implementaron y ejecutaron los 32 casos siguientes: **32 casos / 36 aserciones PASS**. PHP lint y `git diff --check` PASS. Sólo se usaron snapshots sintéticos. No se consultaron datos reales ni se evaluó cumplimiento jurídico.

| ID | Caso | Resultado esperado |
|---|---|---|
| J03-01 | Jornada programada normal con fuentes completas | Totales por día/semana/localidad reproducibles |
| J03-02 | Programa excede jornada contractual verificada | Exceso contractual aislado y referenciado |
| J03-03 | Programa excede referencia normativa | Exceso normativo separado; sin conclusión legal |
| J03-04 | Jornada contractual desconocida | Comparativo contractual `UNKNOWN` |
| J03-05–09 | Política 2026/27/28/29/30 | Se leen fingerprints JL01: 48/46/44/42/40 h |
| J03-10 | Jornada diurna | JL01 clasifica un intervalo diurno inequívoco |
| J03-11 | Jornada nocturna | JL01 clasifica un intervalo nocturno inequívoco |
| J03-12 | Jornada mixta | JL01 clasifica el intervalo mixto de referencia |
| J03-13 | Jornada que cruza medianoche | Segundos exactos; atribución diaria `PENDING_POLICY` |
| J03-14 | Semana que cruza año/vigencia | Política semanal `PENDING_POLICY`, no prorrateada |
| J03-15 | Descanso explícito `DAY_OFF` | Día libre informado; no se declara descanso legal semanal |
| J03-16 | Día sin asignación `UNSCHEDULED` y sin evidencia | No se transforma en descanso ni en cero horas |
| J03-17 | Falta un día del alcance semanal | `PARTIAL`, se conservan segundos conocidos |
| J03-18 | Snapshot declarado parcial | No se extrapolan horas faltantes |
| J03-19 | Cambio de programación a mitad de semana | Solo asignación/revisión efectiva por fecha |
| J03-20 | Dos localidades, sin solapamiento | Total por localidad y persona única |
| J03-21 | Referencia de cobertura | La cobertura sola no aporta segundos |
| J03-22 | Intervalos solapados entre localidades | `REVIEW_REQUIRED`, tramo concurrente no se duplica |
| J03-23 | Revisión histórica y vigente | La anterior se conserva como procedencia, no se agrega |
| J03-24 | Filas idénticas duplicadas | Idempotencia y deduplicación por fuente |
| J03-25 | Misma referencia con payload contradictorio | `CONFLICTED` y fingerprint determinista |
| J03-26 | Materialización incompleta | Parcial; no se inventan segmentos faltantes |
| J03-27 | Política JL01 ausente | Comparativo desconocido, no cero |
| J03-28 | Pausa `BREAK`, permiso de salida desconocido | Pausa separada; comparación normativa afectada pendiente |
| J03-29 | Cambio de versión contractual en el periodo | Comparación pendiente; no se selecciona versión unilateralmente |
| J03-30 | Zona horaria local y procedencia | Referencias y timestamps trazables |
| J03-31 | Repetir la misma entrada | Resultado y fingerprint idempotentes |
| J03-32 | Reordenar arreglos de entrada | Resultado y fingerprint canónicos idénticos |

## 9. Decisiones pendientes

1. Definir y aprobar el snapshot semanal de M03/M04, el alcance de localidades consultadas y su declaración verificable de completitud; hoy no existe una interfaz semanal fuente consumible por JL03.
2. Definir si la evaluación se limita a horarios materializados o permite previsualizar una resolución todavía no materializada, y cómo distinguir resultado candidato de programación efectiva.
3. Definir regla jurídica y técnica para semana anclada, cruce de vigencia anual, cambios de zona horaria, turnos nocturnos y distribución de segmentos entre días.
4. Aclarar trato de pausas (incluido si el trabajador puede retirarse) y descansos para comparar con JL01, con asesoría laboral. El mero tipo `BREAK` no resuelve esa condición.
5. Acordar con JL01 cómo clasificar una jornada diaria formada por varios intervalos `WORK` no contiguos; la función actual de intervalo único no resuelve todos esos casos.
6. Definir precedencia/selección de revisiones retroactivas “efectivas” vs. “conocidas al corte”, incluido el `as_known_at_utc` de fuentes M03/M04.
7. Definir cómo verificar que el snapshot contractual JL02 cubre la semana completa y cómo tratar distribución contractual variable; no usar tope legal si falta contrato.
8. Definir alcance legal de comparar horas programadas con límite normativo; resultados seguirán siendo preventivos y no constituyen cumplimiento.
9. Confirmar la futura relación de JL03 con JL06. JL06 queda fuera de esta autorización.

## 10. Exclusiones y límites de autorización

La implementación autorizada se limita a este contrato/addendum, el servicio puro y su suite aislada en §3 del addendum. No se autorizaron API, adaptadores, consultas DB, tablas, migraciones, datos personales/operativos, modificación de M03/M04/JL01/JL02/JL04/JL05/JL06, J1/J2/Level 2/M06/M11/procesador, Portal3, Lector, AS01, horarios o asignaciones, cálculo de nómina, commit, push, merge, despliegue o integración operativa. Las decisiones de §9 permanecen abiertas y sin inferencia automática.
