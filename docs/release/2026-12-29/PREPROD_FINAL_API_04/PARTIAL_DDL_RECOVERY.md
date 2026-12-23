# Recuperación de DDL parcial

Las migraciones de captura/completitud contienen varias sentencias DDL independientes. No hay transacción global, ledger de aplicación ni `IF NOT EXISTS` para reejecutar el archivo completo. En la prueba sintética, `2026_12_18_000001` modificó RAW a `id_dispositivo NULL`, luego falló al crear la tabla de operaciones porque faltaba la tabla Portal3 de identidad. El ALTER permaneció confirmado y la tabla de operaciones no existía.

## Ante un error

1. Detener esa secuencia de instalación y guardar texto/error, salida preflight, archivo exacto y SHA256. No hacer una segunda ejecución del archivo completo.
2. Ejecutar otra vez `PREPROD_PREFLIGHT_READ_ONLY.sql`. Comparar tipos, nulabilidad, tablas, columnas, índices, FKs, checks, charset/collation y triggers con la definición oficial.
3. No borrar tablas, columnas, políticas, evidencia, auditoría ni filas. No ejecutar los archivos `*_rollback.sql` sobre datos existentes.
4. Si solo se aplicó el primer `ALTER` de captura, esa nulabilidad es compatible con el objetivo; confirmar charset y que el índice/filas/triggers permanecen. Corregir primero el prerrequisito externo y preparar una continuación versionada que contenga únicamente objetos ausentes después de inspección del SQL. El propietario API debe revisar ese fragmento antes de aplicarlo.
5. Si un `CREATE TABLE`, `ALTER P1`, `ALTER P2` o trigger quedó parcial, marcar el destino como incompatible hasta completar una comparación por objeto. No crear un `IF NOT EXISTS` improvisado: ocultaría diferencias en objetos existentes.
6. Si ya hay escrituras de aplicación después del DDL parcial, mantener esos datos y diseñar una corrección hacia adelante. Un restore de respaldo requiere análisis y autorización aparte porque puede perder capturas/evidencia.
7. Ejecutar el postflight y volver a comparar los agregados de filas de RAW, P1 y P2 con la salida previa. Esos conteos no prueban igualdad fila por fila, pero cualquier diferencia bloquea el cierre y exige conciliación.

No hay rollback API portable para `2026_12_18_000001`. La reversión destructiva de `2026_12_22_000001` no se incluye como herramienta operativa. La restauración desde backup o una migración correctiva hacia adelante necesita revisión independiente.
