# Validación

## Revisión estática

- `JourneyEnvironmentProfile::isPreparedProduction()` acepta la DB exacta `admongas_portal`.
- La política root rechaza cualquier otra DB antes de abrir conexión.
- PREPROD mantiene su perfil/base/usuario/socket propios.
- Los gates de production single/batch/remote siguen siendo independientes y cerrados por defecto.
- El wrapper no usa `source`, no pasa secretos en argv y no implementa un lock propio; usa los locks del runtime.

## Matriz requerida (24)

| # | Caso | Estado y evidencia |
|---:|---|---|
| 1 | Perfil PREPROD autorizado | PASS: perfil/preparación y guardas 18/18 + 17/17 |
| 2 | Producción desactivada por defecto | PASS: CLI gates de single, batch y remote-source; config/policy examples cerrados |
| 3 | Política productiva autorizada en fixture | PARCIAL: profile shape e identidad sintética pasan; no se sintetizó ni autorizó `/etc` y no se llamó a `connectProduction()` |
| 4 | Base cruzada | PASS: helper rechaza PREPROD y nombre ajeno; dos DB lógicas instaladas sin cruce |
| 5 | Identidad SQL incorrecta | PASS: db, account, host, socket, datadir, server_id, port y TCP rechazados |
| 6 | Cuenta SQL incorrecta | PASS: principal inválido se rechaza antes de conexión |
| 7 | Esquema incompleto | PASS: firmas P02 exactas y drift sintético rechazado |
| 8 | Configuración ausente | PASS: CLI devuelve `INVALID_CONFIG_PERMISSIONS`, exit 2, sin abrir DB |
| 9 | Dry-run sin escrituras | PASS: ramas de preview/checkpoint y regresión sintética F02 |
| 10 | Batch sintético con autorización de test | PASS: F02/M06/M11 aislado; no valida autorización de producción real |
| 11 | Checkpoints independientes | PASS: claves de scope/mode y lock flock multiproceso local |
| 12 | Independencia PREPROD/production | PASS: dos schemas con los nombres canónicos, cada uno 66 tablas y sentinel independiente |
| 13 | Concurrencia SQL incompatible | PASS: T14a rechazó el segundo checkpoint y mantuvo cero filas hasta reanudar A; luego A persistió Level 2/J1/J2. T14b rechazó B con `JOURNEY_EXECUTION_LOCK`, A persistió, el siguiente ciclo reusó la misma evaluación y quedaron exactamente 1 shift/1 J1/1 J2/1 Level 2; lock libre |
| 14 | Recuperación/interrupción | PASS: T11 mató la conexión después del commit de Level 2, conservó una sola evaluación, liberó el lock y el siguiente ciclo persistió J1/J2 una vez; replay posterior fue idempotente. T12/T13 recuperó tras conexión cortada y mantuvo history/readback estable |
| 15 | Idempotencia | PASS: P02/M06 replay, F02 repetición y checkpoint replay unitario |
| 16 | Jornada completa | PASS: F02/M11 y batch sintético, J1/J2/evaluación administrativa |
| 17 | Jornada incompleta | PASS: bloqueos pendientes, DAY_OFF/J1/J2 incompleto y no escritura retroactiva |
| 18 | Marcación offline | PASS: ambigüedad persistida y bloqueo conservador en regresión F02 |
| 19 | Marcación remota | PARCIAL: gates/contrato DDL probados; E2E Portal3 omitido porque la instrucción prohíbe acceder a Portal3 |
| 20 | Activación de fuente sin duplicar otra | PARCIAL: política/gates y esquema probados; E2E de propietario Portal3 omitido por la misma restricción |
| 21 | M06 y M11 | PASS: runner F02/M06 34 PASS; runner P02 de M06 y 66 tablas PASS |
| 22 | Sin secretos en logs | PASS: diagnóstico CLI excluye mensaje/SQL; comandos sólo usan fixtures sintéticos |
| 23 | Guardas PREPROD preservadas | PASS: profile, exact DB, account/socket e identidad PREPROD conservados |
| 24 | Integridad y espera normal | PASS: `v2_journey_batch_future_window_mariadb_tests.php` valida espera sin escrituras, ejecución al cerrar ventana y replay idempotente; T12/T13 conserva el blocker de persistencia interrumpida |

## Causa y ajuste de T14

T14a/T14b y T11 construían evidencia de una ventana cerrada del día anterior, pero llamaban a `registrarGeneracion()`, que registra la generación con la hora actual. Level 2 correctamente no atribuyó esa generación hacia atrás y devolvió `DISPOSITIVOS_RELEVANTES_DESCONOCIDOS`; por eso no existía una decisión persistida y el guard devolvía `BATCH_LEVEL2_DECISION_NOT_PERSISTED`. El arreglo fue exclusivo de fixtures: las filas sintéticas de generación/estación preceden la ventana evaluada. No se cambió el runtime, algoritmo ni migración.

Los únicos servicios/base empleados fueron contenedores MariaDB 10.11.19 rootless, red deshabilitada y fixtures sintéticos. No se conectó a Plesk, Portal3 ni bases reales.
