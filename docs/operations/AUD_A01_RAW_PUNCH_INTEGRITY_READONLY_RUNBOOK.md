# AUD-A01 — Verificador de integridad de marcaciones (solo lectura)

## Estado

Implementación local para revisión. No está publicada ni instalada. No ejecutar contra PREPROD hasta aprobar el mecanismo de secretos para CLI y la instalación privada.

El programa reutiliza `PunchEventIntegrityService::verify()` y su canonicalización V1 sin cambios. La salida es agregada: no incluye UUID, trabajador, timestamps de marcación, sello ni valores de claves.

## Configuración y alcance

- Perfil `preprod`: permite únicamente `DATABASE() = bd_admongas_v2_preprod` y el usuario efectivo `checador_motor_preprod`.
- Perfil `isolated-test`: permite únicamente la base sintética `aud_a01_verify_fixture` y el usuario sintético `jlverify_test`.
- El programa rechaza otros perfiles, bases o identidades SQL efectivas. En `preprod` se acepta MariaDB 10.11.x.
- Lee toda `op_rh_v2_marcaciones_crudas` dentro de una transacción InnoDB `REPEATABLE READ`, `WITH CONSISTENT SNAPSHOT, READ ONLY`. Cuenta y recorre las filas en esa misma transacción, y comprueba la reconciliación antes del resultado.
- No hace DML, no usa bloqueos explícitos y no exporta filas. `DATABASE_WRITES` sólo se reporta como no realizado después de confirmar la transacción de solo lectura.
- Los conteos de referencias de clave identifican los `integrity_key_id` observados; nunca se muestran los secretos.

## Configuración criptográfica CLI

La implementación existente usa `RAW_PUNCH_KEY_RING` desde el entorno PHP. No se encontró un cargador central compartido ni evidencia de que el entorno de PHP-FPM esté disponible para PHP CLI. El verificador no copia, busca, imprime ni crea una segunda fuente de secretos. Si `RAW_PUNCH_KEY_RING` no llega al CLI, informa `NOT_CONFIGURED`, clasifica las filas selladas como `UNVERIFIABLE` y termina con código 20.

**Bloqueo antes de Plesk:** Infraestructura debe confirmar o aprobar un mecanismo de inyección de secretos CLI de solo lectura que entregue el KeyRing histórico y la configuración DB al usuario `checador_motor_preprod`, sin exponer valores en comandos, shell history, archivos temporales o salida. No se debe exportar el entorno de PHP-FPM ni usar credenciales administrativas. Si se aprueba un `EnvironmentFile`, debe ser un archivo final, con propietario root, modo `0600`, mantenido por el mecanismo institucional de secretos; no debe generarse como archivo temporal ni escribirse su contenido en la bitácora de comandos. El proceso sólo debe recibir las variables al ejecutarse.

El indicador `CLI_MANDATORY_INTEGRITY_CONFIGURATION` refleja exclusivamente `RAW_PUNCH_INTEGRITY_MANDATORY` del proceso CLI; no prueba el valor de PHP-FPM. El valor confirmado por el propietario para FPM se mantiene como evidencia externa y no se infiere.

## Instalación privada propuesta (no ejecutada)

Instalar el script fuera de `httpdocs` bajo una carpeta privada de release, conservando el archivo del servicio criptográfico de la misma versión aprobada:

```sh
install -d -o root -g checador_motor_preprod -m 0750 \
  /var/www/vhosts/<dominio>/private/checador-v2-integrity/scripts \
  /var/www/vhosts/<dominio>/private/checador-v2-integrity/modelo/v2
install -o root -g checador_motor_preprod -m 0550 \
  scripts/verify_raw_punch_integrity_readonly.php \
  /var/www/vhosts/<dominio>/private/checador-v2-integrity/scripts/
install -o root -g checador_motor_preprod -m 0440 \
  modelo/v2/PunchEventIntegrityService.php \
  /var/www/vhosts/<dominio>/private/checador-v2-integrity/modelo/v2/
```

Las rutas son una plantilla; confirmar el usuario/grupo y la estructura real de Plesk antes de instalar. Registrar SHA-256 de ambos archivos contra el artefacto aprobado. La carpeta no debe estar bajo el document root y no debe servirse por Nginx/Apache.

## Ejecución propuesta (no ejecutada)

Una vez aprobado el mecanismo de secretos CLI y la ruta privada, el comando no contiene valores secretos:

```sh
sudo systemd-run --wait --pipe --collect \
  --uid=checador_motor_preprod \
  --property=EnvironmentFile=/etc/checador/preprod-integrity-verify.env \
  /usr/bin/php \
  /var/www/vhosts/<dominio>/private/checador-v2-integrity/scripts/verify_raw_punch_integrity_readonly.php \
  --profile=preprod
```

La ruta `/etc/checador/preprod-integrity-verify.env` es sólo una propuesta que requiere aprobación de Infraestructura. No crearla ni llenarla durante esta actividad. El comando sólo se propone para ejecución por el propietario después de aprobación; este trabajo no autoriza la consulta real.

## Salida y códigos

La salida enumera los campos descritos en AUD-A01-VERIFY. Códigos: `0` completo y todas las filas válidas; `10` completo con hallazgos; `20` configuración/identidad/KeyRing no disponible o inválido; `30` conexión o lectura SQL fallida; `40` snapshot, reconciliación o verificación incompleta. La salida normal no identifica filas inválidas individualmente; cualquier investigación por fila requiere una autorización separada y un alcance mínimo.

## Pruebas sintéticas

Ejecutar únicamente el runner que crea su propia instancia desechable, socket privado, sin red y directorio temporal:

```sh
bash tests/run_v2_raw_punch_integrity_readonly_tests.sh
```

El runner elimina la instancia y sus datos al salir. No requiere ni lee las variables de conexión de PREPROD. No ejecuta el verificador con el perfil `preprod`.
