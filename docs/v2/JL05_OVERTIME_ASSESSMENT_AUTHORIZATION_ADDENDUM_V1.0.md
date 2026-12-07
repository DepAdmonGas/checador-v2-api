# ADMON GAS — JL05
# Addendum de autorización complementaria y trazabilidad V1.0

**Estado:** OWNER-APPROVED SCOPED AUTHORIZATION; IMPLEMENTED; FOCUSED_TESTS_PASS; NOT_PUBLISHED
**Fecha de aprobación:** 2026-12-07
**Rama/worktree:** `feature/jl05-overtime-assessment` / `/tmp/checador-v2-api-jl05`
**Base:** `5cef807fa1f00f45c2e5466ad27202ab0a8fcc3c`
**Freeze:** `docs/architecture/CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md`, SHA-256 esperado `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.

## 1. Propósito y estatus de gobierno

Este addendum registra JL05 como una línea independiente de evolución laboral, sin reemplazar ni reabrir el milestone operativo actual. Mantiene intacto Architecture Freeze V1.0 y su valor global `IMPLEMENTATION_AUTHORIZED: NO`. La aprobación expresa del propietario el 2026-12-07 constituye una companion authorization estrecha, limitada a los archivos JL05 enumerados en §3.

El propietario aprobó el contrato y el texto literal completo de §6 el 2026-12-07. La implementación se limita a §3. Esta autorización no permite integración, publicación ni despliegue.

## 2. Objetivo y alcance permitido

El alcance aprobado de §6 implementó exclusivamente un servicio PHP puro y determinista `LaborOvertimeAssessmentService` y su suite técnica independiente. Recibe snapshots explícitos ya persistidos/proyectados, expresa duraciones con segundos enteros y diferencia programación, contrato individual (si una fuente aprobada lo suministra), evidencia completa/provisional/desconocida, candidatos técnicos, autorización administrativa y clasificación jurídica pendiente.

El componente no calcula nómina, salarios, horas pagaderas ni cumplimiento. No condiciona la conservación de evidencia trabajada a autorización previa. No interpreta la autorización administrativa como pago. No accede a DB/real data, no persiste, no consulta servicios existentes en runtime y no integra JL01/JL04 al flujo operativo.

## 3. Allowlist cerrada de cuatro archivos

La autorización solicitada cubre sólo:

1. `docs/v2/JL05_OVERTIME_ASSESSMENT_CONTRACT_V1.0.md`
2. `modelo/v2/labor/LaborOvertimeAssessmentService.php`
3. `tests/v2_labor_overtime_assessment_tests.php`
4. `docs/v2/JL05_OVERTIME_ASSESSMENT_AUTHORIZATION_ADDENDUM_V1.0.md`

El contrato técnico y addendum de esta línea son los documentos de diseño/autorización. No existe permiso para crear adapter, endpoint, controlador, script, interfaz, contrato adicional, modelo de DB, tabla o migración. Las actualizaciones mínimas de registro documental autorizadas por el procedimiento canónico no amplían esta allowlist de implementación.

## 4. Obligaciones para una implementación autorizada

- Servicio puro y determinista; entrada de snapshots explícitos; no IO, DB, reloj ni persistencia.
- Segundos enteros y campos fuente/versionados; ids/revisiones/fingerprints conservados.
- Candidatos de comparación separados, no aditivos entre sí; estados unknown/partial no se degradan a cero.
- Sólo revisión efectiva J1/J2/JL04; revisiones pasadas sólo como trazabilidad; conflicto de IDs no se arbitra.
- No duplicar JL01 como motor de jornadas ni recalcular J2/JL04.
- No inventar interfaz de JL02 ni de autorización M06; contrato individual no disponible produce comparación desconocida.
- Tiempo técnicamente respaldado se conserva aun sin autorización administrativa previa.
- Autorización administrativa no produce decisión de pago, clasificación jurídica o cumplimiento.
- Ejecutar todas las pruebas técnicas del contrato §9, pruebas de sintaxis PHP y `git diff --check`; reportar cualquier fallo sin ocultarlo.
- Confirmar Freeze SHA-256, ausencia de modificaciones operativas y diff limitado a los cuatro archivos de implementación más los registros documentales autorizados.

## 5. Prohibiciones expresas y decisiones pendientes

No se autoriza runtime invocation; integración con procesador, J1, J2, M03, M06, M11, JL01, JL04, JL02, JL03, JL06, Asistencia semanal, API, Portal3 o Lector; acceso a datos reales; base de datos/persistencia; migraciones/tablas; salario/nómina/pago; despliegue; commit, push, merge o publicación.

Quedan pendientes de asesoría laboral, sin implementar como defaults: interpretación de trabajo efectivo; atribución nocturna/mixta y de semanas/años de transición; ancla semanal; acumulación patronal entre estaciones; reglas de descanso y festivos; excepciones legales; efecto de autorización previa; aplicación de topes y tratamiento de excedentes; alcance/excepciones y especificación STPS del registro electrónico; toda clasificación o cálculo de pago.

Quedan pendientes de decisión empresarial/técnica la autoridad y fuente de autorización extraordinaria, definición de revisión humana frente a evidencia técnica, suministro futuro de jornada contractual JL02 y cualquier consumidor posterior. Ninguna de estas decisiones se resuelve por aprobación de implementación JL05.

## 6. Texto literal de autorización complementaria aprobado

El propietario aprobó expresamente este texto literal el 2026-12-07:

> I authorize implementation of the independent JL05 overtime assessment component, limited exclusively to the four files listed in §3, on branch `feature/jl05-overtime-assessment` in `/tmp/checador-v2-api-jl05`, based on commit `5cef807fa1f00f45c2e5466ad27202ab0a8fcc3c`. This authorization applies only to the pure deterministic `LaborOvertimeAssessmentService` and its isolated technical tests using explicit persisted-source snapshots. It does not modify or supersede Architecture Freeze V1.0, whose global `IMPLEMENTATION_AUTHORIZED` value remains `NO` for all other Checador work. It authorizes no runtime invocation, operational integration, database access or persistence, real data, salaries, payroll calculation, tables, migrations, JL01/JL04 changes, J1, J2, M03, M06, M11, processor, Portal3, Lector, Asistencia semanal, JL02/JL03/JL06 adapters or changes, deployment, commit, push, or merge. JL02 contract data and overtime-authorization interfaces are not invented or assumed. No prior administrative authorization is a condition for retaining technically supported worked-time evidence; any administrative authorization remains separate from legal classification or payment. Legal interpretations identified as pending in the JL05 contract remain unimplemented, and no legal compliance or payable-time conclusion is authorized. Approval is limited to these four JL05 files and does not authorize operational integration or publication.

El bloque es la companion authorization de JL05; no altera el Freeze ni autoriza publicación. Se conservan los gates independientes de pruebas/cierre y publicación establecidos por el procedimiento canónico.

## 7. Trazabilidad de aprobación e implementación

Activity Ledger Entry 087 registra la aprobación, implementación aislada y pruebas aprobadas. Current Status, Delivery Roadmap y API Changelog registran el estado `IMPLEMENTED; FOCUSED_TESTS_PASS; NOT_PUBLISHED; NOT_OPERATIONALLY_INTEGRATED`. No cambia fecha ni secuencia del milestone operativo V2.7. Architecture Freeze permanece byte por byte intacto.

Tras una posible implementación autorizada, registrar resultados reales y pruebas por separado; no inferir integración ni aceptación de publicación. Commit/push/merge/despliegue requerirán autorizaciones separadas.

## 8. Registro de aprobación y verificación

- Worktree aislado creado desde `5cef807fa1f00f45c2e5466ad27202ab0a8fcc3c`; rama `feature/jl05-overtime-assessment`.
- Checador operativo `work` no se modifica.
- Freeze SHA-256 verificado: `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85`.
- El contrato y este addendum fueron aprobados expresamente el 2026-12-07 mediante el texto literal de §6.
- El servicio y pruebas se implementaron sólo en los archivos de §3; resultados detallados se registran en Entry 087.
- Servicio y suite ejecutados: 97 aserciones / 45 casos PASS; PHP syntax y `git diff --check` PASS. No se hizo commit, push, merge, deploy o integración.
- Sin DB, datos reales ni runtime invocation.
- Referencias normativas oficiales enumeradas en el contrato JL05 §13.
