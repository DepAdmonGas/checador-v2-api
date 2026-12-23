# CHECADOR-PROD-API-01 · 23 de diciembre de 2026

Base `codex/checador-final-20261229` en `963b670feead7feb2f9d53d0e15e9697c65260e8`. Objetivo de preparación para el 29 de diciembre. Paquete de instalación limpia de infraestructura, sin activación ni autorización de despliegue. Se mantiene SHADOW_MODE.

**Ensayo conjunto integral bloqueado.** Están verificados los 41 archivos instalables en MariaDB 10.11.19 aislada. Se requieren las definiciones definitivas de seis tablas y la entrega de dependencias por Portal3. Las comprobaciones de servidor y de ERP siguen pendientes sobre el destino. El instalador permite únicamente las dos etapas documentadas del subconjunto verificado.

## Reconciliación

El inventario de `admongas_portal` muestra 651 tablas, 53 de RH, 53 FK de RH y ningún objeto V2 ni trigger RH visible. Preproducción tiene 714 tablas, 115 de RH, 60 V2, 149 FK de RH y 37 triggers de RH. Esos totales describen bases distintas. Las cifras siguientes cuentan exclusivamente objetos que crea el paquete.

| Conjunto | Tablas | FK | Triggers | CHECK | Funciones |
|---|---:|---:|---:|---:|---:|
| BASE, 01–39 | 57 | 85 | 33 | 28 | 1 |
| Incremento REMOTE, 40–41 | 7 | 19 | 12 | 14 | 0 |
| Total instalable | 64 | 104 | 45 | 42 | 1 |

De las 62 tablas RH ausentes, 59 se atribuyen al API. Portal3 aporta el historial de adscripción. Periodicidad y confirmaciones de periodo, con seis triggers, quedan en el ámbito externo de Roles, pendiente de confirmar propietario. El candidato API no las consulta. El API agrega cuatro tablas de comparación paralela y siete de captura y fuentes ausentes de esa lista. El alcance funcional suma **70 tablas**, de las cuales 64 tienen DDL portable confirmado. De los 37 triggers inventariados, 31 corresponden al API. Se agregan dos de comparación y doce remotos.

`OBJECT_OWNERSHIP.tsv` identifica cada tabla, trigger y rutina del paquete, además de los padres y objetos externos conocidos. Las FK, índices y CHECK pertenecen a la tabla que los declara. `MIGRATION_MANIFEST.tsv` registra cada fuente del commit base, su SHA-256 y el del derivado. Las migraciones 40 y 41 conservan sus bytes y comentarios originales. No se promueve el script de auditoría con base fija. Se usa su equivalente portable.

## Bloqueo de dispositivos y administración

Los tres archivos de `review/` derivan de propuestas marcadas `DO_NOT_EXECUTE` en el manifiesto anterior. El inventario acredita nombres, motor y collation. No demuestra tipos, índices, expresiones generadas, restricciones ni equivalencia funcional. Sólo se compilan en el contenedor, después de validar el conjunto instalable.

- `op_rh_v2_device_link_tokens` y `op_rh_v2_device_biometric_grants` para vinculación y autorización del catálogo.
- `op_rh_v2_device_operation_requests` para sincronización, idempotencia y revisiones biométricas.
- `op_rh_v2_admin_pin`, `op_rh_v2_admin_pin_limit` y `op_rh_v2_admin_session` para el flujo administrativo.

`MISSING_DDL_READ_ONLY.sql` es la única extracción solicitada de preproducción. Obtiene seis SHOW CREATE TABLE y los metadatos de sus triggers. No extrae registros. El responsable deberá verificar visibilidad de metadatos, cotejar la salida con las propuestas, resolver diferencias y aprobar una nueva versión firmada del manifiesto antes de incorporarlas. No ejecutar `review/` en un entorno real.

## Uso

1. Verificar procedencia del archivo contra el commit entregado. Desde la raíz extraída, ejecutar `sha256sum --strict -c SHA256SUMS`. Las sumas detectan cambios accidentales. La autenticidad depende del commit de confianza.
2. Para reproducir las pruebas, usar `python3 run_isolated.py` con Python 3.9+, GNU coreutils, Podman rootless y la imagen local `docker.io/library/mariadb:10.11.19`. No descarga imágenes, publica puertos ni monta directorios del anfitrión. Ver `VALIDATION.md`.
3. Consultar `INSTALLATION_ORDER.md`, `PARTIAL_RECOVERY.md` y `REQUIRED_INITIAL_CONFIGURATION.md`. Nunca recorrer todos los SQL con un comodín. Los archivos de `tests/` son exclusivamente sintéticos.

No se incluyen cuentas, concesiones, semillas, revocación opcional, saneamiento histórico, actualizaciones de PHP, servicios ni datos operativos. Se incluye acceso temporal con vínculo de marcación, alertas, intentos, límites y control de frecuencia por el alcance solicitado, sin activar esos flujos.
