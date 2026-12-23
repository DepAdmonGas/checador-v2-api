# Recuperación individual de M06

MariaDB confirma cada `CREATE OR REPLACE TRIGGER` por separado. No se usa `ROLLBACK` para revertir DDL. `CREATE OR REPLACE` sustituye cada trigger de forma atómica y mantiene esa protección durante el cambio; la reparación de los tres objetos no es una única transacción. El operador debe aislar escrituras de aplicación y administrativas sobre las tablas M06 durante la intervención.

## Interrupción durante el cambio

1. Detener la sesión de reparación y conservar la captura privada `CAPTURE_JSON` creada antes del primer DDL. No ejecutar otra vez el modo inicial `--apply`.
2. Obtener una nueva identidad de servidor y ejecutar el preflight por socket. Mantener aisladas las escrituras.
3. Clasificar cada trigger por su firma compuesta: `ORIGINAL`, `CORRECTED`, `ABSENT` o `DIVERGENT`.
4. Si hay sólo estados originales, corregidos o ausentes, usar `--recover-from CAPTURE_JSON`. La herramienta cambia únicamente los originales pendientes y recrea únicamente los ausentes a partir del cuerpo corregido comprobado. Los corregidos se dejan intactos.
5. Si los tres ya están corregidos, la herramienta informa `M06_ALREADY_COMPLETE` y no emite DDL.
6. Ante cualquier definición divergente, trigger competidor, cambio de identidad o captura inválida, detener la automatización. No sobrescribir ni eliminar el objeto encontrado. Comparar `SHOW CREATE TRIGGER` con la captura y solicitar una revisión específica.

La captura se crea con modo `0600`, mediante creación exclusiva, e incluye las tres definiciones originales completas, metadata y firmas compuestas. Si la captura no existe o no coincide con la evidencia aprobada, no se autoriza recuperación automática. No usar `DROP TRIGGER` generalizado. La herramienta no modifica tablas ni filas.

## Estados y criterio de avance

`ORIGINAL` significa coincidencia exacta con la evidencia aprobada. `CORRECTED` significa coincidencia exacta con la metadata original y el cuerpo de migración 37 corregido. `ABSENT` se puede recrear únicamente al usar una captura íntegra de esta intervención. `DIVERGENT` siempre detiene el procedimiento. Después de recuperar, volver a ejecutar `POSTFLIGHT_READ_ONLY.sql` y el preflight de sólo lectura de la herramienta.
