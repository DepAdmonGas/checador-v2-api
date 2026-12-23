# Excepción arquitectónica acotada — CHECADOR-REMOTE-18

**Aprobó:** propietario del proyecto, mediante CHECADOR-REMOTE-18 y CHECADOR-REMOTE-18A<br>
**Fecha:** 2026-12-22<br>
**Estado:** `CLOSED_VERIFIED_LOCAL`; no despliegue ni activación operativa

## Decisión

Se autoriza exclusivamente en el API local:

- reconciliar el estado documental de P1/P2 y la procedencia del hash del Activity Ledger;
- publicar la revisión contractual P1 V1.2 / algoritmo `v2.5-p1-v12` para fronteras compartidas WORK/BREAK/WORK;
- usar el almacenamiento P1 existente y adaptar J2 únicamente para consumo break-aware `v2.4-p2.1`;
- ejecutar validación funcional en MariaDB desechable, con fixtures sintéticos.

El Architecture Freeze V1.0 permanece intacto. `IMPLEMENTATION_AUTHORIZED: NO` sigue representando el estado global; esta excepción solo autoriza el objetivo descrito aquí. El algoritmo nuevo no se conecta al HTTP, al batch programado ni a ningún proceso automático y no se aplica a datos reales.

## Evaluación de impacto previa a implementación

- **API:** los consumidores son `JourneyPairingService`, el orquestador `JourneySharedExecutionService`, J2 (`JourneyCalculationService`) y los lectores persistidos. La versión se seleccionará explícitamente en el servicio; los llamadores existentes conservan su selección. El lector actual ya obtiene referencias RAW y horas por ordinal de segmento.
- **Lector:** no se encontraron referencias al contrato P1, a las tablas P1 ni a sus nombres de algoritmo en el checkout consultado; la captura física sigue enviando eventos RAW sin interpretar sus roles. No requiere cambios ni rebuild.
- **Portal3/Telegram:** fuera de alcance; ningún archivo se modifica. La procedencia remota permanece en RAW.
- **Persistencia:** el modelo P1 existente permite las referencias compartidas en la fila de BREAK y conserva unicidad de asociación por RAW. Se verifica con MariaDB desechable; no se ejecuta migración.
- **Legacy/nómina:** sin cambios. P1/J2 permanecen derivados y no escriben `op_rh_personal_asistencia` ni nómina.
- **Seguridad:** HMAC, autenticación, autorización, Level2 físico, inmutabilidad RAW y gates de escritura permanecen sin cambios.

## Cierre de la excepción

La excepción quedó verificada localmente el 2026-12-22. Pasaron 29 casos puros P1, la integración de cuatro marcaciones sobre MariaDB 10.11.19 aislada (P1 V1.2, P2 `v2.4-p2.1`, idempotencia, RAW inmutable y lector HTTP), el caso de descanso (34/34), la captura remota (16/16) y el cálculo P2 focalizado. La evidencia de completitud siguió `UNKNOWN` y los resultados conservaron `PENDING_SYNC_COMPLETION` / `PENDING_SYNC`.

El cierre no autoriza producción, preproducción, procesamiento automático, selección HTTP de V1.2, cambio de política, ni REMOTE-19. `IMPLEMENTATION_AUTHORIZED: NO` permanece vigente como control global; esta excepción es específica de REMOTE-18.
