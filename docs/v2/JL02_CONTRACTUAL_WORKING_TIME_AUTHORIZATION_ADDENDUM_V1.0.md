# ADMON GAS — JL02
# Addendum de autorización complementaria para implementación aislada V1.0

**Estado:** APROBADO POR EL PROPIETARIO PARA IMPLEMENTACIÓN AISLADA Y PRUEBAS JL02.
**Fecha de aprobación:** 2026-12-07; registro canónico en Activity Ledger Entry 089.
**Contrato relacionado:** `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_CONTRACT_V1.0.md`
**Architecture Freeze V1.0:** permanece intacto; `IMPLEMENTATION_AUTHORIZED: NO` global.

## 1. Propósito

Registrar la autorización limitada aprobada literalmente por el propietario para implementar JL02 como servicio puro e independiente y sus pruebas. Este addendum acompaña al Freeze; no lo modifica, reemplaza ni otorga permiso general para trabajo del Checador.

El propietario aprobó el texto exacto de §4 el 2026-12-07. La aprobación no amplía el alcance del texto ni elimina sus restricciones.

## 2. Alcance permitido al aprobarse

Sólo servicio determinista sin DB/persistencia/integración operativa y pruebas técnicas independientes contra snapshots sintéticos explícitos, limitado a los cuatro archivos que se enumeran abajo. Las reglas pendientes de §11 del contrato siguen sin implementar, incluso si el addendum se aprueba.

Esta autorización no incluye consultar contratos o datos personales reales, extraer texto de documentos, fijar autoridad institucional de fuentes, crear endpoint/adapter, crear tablas o migraciones, ni conectar JL02 con JL01/JL03/JL04/JL05/JL06.

## 3. Allowlist exacta de implementación futura

1. `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_CONTRACT_V1.0.md`
2. `docs/v2/JL02_CONTRACTUAL_WORKING_TIME_AUTHORIZATION_ADDENDUM_V1.0.md`
3. `modelo/v2/labor/LaborContractualWorkingTimeService.php`
4. `tests/v2_labor_contractual_working_time_tests.php`

Las únicas actualizaciones documentales adicionales que podría requerir el procedimiento canónico serían las estrictamente indispensables para anotar esta aprobación y sus pruebas en Activity Ledger, Current Status, Delivery Roadmap y API Changelog. No son autorización para modificar otros módulos o cerrar actividades sin evidencia.

## 4. Texto literal de autorización propuesto

El propietario aprobó expresamente el siguiente texto literal el 2026-12-07. Se conserva sin cambios:

> I authorize implementation of the independent JL02 contractual working-time component, limited exclusively to the four files listed in §3, on branch `feature/jl02-contractual-working-time` in `/tmp/checador-v2-api-jl02`, based on commit `657bb151cc4a0142a38d99c1914baa8d41c302ee`. This authorization applies only to a pure deterministic `LaborContractualWorkingTimeService` and its isolated technical tests using explicit synthetic snapshots. It does not modify or supersede Architecture Freeze V1.0, whose global `IMPLEMENTATION_AUTHORIZED` value remains `NO` for all other Checador work. It authorizes no runtime invocation, operational integration, database access or persistence, real data, personal or employment-contract documents, salaries, payroll calculation, tables, migrations, JL01/JL03/JL04/JL05/JL06 changes or adapters, M11, J1, J2, M06, processor, API operational code, Portal3, Asistencia semanal, Lector, deployment, commit, push, or merge. No institutional source, employer identity, or individual contract value is assumed; absent or disputed values remain `UNKNOWN`, `PARTIAL`, or `CONFLICTED`. Pending legal interpretations in JL02 remain unimplemented. Approval is limited to the four JL02 files and does not authorize operational integration or publication.

## 5. Aprobación y gates

- **Contrato JL02:** aprobado para implementación aislada en el alcance descrito.
- **Texto literal de §4:** aprobado expresamente por el propietario el 2026-12-07; registrado en Activity Ledger Entry 089.
- **Architecture Freeze companion authorization:** satisfecha sólo para los cuatro archivos de §3; Freeze global continúa `IMPLEMENTATION_AUTHORIZED: NO`.
- **Código/servicio/pruebas:** autorizado sólo como servicio puro y pruebas con snapshots sintéticos explícitos; suite PASS (53 aserciones / 28 casos), PHP lint y `git diff --check` PASS.
- **Publicación de rama:** requeriría autorización separada. Este texto no autoriza commit, push, merge ni despliegue.
- **Integración operativa:** no autorizada; requiere un contrato de consumidor y aprobación independiente.

## 6. Trazabilidad y límites

La autorización no cambia el SHA-256 de Architecture Freeze, ni modifica retroactivamente contratos, declara aceptación sin evidencia o altera status global del trabajo operativo. Los conflictos de fuente y reglas jurídicas pendientes permanecen visibles; el servicio no puede emitir cumplimiento legal o inferir contrato desde horarios.

La implementación y pruebas aisladas se limitan a los cuatro archivos de §3. No se usarán datos reales, documentos laborales reales, bases de datos, salarios o nómina. No se modifican JL01, JL04, JL05 u otros módulos; no hay integración operativa autorizada.
