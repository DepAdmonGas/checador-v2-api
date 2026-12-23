# CHECADOR-PROD-API-02 · Paquete SQL portátil y validado · 23 de diciembre de 2026

Base de código `2b4e7d21c00d443df702441739794f5d127be59b`, rama `codex/checador-final-20261229`. La evidencia estructural adicional es `PLESK_API02.txt`, SHA-256 `af5cab8370086802e78862682809773de8402a0e4027a94b448f5f248b640144`.

## Alcance cerrado

| Ámbito | Tablas |
|---|---:|
| Inventario API identificado | 70 |
| Requeridas por el instalador API | 66 |
| BASE, incluidas las seis definiciones Plesk | 59 |
| REMOTE | 7 |
| Comparación diagnóstica fuera del instalador | 4 |
| Dependencias propietarias de Portal3 | 5 |

Las 40 migraciones BASE están numeradas `01–13` y `15–41`; las dos REMOTE son `42–43`. El paquete instala 66 tablas, 106 FK, 48 CHECK, 43 triggers, 480 entradas de índice y una rutina. Las cuatro tablas de comparación se distribuyen sólo en `diagnostics/`; la migración diagnóstica no forma parte del plan BASE ni REMOTE.

Las seis tablas de dispositivos, operaciones y PIN se cotejaron con los seis `SHOW CREATE TABLE` adjuntos. Se mantuvieron tipos, nulabilidad, expresiones generadas, claves, índices, checks y las seis FK explícitas con `RESTRICT`. Sólo se omitieron los contadores `AUTO_INCREMENT` observados en preproducción. Tres triggers defectuosos M06 se corrigieron en el DDL portable mediante `r.id`; la reparación independiente en preproducción conserva una guarda por evidencia y sigue separada del instalador limpio.

## Validación y operación

- `VALIDATION.md` registra la instalación completa en MariaDB 10.11.19 aislada, cotejo de seis tablas, 66 tablas obligatorias, comportamiento SQL, M06, ERP sintético y Portal3.
- `INSTALLATION_ORDER.md` describe las guardas, etapas, dependencias y orden exacto.
- `PORTAL3_INTEGRATION.md` entrega el contrato de tablas y aceptación conjunta del propietario de adscripción, identidad y autorizaciones.
- `M06_PREFLIGHT_READ_ONLY.sql` especifica la consulta mínima pendiente para completar el contexto original de triggers en preproducción.
- `SHA256SUMS` verifica integridad. Ejecutar `sha256sum --strict -c SHA256SUMS` desde esta carpeta.
- `python3 run_isolated.py` usa Podman rootless y MariaDB 10.11.19 sin red ni montajes del anfitrión. Sólo crea datos sintéticos dentro de un contenedor efímero.

La ejecución del paquete en un servidor requiere aprobación y ventana separadas. El modo por defecto del instalador sólo consulta. Este commit y paquete no ejecutan migraciones en Plesk, preproducción ni producción.
