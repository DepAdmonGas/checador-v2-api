# FINAL-API-05 — cierre operativo Journey

Fecha de preparación: 2026-12-23. Rama base: `codex/checador-final-20261229` en `11ab2e76839cc42e1400e1ede130df6ff9d32357`.

Este paquete complementa FINAL-API-04. No cambia migraciones, contratos públicos, datos, gates ni servicios. La única corrección funcional es clasificar el preflight puro `J1_WINDOW_NOT_OPEN` como trabajo diferido del batch.

## Hallazgo A — ventana futura

La evaluación J1 marca `J1_WINDOW_NOT_OPEN` cuando la hora de ejecución todavía es anterior al borde inicial de la ventana ordinaria. La ventana existente, la zona horaria y las reglas de clasificación permanecen intactas. El batch anterior envolvía el preflight como `JOURNEY_EXECUTION_BATCH_PREFLIGHT`, lo emitía como `RETRY_NEXT_CYCLE` y devolvía `2`; systemd mostraba el código `2/INVALIDARGUMENT` aunque esa jornada solo necesitaba esperar.

Ahora el batch devuelve `WAITING_WINDOW` únicamente si el arreglo original de impedimentos contiene exactamente `J1_WINDOW_NOT_OPEN`. Si hay otro impedimento, datos adicionales no reconocidos, un error técnico o un fallo de integridad, conserva `RETRY_NEXT_CYCLE`/`BLOCKED` y el código de error existente. No se configura `SuccessExitStatus=2`.

El estado local del checkpoint cuenta las esperas de la pasada y mantiene `complete=false`; la siguiente reconciliación vuelve a descubrir y evaluar el mismo alcance. No se materializa turno, J1 ni J2 mientras el único resultado sea espera. Una vez abierta la ventana, la ejecución normal persiste el trabajo de forma idempotente. Los bloqueos ocurridos en páginas anteriores de la misma pasada siguen contribuyendo al código 2.

## Hallazgo B — incidencias históricas M11/M06

El recorrido de `AdministrativeEvaluationService::materializeActiveIncidenceApplicationsForShift()` corre dentro de la etapa que el batch denomina `automatic_lateness`, antes del clasificador automático. En una primera aplicación, el código valida la incidencia activa y su revisión actual, el contexto de jornada, el contrato M06 aplicable, la procedencia de creador/motivo/aprobador/localidad/política y finalmente la forma de `incidence_authorization_rules_json`. El `id_estacion=NULL` de una incidencia `WORKER` no invalida por sí solo la localidad: en el contrato legacy, el alcance canónico proviene de la política fijada y debe coincidir con la jornada. Para `WORKPLACE`, sí se exige el vínculo de localidad exacto.

La matriz sintética recreó cuatro casos, sin identificadores de personas reales:

| Caso sintético | Estado previo | Resultado observado |
| --- | --- | --- |
| Incidencia de vacaciones con política histórica sin reglas | Sin aplicación | Rechazo de primera aplicación por `INCIDENCE_AUTHORIZATION_RULES_INVALID`; no se crea aplicación. |
| Retardo autorizado con política histórica sin reglas | Sin aplicación | Igual rechazo; no se crea aplicación. |
| Retardo autorizado con reglas JSON válidas | Aplicación `APPLIED` existente | La aplicación existente se conserva y se devuelve; no se inserta otra. |
| Retardo autorizado con reglas JSON válidas | Aplicación `APPLIED` existente | Igual preservación de historial. |

Esta matriz ejercita la rama histórica sin tablas M06 activadas. No determina el resultado real en preproducción. Si M06 está activado y la revisión se creó a partir del primer marcador de activación, la falta de evidencia M06 se evalúa antes que la política y puede producir `INCIDENCE_AUTHORIZATION_EVIDENCE_REQUIRED`. Si la revisión es previa a la activación, puede seguir por el contrato legacy; una política sin reglas entonces produce `INCIDENCE_AUTHORIZATION_RULES_INVALID`, siempre que los predicados anteriores de creador, motivo, aprobador, localidad y vigencia sean válidos. La fecha de creación de revisión y la fecha de primera publicación M06 no están disponibles en la evidencia entregada, así que no se afirma una causa exacta de Plesk.

No se cambia código para aceptar políticas incompletas ni se crean aplicaciones/aprobaciones retrospectivas. Las aplicaciones históricas 3 y 4 se distinguen porque ya existen y, cuando la rama y procedencia son válidas, el código las preserva. El diagnóstico actualizado parte de maestros y revisiones con `LEFT JOIN` de aplicaciones y no necesita que haya una aplicación para incluir los casos.

## Hallazgo C — conflicto de salida tardía

`JourneyLateExitEligibility` decide sobre J1 guardado, el único segmento abierto elegible, la marcación RAW, sus estado/flags, reclamos J1 activos, J2 más reciente y jornadas vecinas. No consulta incidencias ni vacaciones. Por ello, que una fecha caiga dentro de una incidencia de vacaciones demuestra coincidencia temporal, no causalidad. La regresión aislada conservó los casos ambiguos de 2026-11-30 y 2026-12-02 sin reasignar RAW ni forzar pareos.

