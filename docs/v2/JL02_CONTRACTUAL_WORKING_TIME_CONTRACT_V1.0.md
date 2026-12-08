# ADMON GAS — JL02
# Contrato técnico de jornada contractual individual V1.0

**Estado:** APROBADO PARA IMPLEMENTACIÓN AISLADA BAJO AUTORIZACIÓN COMPLEMENTARIA JL02; interpretaciones laborales pendientes.
**Fecha:** 2026-12-07
**Rama/worktree:** `feature/jl02-contractual-working-time` / `/tmp/checador-v2-api-jl02`
**Base:** `657bb151cc4a0142a38d99c1914baa8d41c302ee`
**Architecture Freeze V1.0:** sin cambios; SHA-256 `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.

## 1. Propósito y límites

Definir un contrato de datos para representar, con procedencia y vigencia, la jornada ordinaria que se haya verificado como acordada para una persona trabajadora. JL02 separa esa referencia individual de los topes normativos JL01, de una plantilla o asignación de turnos, de lo efectivamente trabajado y de cualquier resultado de pago.

El contrato y el alcance conceptual fueron aprobados por el propietario el 2026-12-07. Su implementación aislada se autorizó expresamente mediante el texto literal de §4 del addendum JL02, registrado en Activity Ledger Entry 089. Esta versión no aprueba interpretaciones laborales pendientes ni integración operativa.

JL02 no interpretará si una cláusula es válida, sustituye una condición más favorable, cumple la ley, habilita cierto horario o causa pago. Sus estados describen calidad y disponibilidad de la fuente. Las cuestiones pendientes se listan en §11.

## 2. Auditoría focalizada de fuentes existentes

Revisión de contratos, migraciones documentales y referencias de código en el commit base. Los nombres físicos abajo se citan sólo cuando ya están documentados; su presencia en un documento o consulta de código no acredita esquema desplegado, contenido actual, vigencia ni autoridad laboral.

| Dato solicitado | Evidencia documental/código localizada | Resultado para JL02 |
|---|---|---|
| Identidad técnica canónica del trabajador | Los contratos de lectura V2 identifican `op_rh_personal.id` como identidad canónica propuesta para referencias Checador; `ScheduledShift` y resultados J1/J2 usan `id_personal`. El código de programación y pareo referencia ese ID. | Es un identificador interno útil para correlación técnica, sujeto a resolución institucional y de duplicados. No prueba identidad civil, relación laboral vigente ni que exista una sola relación contractual. |
| Identidad legal del empleador | El Freeze define conceptualmente `Company → Workplace`; contratos V2 distinguen localidad/workplace de estación física (`op_rh_localidades.id` no se equipara por número a estación física). No se identificó una fuente contractual aprobada que vincule una relación laboral con una persona moral/empleador legal y su vigencia. | `UNKNOWN` salvo fuente institucional futura verificada. Workplace, estación, membresía o propietario de una localidad no se convierten en patrón legal. |
| Tipo de jornada y duración individual | Se encontró la regla legal JL01 por categorías DAY/NIGHT/MIXED y límites, no una fuente individual de condición acordada. | No existe fuente contractual individual aprobada en este repositorio. JL01 no es padrón de contratos. |
| Horas ordinarias por día/semana contratadas | No se identificó un contrato, catálogo institucional validado ni API de lectura aprobada que entregue esos valores por persona y vigencia. JL01 admite límites contractuales opcionales para comparar, pero no los obtiene. | Desconocidas salvo snapshot documental institucional que satisfaga este contrato y se apruebe como fuente. No heredar el máximo legal. |
| Distribución semanal y descansos | `op_rh_personal_horario` aparece en el código legacy consultada por persona/día/hora; es un horario semanal de entrada/salida. El addendum M03/M04 define asignaciones habituales/temporales, templates y día libre explícito por fecha/weekday con vigencia e historial. | Fuentes de horario/programación, no acreditación de condiciones contractuales. Una ausencia de asignación no equivale a descanso. No se copiarán como contrato sin verificación independiente. |
| Vigencia e historial | M03/M04 modela vigencias de asignaciones/plantillas y revisiones de programación. No se encontró un historial aprobado de cambios a jornada contractual individual (effective time más recorded time). | No disponible como fuente contractual. JL02 requeriría historial de versiones append-only o snapshots equivalentes, sin reutilizar historia de programación como sustituto. |

**Conclusión de auditoría:** `CONTRACTUAL_DATA_SOURCE: NOT_VERIFIED`. Hay IDs internos y datos de programación; no se halló fuente aprobada para jornada contractual individual, empleador legal ni historial de modificación contractual. La auditoría no afirma que tales fuentes no existan fuera del repositorio; indica que no están identificadas y aprobadas para este uso. No consultarlas requiere un gate separado y acceso explícito.

### 2.1 Separación de conceptos

- **Condición contractual:** horas ordinarias pactadas individual o colectivamente, su patrón/distribución y descansos, con autoridad documental y período de eficacia verificados.
- **Plantilla de turno:** definición de segmentos/horas posibles. No asigna por sí sola a una persona ni certifica su contrato.
- **Programación:** expectativa para trabajador/estación/fecha a partir de una asignación efectiva. Puede cambiar por cobertura o excepción; no cambia automáticamente la jornada pactada.
- **M11:** política de asistencia (p. ej. tolerancias/plazos). No es fuente de duración contractual, distribución acordada ni descanso laboral.
- **Tiempo trabajado:** resultado técnico J1/J2/JL04 respaldado por evidencia. No modifica la condición contractual.
- **Política JL01:** máximo legal versionado. No es objetivo de programación ni valor contractual individual.

## 3. Contrato lógico del snapshot

Lo siguiente define un DTO conceptual versionado, no nombres de columnas, tablas ni contrato de API ya existentes. Una futura fuente/adapter deberá entregar cero o más snapshots y estado de completitud explícito.

### 3.1 Identidad, relación y fuente

Campos mínimos del snapshot:

| Campo lógico | Forma | Regla |
|---|---|---|
| `contract_snapshot_version` | string | Versión semántica de este contrato JL02. |
| `worker_identity` | objeto | `status` (`VERIFIED`, `UNKNOWN`, `CONFLICTED`), `canonical_worker_ref` opaca o null, y `source_ref`. No usar nombre, biometría, username o número externo como fuzzy match. |
| `employment_relation_ref` | string opaca o null | Referencia estable a una relación laboral, distinta del ID de persona cuando haya más de una relación/patrón. Si no se puede probar, null/UNKNOWN. |
| `legal_employer` | objeto | `status` (`VERIFIED`, `UNKNOWN`, `CONFLICTED`), `employer_ref` opaca nullable y `source_ref` nullable. No inferirlo desde workplace, estación, M11 o grupo comercial. |
| `contract_source` | objeto | `verification_status`, clase de fuente aprobada, `source_ref`, versión/hash de contenido normalizado y referencia de verificación/actor institucional cuando su contrato futuro lo permita. No incluir el contrato escaneado ni datos no necesarios. |
| `recorded_at_utc` | timestamp o null | Cuándo la fuente/snapshot se registró en el sistema; no equivale a comienzo de vigencia. |

`source_ref` debe ser una referencia opaca, no ruta pública, token de acceso, CURP, datos biométricos, documento laboral completo ni valor salarial. V1.0 no define qué departamento, sistema o cargo tiene autoridad para certificarlo.

### 3.2 Vigencia y versionado bitemporal

Cada versión representa un intervalo de vigencia local semiabierto `[effective_from, effective_until)`. `effective_from` es fecha local ISO `YYYY-MM-DD`; `effective_until` es fecha local exclusiva o `null` para fin abierto. La interpretación de fecha/hora, zona de jurisdicción y períodos parciales requiere decisión registrada antes de implementar.

Conservar también tiempo de registro: `recorded_at_utc` y, cuando proceda, `supersedes_snapshot_ref` / `revision_no`. No sobrescribir ni borrar una versión previa por corrección posterior. Para una consulta histórica se debe poder distinguir:

- lo que se consideró vigente para la fecha (`effective time`);
- lo que el sistema conocía a una fecha de corte (`recorded time`);
- versión, fuente, estado de verificación y motivo de sustitución/corrección.

Versiones idénticas con la misma referencia y contenido normalizado son idempotentes. Dos versiones aplicables de contenido distinto para la misma relación y fecha son `CONFLICTED`; no seleccionar por ID, hora de inserción, estación o “más reciente”. La precedencia entre convenio colectivo, contrato individual, modificación, adenda u otra fuente no se inventa en este contrato; debe venir resuelta y trazada por la autoridad documental aprobada.

### 3.3 Condiciones de jornada

El objeto `working_time` contiene datos opcionales con segundos enteros no negativos o `null`:

- `verification_status`: `VERIFIED`, `UNKNOWN`, `INCOMPLETE` o `CONFLICTED`.
- `shift_type`: `DAY`, `NIGHT`, `MIXED`, `VARIABLE` o `UNKNOWN`. La fuente debe proporcionar la categoría; JL02 no clasifica una jornada usando horas de plantilla ni horario civil.
- `daily_contracted_seconds`: cantidad ordinaria diaria acordada sólo si es verificable y aplicable. Null si es variable/desconocida o si no existe dato.
- `weekly_contracted_seconds`: total ordinario semanal acordado sólo si es verificable y aplicable. No se deriva de `daily_contracted_seconds` si hay días/segmentos desconocidos o distribución variable.
- `weekly_distribution`: siete posiciones explícitas (ISO weekday 1–7), cada una `WORK`, `REST`, `VARIABLE` o `UNKNOWN`; `ordinary_seconds` entero o null por día y fuente/referencia. `REST` requiere declaración explícita. La suma puede compararse con el total semanal como integridad aritmética, pero una discrepancia produce conflicto/revisión y no una corrección automática.
- `rest_pattern`: patrón explícito acordado o `UNKNOWN`; no atribuye legalmente descansos proporcionales, dominicales, obligatorios o compensatorios.
- `partial_period`: indicador/intervalo sólo cuando la fuente lo provee. El motor no prorratea, anualiza ni completa horas faltantes.
- `source_trace`: referencias a la versión de origen y a cada cambio que determinó los valores.

Ejemplo de forma (esquemático, no dato real ni fixture de persona):

```json
{
  "contract_snapshot_version": "jl02-contractual-working-time-v1.0",
  "worker_identity": {"status": "VERIFIED", "canonical_worker_ref": "opaque-worker-ref", "source_ref": "opaque-identity-source"},
  "employment_relation_ref": "opaque-employment-relation",
  "legal_employer": {"status": "UNKNOWN", "employer_ref": null, "source_ref": null},
  "contract_source": {"verification_status": "VERIFIED", "source_kind": "APPROVED_DOCUMENT_REFERENCE", "source_ref": "opaque-contract-reference"},
  "effective_from": "2027-01-01",
  "effective_until": null,
  "revision_no": 1,
  "supersedes_snapshot_ref": null,
  "recorded_at_utc": "2026-12-07T12:00:00Z",
  "working_time": {
    "verification_status": "VERIFIED",
    "shift_type": "VARIABLE",
    "daily_contracted_seconds": null,
    "weekly_contracted_seconds": 144000,
    "weekly_distribution": [
      {"iso_weekday": 1, "status": "WORK", "ordinary_seconds": 28800},
      {"iso_weekday": 2, "status": "WORK", "ordinary_seconds": 28800},
      {"iso_weekday": 3, "status": "WORK", "ordinary_seconds": 28800},
      {"iso_weekday": 4, "status": "WORK", "ordinary_seconds": 28800},
      {"iso_weekday": 5, "status": "WORK", "ordinary_seconds": 28800},
      {"iso_weekday": 6, "status": "REST", "ordinary_seconds": 0},
      {"iso_weekday": 7, "status": "REST", "ordinary_seconds": 0}
    ],
    "rest_pattern": {"status": "EXPLICIT", "source_ref": "opaque-contract-reference"}
  },
  "source_trace": [{"source_ref": "opaque-contract-reference", "revision_ref": "opaque-revision"}]
}
```

Este ejemplo ilustra sólo el esquema. Los segundos y días no describen ni sugieren una jornada de ADMON GAS; el contrato no aprueba valores por defecto.

## 4. Resolución de snapshots y estados

La futura operación lógica es `resolveSnapshot(worker_ref, relation_ref?, local_date, as_known_at_utc?)`. Esta es una frontera conceptual para revisión, no una firma PHP/API aprobada. Debe devolver exactamente uno de:

- `VERIFIED`: una fuente con autoridad aprobada, identidad y vigencia inequívocas, todos los valores solicitados disponibles y sin conflicto.
- `PARTIAL`: hay parte de la condición verificada, pero otros campos requeridos para la consulta son ausentes/incompletos; cada valor conserva null y razón.
- `UNKNOWN`: no existe fuente aprobada, vigencia/cobertura, relación o identidad verificable.
- `CONFLICTED`: fuentes/versiones aplicables incompatibles, distribución inconsistente o identidad/empleador contradictorios.

Una versión sin vigencia que cubra el día devuelve `UNKNOWN`, no la versión actual ni la programación asignada. Fechas ambiguas, huecos, contrato parcial, correcciones no vinculadas y solapamientos se expresan como estado/razón. No convertir `UNKNOWN`, `PARTIAL` o `CONFLICTED` a cero, jornada máxima, horario semanal, día de descanso o promedio.

## 5. Propuesta de servicio JL02

**Nombre:** `LaborContractualWorkingTimeService`
**Archivo futuro:** `modelo/v2/labor/LaborContractualWorkingTimeService.php`
**Prueba aislada:** `tests/v2_labor_contractual_working_time_tests.php`

Servicio puro, determinista, sin reloj del sistema, DB, red, filesystem, persistencia, datos personales reales o dependencias runtime. Entradas: snapshot(s) explícitos ya obtenidos y normalizados, fecha/período solicitado y `as_known_at` explícito para consultas históricas. Salida: versión seleccionada (o estado desconocido/conflictivo), todas las versiones visibles con sus valores históricos completos, fuentes, vigencia efectiva/registrada, razón de cada null y fingerprint estable. Un mismo conjunto normalizado debe dar salida/fingerprint igual sin importar orden de entrada.

El servicio no extrae datos desde contratos PDF, no aprueba la fuente, no elige autoridad entre documentos, no repara contradicciones, no prorratea, no convierte el horario programado en contrato y no concluye cumplimiento/pago. Comparar con JL01 debe ser función de consumo posterior, sólo con snapshots explícitos de ambos y resultados categorizados como comparación técnica/pending review.

## 6. Fronteras de integración futuras

Estas son direcciones de intercambio a diseñar, no interfaces de código aprobadas. JL02 V1.0 sólo propone resolver un snapshot contractual y no invoca otros componentes.

| Línea | Frontera propuesta, sólo si se aprueba contrato consumidor | Prohibición/límite |
|---|---|---|
| JL01 | El consumidor puede recibir JL02 `VERIFIED/PARTIAL/UNKNOWN/CONFLICTED` junto al snapshot normativo JL01 de la fecha y comparar límites de manera separada. | JL01 no pasa a obtener contratos; JL02 no cambia límites ni presupone máximo legal. No modificar resultados históricos. |
| JL03 | Sin interfaz definida: repositorio auditado no establece el dominio ni DTO de JL03. Primero aprobar su objetivo/contrato; después definir si necesita leer distribución, descansos o ninguna condición contractual. | No inventar endpoint, campos ni acoplamiento a JL03. |
| JL04 | La consolidación puede llevar `canonical_worker_ref` y una referencia de relación/empleador sólo si son verificadas, preservándolas como procedencia. | JL04 no infiere empleador ni suma/atribuye jornadas con base en JL02 por sí sola. No fusionar relaciones legales distintas. |
| JL05 | Evaluación técnica futura puede recibir snapshot JL02 `VERIFIED` para comparar contrato individual, conservando desconocido/conflicto y linaje. | JL05 no sustituye política JL01, programa M11, decide extraordinario pagadero ni interpreta fuente contractual. No modificar JL05. |
| JL06 | Planeación de cobertura puede consumir, mediante contrato separado, una proyección mínima de disponibilidad acordada y vigencia cuando el dato sea `VERIFIED`. | No exponer documentos laborales ni datos personales/contractuales innecesarios; no convertir cobertura planeada en tiempo trabajado. JL06 queda independiente. |

Todo adapter, consulta institucional, almacenamiento o llamada runtime requiere contrato, autorización y diseño de privacidad separados. Una API eventual debe evitar revelar al consumidor el documento de contrato; basta la proyección mínima aprobada con fuente opaca.

## 7. Reglas de integridad, privacidad e inmutabilidad

1. Sólo usar segundos enteros; validar sin coerción silenciosa. Null y razón son primera clase.
2. No deduplicar por nombre ni por identificador externo incierto; identidad no resuelta queda UNKNOWN/CONFLICTED.
3. No fusionar contratos de varias personas empleadoras/relaciones en una jornada única sin criterio laboral aprobado.
4. No sumar revisiones; conservar versión efectiva e historial consultable por `as_known_at`.
5. No reescribir documentos o versiones históricas; corrección = nueva revisión con procedencia.
6. Minimizar información personal. No incluir salarios, sueldo, tarifa, CURP, huellas, PIN, credenciales, copias del contrato ni datos médicos/familiares en snapshot de jornada.
7. No crear tablas, migraciones, clientes DB, adaptadores, endpoints, proceso batch, uso operativo o acciones de RH bajo V1.0.

## 8. Matriz técnica de pruebas propuesta

La matriz fue propuesta en el diseño y se implementó como suite aislada: **53 aserciones en 28 casos, PASS** (24 casos de matriz y 4 casos de integridad). PHP lint y `git diff --check` PASS. No se validaron interpretaciones laborales.

| ID | Caso | Resultado esperado |
|---|---|---|
| JL02-T01 | Jornada y fuente verificadas, vigencia exacta | Snapshot `VERIFIED`, valores intactos, segundos y procedencia preservados. |
| JL02-T02 | Sin fuente contractual | `UNKNOWN`; no cero, máximo legal, M11 ni horario programado por fallback. |
| JL02-T03 | Jornada inferior al límite JL01 | Ambos snapshots separados; relación/comparación técnica sin elevar la condición individual al máximo legal. |
| JL02-T04 | Vigencia inicial inclusiva y final exclusiva | Selección determinista en ambos bordes; sin solapamiento. |
| JL02-T05 | Cambio de jornada efectivo a mitad de un período | Partes/versiones trazables; período total no prorrateado automáticamente; cruce `PARTIAL/PENDING_REVIEW`. |
| JL02-T06 | Distribución semanal variable explícita | Preservar por día; no inferir un promedio diario. |
| JL02-T07 | Categorías diurna, nocturna y mixta provistas por fuente | Preservar tipo; no reclasificar por reloj, plantilla ni regla JL01. |
| JL02-T08 | Jornada/relación parcial con campos faltantes | `PARTIAL`; null por campo con razón, sin completar. |
| JL02-T09 | Semana con descanso explícito | Preservar `REST` sólo si está expresamente en la fuente; no interpretar compensación o descanso legal. |
| JL02-T10 | Día sin fila/horario | `UNKNOWN`/sin evidencia; no convertir ausencia en descanso. |
| JL02-T11 | Conflicto entre fuentes o revisiones efectivas | `CONFLICTED`; conservar referencias, no seleccionar una por fecha de captura/ID. |
| JL02-T12 | Fuente de jornada y programación M03/M04 distintas | Ambas quedan separadas; no sincronizar o reemplazar una con otra. |
| JL02-T13 | Cambio de estación o localidad durante semana | Identidad de persona no se duplica; workplace no altera contrato ni crea otro empleador. |
| JL02-T14 | Identidad legal del empleador desconocida o ambigua | Employer `UNKNOWN/CONFLICTED`; no inferir por estación/grupo. |
| JL02-T15 | Dos relaciones contractuales simultáneas | Devolver por relación identificada; no combinar automáticamente jornadas. |
| JL02-T16 | Historial antes/después de corrección retroactiva | `as_known_at` reproduce versión entonces conocida y fecha de vigencia, sin borrar previa. |
| JL02-T17 | Repetición exacta y permutación del snapshot | Idempotencia; salida/fingerprint estable. |
| JL02-T18 | Duplicidad misma clave, contenido distinto | Conflicto explícito; fail closed. |
| JL02-T19 | Distribución diaria no coincide con total semanal | `CONFLICTED`/review; no corregir ni privilegiar uno automáticamente. |
| JL02-T20 | Semana que atraviesa cambio de vigencia JL01 | JL02 conserva condición contractual por vigencia; comparación JL01 queda pendiente según reglas JL01, sin prorrateo. |
| JL02-T21 | Contrato vence o hay hueco de vigencia | Snapshot para hueco `UNKNOWN`; no extender versión previa. |
| JL02-T22 | Pérdida de metadatos de fuente/autoridad | No promover a `VERIFIED`; estado incompleto/desconocido explícito. |
| JL02-T23 | Snapshot con datos no permitidos (salario/PIN/biometría) | Rechazo de schema / campo no presente; prueba sin valores reales. |
| JL02-T24 | Inclusión de plantilla/hora de entrada como contrato | Validación de frontera: tipo de fuente no aprobado, estado `UNKNOWN`; sin conversión. |

## 9. Gobierno documental e implementación

Architecture Freeze permanece intacto y con `IMPLEMENTATION_AUTHORIZED: NO` global. El propietario aprobó el texto complementario literal y limitado a los cuatro archivos del addendum; la autorización registrada en Entry 089 permite sólo el servicio puro y sus pruebas aisladas. No cambia la línea operativa del Checador ni los criterios de aceptación de V2.7.

**Archivos JL02 autorizados y preparados:**

1. `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_CONTRACT_V1.0.md`
2. `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_AUTHORIZATION_ADDENDUM_V1.0.md`
3. `modelo/v2/labor/LaborContractualWorkingTimeService.php`
4. `tests/v2_labor_contractual_working_time_tests.php`

Los archivos de servicio y pruebas están dentro del alcance aprobado de JL02. Status, roadmap, ledger y changelog se actualizan sólo para registrar la aprobación y los resultados de esta actividad; no se modifican documentos de otras líneas.

## 10. Fuentes oficiales consultadas y alcance jurídico

- DOF, Decreto de reforma constitucional de jornada, publicado el 3 de marzo de 2026: <https://dof.gob.mx/nota_detalle.php?codigo=5781417&fecha=03/03/2026>.
- DOF, Decreto de reforma de la LFT, publicado el 1 de mayo de 2026, código 5786537. Su transitorio segundo liga la reducción gradual al artículo 59 y lista máximos semanales por año; el texto dispone que el máximo no sustituye la duración fijada por trabajador y patrón: <https://dof.gob.mx/nota_detalle_popup.php?codigo=5786537>.
- Cámara de Diputados, versión PDF de la LFT localizada durante esta revisión: <https://portalhcd.diputados.gob.mx/LeyesBiblio/PortalWeb/Leyes/Vigentes/PDF/125_230421.pdf>. El propio PDF indica última reforma 23-04-2021; sirve sólo como referencia del texto previo localizado para artículos 25, 26, 58–61 y 69–70. La reforma de 2026 y texto consolidado vigente requieren cotejo jurídico antes de fijar interpretaciones o usar este DTO en operación.

La propuesta técnica no decide qué documento prevalece, cómo se acredita acuerdo individual/colectivo, qué distribución diaria cabe en el nuevo marco, efecto de jornadas variables/descansos, ni obligaciones de conservación o registro. Tales decisiones quedan pendientes de asesoría laboral y aprobación institucional.

## 11. Decisiones pendientes

### Institucionales / producto

1. Qué área/persona tiene autoridad para declarar `VERIFIED` una condición contractual y qué tipos de documento/fuente son aceptables.
2. Si se necesita representar contrato individual, colectivo, addenda y más de una relación con empleadores distintos, y cómo se establece precedencia sin invalidar derechos.
3. Cómo certificar identidad canónica `op_rh_personal.id` frente a relación laboral y posible identidad legal de la parte empleadora.
4. Qué sistema o archivo aprobado será la fuente oficial, su acceso mínimo, retención, privacidad, correcciones y periodicidad de sincronización.
5. Vocabulario institucional y significado de jornada `VARIABLE`, parcial, distribución, descansos y cambios retroactivos.
6. Alcance de JL03; su relación con JL02 no se supone.

### Asesoría laboral

1. Cómo reflejar en sistema las condiciones de jornada acordadas bajo artículos 25, 58–61 LFT y reforma 2026 al artículo 59; texto consolidado vigente y alcance de trabajo individual/colectivo.
2. Efecto de no disponer del documento en sistema frente a los derechos y obligaciones que puedan derivar de la relación/servicios; ausencia de registro no se interpreta como ausencia de condición contractual.
3. Tratamiento de distribución de horas, modalidades variables, turnos mixtos/nocturnos, descanso semanal/obligatorio, suspensiones y fracciones de vigencia.
4. Agregación cuando una persona preste servicios en más de un establecimiento, localidad o patrón; identidad del empleador y existencia de relaciones simultáneas.
5. Reglas para vigencias retroactivas, correcciones, conservación de versiones y valor probatorio del snapshot.

## 12. Fuentes técnicas auditadas

- `docs/architecture/CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md` — Freeze global, concepto Company/Workplace y gates.
- `docs/v2/JL01_LABOR_WORKING_TIME_POLICY_CONTRACT_V1.0.md` y servicio JL01 — políticas máximas versionadas y comparativos contractuales opcionales; sin fuente individual.
- `docs/v2/JL04_MULTI_WORKPLACE_WORKING_TIME_CONSOLIDATION_CONTRACT_V1.0.md` y servicio JL04 — identidad técnica, procedencia y separación localidad/estación; empleador sólo verificable explícitamente.
- `docs/v2/JL05_OVERTIME_ASSESSMENT_CONTRACT_V1.0.md` y servicio JL05 — snapshot contractual opcional conceptual; declara JL02 no implementado, sin asumir DTO institucional.
- `docs/v2/CHECADOR_V2_M03_M04_LOCAL_TEMPLATES_AND_HABITUAL_TEMPORARY_SCHEDULE_ADDENDUM_V1.0.md`, `docs/v2/CHECADOR_V2_SHIFT_SCHEDULING_SERVICE_API_CONTRACT_V1.0.md`, `modelo/Personal.php`, `modelo/Acceso.php` — horarios, plantillas o asignaciones de programación.
- `docs/architecture/CHECADOR_V2_READ_PROJECTION_CONTRACT_PROPOSAL_V1.0.md` — identidad/persona y nombres de tablas V2 propuestos; advierte que referencias documentales no verifican esquema o datos activos.

La revisión fue estática en el commit base. No hubo acceso a archivos de contrato, datos personales, nómina, DB, Plesk o Portal3.
