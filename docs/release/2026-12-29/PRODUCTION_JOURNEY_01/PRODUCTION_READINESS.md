# Readiness productivo

## Decisión

El runtime local ya contiene una ruta productiva independiente: exige perfil explícito, política protegida de root, huella host, transporte Unix socket, cuenta SQL, identidad de MariaDB, scope de estaciones, gates de ejecución y checkpoint propio. No necesita una arquitectura nueva. Se corrigió el hueco de alcance por el que el nombre de base de producción sólo se validaba por sintaxis: la configuración y la política ahora deben identificar exactamente `admongas_portal`.

El bundle de instalación queda preparado pero no activado. La versión actualmente desplegada reportada en Plesk no incluye este endurecimiento local; el pin debe llegar al API instalado antes de autorizar una ejecución productiva. Este paquete no hace push ni despliegue.

## Estado por requisito

| Requisito | Resultado local |
|---|---|
| DB exacta | `admongas_portal`; se rechazan PREPROD y cualquier nombre distinto |
| Identidad | Host fingerprint y `DATABASE()`, `CURRENT_USER()`, `@@hostname`, `@@socket`, `@@datadir`, `@@server_id`, `@@port` comparados con política root |
| Cuenta | SQL account debe ser `usuario@localhost`; el nombre final se propone como `checador_journey_prod` y debe crearse con grants mínimos |
| Esquema | Requiere las 66 tablas de PRODUCTION_API_02; este paquete no instala migraciones |
| Gates | JSON y environment file de ejemplo mantienen ejecución/batch/remote en `false`/`0` |
| Estado | Checkpoint de producción bajo `/var/lib/checador/journey-prod`, distinto de PREPROD |
| Concurrencia | Lock privado de checkpoint y named lock de Journey por trabajador/estación/fecha |
| Logs | Unidad systemd separada en journal. Restringir lectura del journal a operadores autorizados; el runtime puede escribir IDs y fechas de alcance, nunca DB_PASS ni Authorization |

No se conocen todavía los valores efectivos de `@@hostname`, socket, datadir, server_id, UID dedicado, estaciones autorizadas ni grants en el servidor. Se obtienen con el procedimiento READ ONLY de `REQUIRED_CONFIGURATION.md`; no se rellenan desde el ejemplo.

## Resultado operacional

- Preparar archivos/unit deshabilitados: sí, una vez que existan el usuario/grupo dedicados y el API actualizado.
- Activar timer o habilitar writes: no autorizado por este paquete.
- DDL/migraciones: fuera del alcance; usar PRODUCTION_API_02 en una autorización independiente.