No hay evidencia entregada que identifique qué evento RAW, reclamo activo o jornada vecina produjo cada conflicto de Plesk. El SQL complementario muestra las filas que el operador autorizado debe comparar; no asigna por sí solo una causa al caso real.

## Instalación limpia y compatibilidad

- La corrección de espera solo cambia el batch. No agrega tablas ni requiere migración.
- En una instalación limpia, las jornadas futuras se difieren con código de salida 0 cuando su único impedimento es la ventana cerrada. Cualquier otro blocker o error técnico conserva el resultado de error.
- Las revisiones históricas sin JSON M11 completo son incompatibilidades de esos datos/políticas históricas. El código sigue rechazando la creación de efectos administrativos nuevos cuando la regla no puede comprobarse.
- Una instalación con M06 activo debe aportar evidencia M06 válida para revisiones nuevas. La falta de evidencia no se interpreta como autorización legacy.
- No se alteran BIOMETRIC_ONLY, REMOTE_ONLY, MIXED, roles, contratos de Portal3/Lector, Level 2, telemetría ni autenticación. Esta intervención no vuelve a certificar dispositivos físicos ni el E2E que depende de Portal3.

## Diagnósticos de solo lectura

1. En `INCIDENCE_PROVENANCE_READ_ONLY.sql`, reemplazar las tres variables `@diag_*` para un alcance autorizado. La consulta parte de maestro/revisión activa y conserva filas sin aplicación. `first_failure_if_legacy_m06_branch` es una clasificación condicional: antes de usarla debe conocerse el estado M06.
2. Ejecutar primero `PREPROD_PREFLIGHT_READ_ONLY.sql` del paquete FINAL-API-04. Solo si confirma el contrato M06 completo (tablas, columnas y guardas) ejecutar `INCIDENCE_M06_ACTIVATION_READ_ONLY.sql`. El inventario parcial de tablas de la primera consulta es orientativo, no sustituye al preflight. El resultado distingue ausencia de activación, revisión preactivación y evidencia exigible; evidencia presente aún requiere validar todos sus vínculos/guardas M06.
3. Para J1, completar las variables de `J1_LATE_EXIT_CONFLICT_READ_ONLY.sql`. Comparar segmento abierto, borde ordinario +4h, candidatos RAW, reclamos activos y jornadas cercanas. Para turnos segmentados, inspeccionar los límites por segmento del payload indicado; no declarar competidor por el intervalo agregado únicamente.

Las consultas solo hacen `SET` de variables de sesión, `START TRANSACTION READ ONLY`, `SELECT` y `ROLLBACK`. No muestran nombres, motivos textuales, credenciales, headers, UUID de RAW ni secretos. No deben usarse para inferir que una marcación tiene evidencia cuando la fila fuente no está presente.

## Verificación

- MariaDB disponible en el entorno: `11.8.8-MariaDB`; MariaDB 10.11 no está instalado y no se modificó infraestructura.
- El fixture M11 y los nuevos escenarios batch se ejecutaron en instancia temporal aislada con socket privado y networking deshabilitado; el runner confirmó cleanup. Los escenarios incluyen dos localidades y zonas horarias (`UTC` y `America/Mexico_City`), turno nocturno UTC que cruza medianoche, lote solo futuro, lote mixto, apertura posterior, checkpoint y replay.
- Los diagnósticos SQL nuevos se parsean/ejecutan contra esquema sintético compatible, incluyendo stubs M06 solo de prueba. Esto valida forma SQL, no existencia de M06 en preproducción.
- El E2E de captura remota que intenta acceder a `../Portal3` no se ejecutó: esa ruta queda fuera del alcance. Sí pasaron las pruebas API de migraciones y captura remota en el harness aislado del repositorio API.
- No se consultaron Plesk, producción, preproducción ni servicios reales.

## Estado de liberación

`READY_FOR_PREPROD`: sí para integración/canary de código de API, sujeto a ejecutar los diagnósticos históricos de solo lectura antes de afirmar que los errores M11 del histórico quedaron resueltos. No hay migraciones FINAL-API-05. Un rechazo administrativo real seguirá devolviendo código 2 hasta que Portal3 confirme su procedencia mediante el flujo autorizado y sin reconstruir evidencia.

Siguiente acción del operador: ejecutar primero `PREPROD_PREFLIGHT_READ_ONLY.sql` del paquete FINAL-API-04 en la sesión preproducción autorizada; después ejecutar la consulta de incidencias para cada alcance investigado y la proyección M06 solo si el preflight confirma el esquema. Ejecutar el SQL J1 para cada fecha afectada. Conservar solo las banderas e IDs necesarios, reconciliar la evidencia con Portal3 por su flujo autorizado y luego validar el candidato API en preproducción, sin cambio de systemd ni migración adicional.
