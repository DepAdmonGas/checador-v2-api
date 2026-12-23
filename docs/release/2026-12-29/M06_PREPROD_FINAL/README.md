# CHECADOR-M06-PREPROD-FINAL

Paquete independiente para reparar tres referencias de alias defectuosas en triggers M06 de `bd_admongas_v2_preprod`. El instalador congelado PRODUCTION_API_02 y sus migraciones no se modifican.

## Evidencia privada

`M06_PREPROD_EVIDENCE.json` contiene metadata y cuerpos de triggers de un ambiente específico. Su SHA-256 aprobado es `d93684bdaaf5f6b77e314ccdba534b43c7e51a7200d5c0192f3870cc0b11c1f9`. No se versiona en Git. El tar de transferencia privada incluye ese JSON y un `SHA256SUMS` completo. El commit local contiene sólo código, SQL, referencia de migración y pruebas sin la captura de infraestructura.

El instalador verifica además cada `SHA2(ACTION_STATEMENT,256)`, la firma compuesta de metadata, el cuerpo original y su correspondencia exacta con la migración 37 corregida. No considera la evidencia adjunta sustituto del preflight en vivo inmediatamente anterior a cualquier DDL.

## Preflight de sólo lectura

Dependencias de ejecución: Python 3.9 o superior, cliente `mariadb` con conexión local por socket y permiso de lectura completa de metadata. El comando no usa TCP, contraseña, `MYSQL_PWD` ni modifica objetos:

```sh
python3 repair_m06.py --hostname "$DB_HOSTNAME" --server-id "$DB_SERVER_ID" --socket "$DB_SOCKET" --account "$DB_ACCOUNT"
```

Los valores se obtienen de inventario autorizado y del operador de base; este paquete no los adivina. La cuenta tiene formato `usuario@host`. La salida debe indicar `M06_PREFLIGHT=ORIGINALS_READY`; `ALREADY_COMPLETE` indica que los tres cuerpos ya están corregidos. Divergencia, objetos ausentes, triggers competidores, base distinta, cambio de cuenta, collation o versión detienen la intervención.

Como revisión visual read-only, `PREFLIGHT_READ_ONLY.sql` devuelve identidad, PK, metadata, hashes SHA2 y `SHOW CREATE TRIGGER`. El resultado contiene cuerpos de código institucional y debe conservarse en ubicación privada.

## Ejecución supervisada posterior

No se ejecuta desde este paquete. Para una intervención aprobada por separado, el operador aísla escrituras sobre las tres tablas y prepara una carpeta privada de captura con modo `0700`. El modo `--apply` exige terminal, identidad exacta, las tres firmas originales, cero triggers competidores y aceptación de la frase completa. Antes del primer DDL guarda los tres `SHOW CREATE TRIGGER` con modo `0600` y revalida el estado.

```sh
install -d -m 700 "$M06_PRIVATE_DIR"
python3 repair_m06.py --hostname "$DB_HOSTNAME" --server-id "$DB_SERVER_ID" --socket "$DB_SOCKET" --account "$DB_ACCOUNT" --apply "$M06_PRIVATE_DIR/M06_PREPROD_CAPTURE.json"
```

`--recover-from CAPTURE_JSON` continúa únicamente estados originales/corregidos/ausentes registrados por una captura válida. Un trigger divergente detiene la recuperación. Si los tres ya están corregidos, la repetición devuelve `M06_ALREADY_COMPLETE` y no emite DDL. Véase `RECOVERY_PROCEDURE.md`.

La reparación reemplaza un trigger por sentencia mediante `CREATE OR REPLACE`, preserva DEFINER y contexto SQL, y no modifica filas ni tablas. La captura documenta la recuperación si MariaDB confirma sólo una parte; `ROLLBACK` no revierte DDL.

## Pruebas

`python3 test_isolated.py` requiere Podman rootless y la imagen local MariaDB 10.11.19. Usa `--network=none`, `--skip-networking`, sin montajes del anfitrión y datos sintéticos. Para ejecutar esa prueba se necesita el JSON privado junto al paquete. No contacta Plesk, Portal3 ni bases operativas.
