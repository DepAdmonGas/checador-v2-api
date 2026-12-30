# Esmegas · instalación inicial del lector · estación 6

30 de diciembre de 2026. Procedimiento para revisión del operador. El inventario vacío proviene del reporte de Portal3. La ejecución operativa empieza cuando el operador confirme el esquema, la autoridad de alta y el despliegue efectivo.

## DEVICE_IDENTITY_CANONICAL_PROPOSAL

Adoptar `uuid_dispositivo` como identidad externa permanente y conservar `id` como PK y formato de compatibilidad de Device Auth. El operador registra una vez un UUID v4 minúsculo con un identificador de cambio estable y los suministra al CLI. Mantener el ID numérico decimal en el encabezado del Lector Windows 2.3.2. Guardar el UUID recibido y enviarlo literalmente al registrar la generación. La generación Level 2 es independiente. Windows la crea y persiste junto con la cola y secuencias. Guardar también el ID numérico y UUID devueltos por vinculación.

## NUMERIC_ID_COMPATIBILITY y UUID_COMPATIBILITY

`DispositivoV2::autenticarCredencial()` recorta el encabezado y resuelve por PK cuando coincide con `^[1-9][0-9]*$`. Rechaza cadenas exclusivamente numéricas con ceros iniciales o cero. Para los demás identificadores consulta `uuid_dispositivo`. Las dos ramas verifican que la clave pertenezca al mismo dispositivo, el dispositivo esté activo, la credencial sea vigente y bcrypt valide el secreto. En generación y en los payloads que incluyan UUID, usar literalmente el UUID canónico devuelto. Esa comparación es estricta en PHP aunque la collation SQL pueda admitir variantes.

| Rutas de Windows | Resultado por inspección del candidato |
|---|---|
| `GET /api/v2/devices/context`, `POST /api/v2/devices/generations`, `POST /api/v2/devices/telemetry` | Aceptan ambos encabezados con la misma credencial. Generación exige que `device_uuid` en el JSON coincida. Telemetría comprueba ese campo si viene. |
| `POST /api/v2/punch-events` | Acepta ambos. Si el cuerpo incluye `device_uuid` o `id_dispositivo`, cada uno debe coincidir con su campo autenticado. Usar `external_worker_reference` en el cable. |
| `POST /api/v2/devices/station/identities/synchronize`, `GET /api/v2/devices/station/biometric-roster` | Ambos. Identidades exige su gate y grant. Catálogo autónomo exige el gate de grant y permiso vigente. |
| `POST /api/v2/devices/station/admin-sessions/{redeem,validate,close}`, `GET /api/v2/devices/station/admin-workers`, `GET /api/v2/devices/station/admin-workers/{ref}/biometric-status`, `POST /api/v2/devices/station/admin-workers/{ref}/biometric-enrollments` | Ambos. Agregan los controles propios de permiso, sesión y gates. |
| `GET /api/v2/device/workers/{ref}/entry-window`, `POST /api/v2/device/access-audits`, acceso temporal de dispositivo | Ambos. La validación del PIN de trabajador es un flujo separado. |
| `POST /api/v2/devices/link` | Usa el código de Portal3 en JSON, previo a Device Auth. |

El documento de ingesta llama UUID a `X-Device-Id` y el handoff Level 2 pide decimal. La implementación común permite ambas variantes. La auditoría del instalador confirma el encabezado numérico. Este trabajo conserva ambos formatos admitidos por Device Auth.

## INTERLOMAS_PROVISIONING_EVIDENCE

El [runbook histórico de Interlomas](interlomas-selective-reset-20261202/05_INTERLOMAS_LECTOR_RESET_RUNBOOK.md) conserva un dispositivo preexistente, sus credenciales y el historial. El commit `aec7f1d` y [el provisionador de identidades](../../scripts/provision_initial_device_identities.php) acotan el alta de identidad **de trabajador** al dispositivo 2, estación física 1, en preproducción. El historial revisado no acredita el escritor que creó la fila maestra de Interlomas. Los INSERT de fixtures son evidencia de esquema.

## DEVICE_MASTER_SCHEMA

La [migración base](../../migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql) define InnoDB, `id INT AUTO_INCREMENT PRIMARY KEY`, `uuid_dispositivo VARCHAR(64) NOT NULL UNIQUE`, `id_estacion INT NOT NULL` indexado, `nombre VARCHAR(100) NOT NULL`, `timezone VARCHAR(50)`, `estado TINYINT(1)` y `creado_at DATETIME`. La collation del UUID base es `utf8mb4_unicode_ci`. El índice de estación permite varios dispositivos. El DDL base carece de FK en el maestro hacia estación. La validación institucional debe resolver `tb_estaciones.id → numlista → op_rh_localidades.id` de forma única, con `estatus=0` en la estación física. Para Level 2 verificar también un intervalo vigente y sin solapamientos en `op_rh_v2_dispositivo_estacion_historial`. Registrar una generación no crea ese intervalo.

## DEVICE_PROVISIONING_PROCEDURE

1. Administrador API y Silvino comprueban el catálogo y el inventario con el SQL adjunto. Confirmar que el ID **físico** 6 corresponde a Esmegas, que el puente tiene cardinalidad uno en ambos sentidos y que nombre, zona IANA y dispositivo real están aprobados. Revisar los prerrequisitos SQL y el SHA antes de habilitar el flujo.
2. Desde el checkout administrativo aprobado, usar el CLI de la sección de comandos. Registrar antes el UUID v4 minúsculo y el número de cambio en el ticket; conservar ambos para todos los reintentos. Usar el nombre del equipo y la zona IANA revisados. El actor es el responsable institucional activo en `tb_usuarios`, y la cuenta SQL debe pertenecer al operador autorizado. El CLI registra ambos.
3. Tras una simulación `WOULD_CREATE` y la autorización productiva, aplicar con los mismos parámetros, opt-in explícito y confirmación exacta. El CLI serializa altas, bloquea y valida estación/dispositivo, guarda maestro, primer intervalo y auditoría en una transacción, y verifica las tres filas antes de confirmar. Una repetición exacta devuelve `ALREADY_PROVISIONED` con el mismo ID. Un estado diferente, otra asignación o un equipo preexistente detienen el alta.
4. Comprobar persistencia desde una conexión nueva con el mismo `--dry-run` y el SQL adjunto. Antes del primer canje debe verse un dispositivo activo, un intervalo vigente de estación 6 y cero credenciales y permisos biométricos. La cuenta CLI requiere `SELECT` de catálogos, maestro, historial y auditoría, e `INSERT` solo sobre esas tres tablas de alta. Verificar por separado los permisos requeridos para los bloqueos en la versión efectiva de MariaDB. La cuenta de runtime del lector no requiere acceso a la auditoría de alta.
5. Portal3 emite el código para ese dispositivo activo con operador humano y alcance Esmegas. En la compilación Windows aprobada, configurar el host HTTPS `https://api.admongas.com.mx/api/v2` y usar su función de vinculación. El handoff identifica `2.3.2-win-x86`. El instalador auditado es `ChecadorV2_Setup_v2.3.2_20261222.zip` y corresponde al commit `fc1da6a0f9590c0e3fb79e411ea712bd84f23bd0`. Ejecutarlo bajo la cuenta Windows operativa y usar la opción de vincular del cliente. Confirmar firma y driver/SDK del equipo antes de la validación física. Lector valida y guarda atómicamente el perfil con DPAPI CurrentUser. Comprobar que `GET /api/v2/devices/context` reconoce Esmegas antes de continuar.
6. Con el gate de sincronización y el grant vigentes, usar `POST /api/v2/devices/station/identities/synchronize` con un único campo `request_id` UUID v4 minúsculo. Comprobar conteos de identidades y resolver conflictos antes de aceptar el roster. El catálogo requiere referencias de trabajador de ese dispositivo. Las plantillas se usan en memoria.
7. Para configurar huellas, Portal3 emite PIN de seis dígitos, uso único, 15 minutos, bajo sesión y CSRF de un Encargado activo con permiso efectivo y alcance. Windows ejecuta `POST /api/v2/devices/station/admin-sessions/redeem` con `pin` como string y `request_id` UUID v4. Esperar 201, mantener el secreto de sesión en memoria y enviarlo en `X-Administrative-Session`. La sesión dura hasta cinco minutos con dos minutos de inactividad. Consultar listado y estado. Para CREATE o REPLACE enviar `request_id`, `operation`, `expected_revision`, `template_format=ZKTECO_10_BASE64` y `template_base64` de hasta 2048 bytes decodificados. Esperar 201 CREATED o 200 UPDATED. Cerrar la sesión. Verificar lectura y DBMatch en el equipo autorizadamente.
8. Para Level 2, Windows conserva la generación local y llama `POST /api/v2/devices/generations` con `device_uuid` y `device_generation`. Esperar 201 REGISTERED o 200 ALREADY_REGISTERED para la generación vigente. Enviar telemetría con generación, `telemetry_sequence` entero positivo y `observation_timestamp` (201 TELEMETRY_RECORDED o 200 ALREADY_RECEIVED). La cola de marcaciones usa generación y secuencia juntas. Repetir el mismo evento en reintentos y retirar de cola solo ante ACK correspondiente 201 ACCEPTED o 200 ALREADY_RECEIVED. Usar el protocolo de aceptación aprobado para cualquier captura. El monitor Windows de integridad de reloj sigue sujeto a la validación del handoff.

## LINK_RESPONSE_CONTRACT y BIOMETRIC_GRANT_CREATION

`POST /api/v2/devices/link` usa HTTPS y `application/json`, límite 1024 bytes y cuerpo exclusivo `{"link_token":"<64 hex minúsculos>"}`. El token vence a los 900 segundos y va en el cuerpo. El API responde `200` con `code=200`, `status=OK` y `data` que contiene `device_id`, `device_uuid`, `credential_key`, `device_secret`, `id_estacion`, `station_name` y `timezone`. El perfil protegido conserva los identificadores, contexto y credenciales. Ante respuesta incierta o fallo de persistencia, Portal3 emite un nuevo código y la nueva vinculación rota el resultado previo.

[DeviceLinkV2Service](../../modelo/v2/DeviceLinkV2Service.php) bloquea filas y valida token, dispositivo activo y estación/localidad. En la misma transacción revoca credenciales y grants anteriores, inserta la credencial nueva con bcrypt y su grant vigente, invalida PIN y sesiones pendientes/activas cuando corresponde y consume el token. Confirma antes de devolver el secreto. Un error revierte la operación. La emisión del código puede preceder al grant porque el grant apunta a la credencial que se crea durante el canje.

## PORTAL3_COMPATIBILITY

En [Portal3 67ed458](https://github.com/DepAdmonGas/Portal3/commit/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170), `routes/web.php:727` despacha `POST /recursos-humanos/checador/configuracion/vinculacion-lector/generar` a `ChecadorController::generateReaderLinkToken()`. Requiere sesión, HTTPS, JSON, CSRF, localidad y dispositivo. `ChecadorDeviceLinkSqlService::defaultOperationAuthorization()` verifica acceso a Dispositivos en esa localidad y `checador.dispositivos.vincular` para vincular. `ChecadorV2PermissionService::allows()` aplica el grant individual si existe y, en su ausencia, hereda el vigente del puesto. El puesto Encargado (6) es elegible. Verificar sus grants efectivos `checador-v2-dispositivos.leer` y `checador.dispositivos.vincular`, estación de origen 6 y el mapeo canónico vía `numlista`. Código de referencia: [servicio de enlace](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ChecadorDeviceLinkSqlService.php#L323), [resolver de permisos](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ChecadorV2PermissionService.php#L98).

`issueToken()` exige maestro activo, estación activa y como máximo una credencial ACTIVE. Admite explícitamente cero mediante la condición `count() > 1`. Guarda únicamente SHA-256 del texto ASCII en `token_sha256`, vence a los 15 minutos y audita dentro de la transacción. El API crea credencial y grant al canjear. La dependencia del grant solo aparece después, en `ChecadorAdministrativePinSqlService::issue()`, que exige gate, secreto, Encargado autorizado, una credencial vigente y un grant vigente ligado a ella. El flujo carece de dependencia circular en el commit revisado. [Emisión del código](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ChecadorDeviceLinkSqlService.php#L124) · [Emisión del PIN](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ChecadorAdministrativePinSqlService.php#L236).

**Diferencia efectiva en PIN Portal3.** En el commit inspeccionado, [`ChecadorAdministrativePinSqlService::authorized()`](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ChecadorAdministrativePinSqlService.php#L359) exige también `ChecadorAccessService::authorizeTemporaryAccess($workplaceId, 'editar')` y que `ChecadorV2PermissionService::allows()` conceda el permiso positivo `checador.admin_pin.emitir` (o revocar, según la acción). Esto difiere del [contrato del API](../v2/CHECADOR_V2_ADMIN_PIN_CONTRACT_V1.0.md), que no exige grants positivos adicionales para PIN. Si el Encargado carece de cualquiera de esos permisos Portal3, la emisión retorna `permission_denied` aunque el lector ya esté vinculado. Verificar ACL efectiva con el responsable de Portal3 antes de abrir configuración.

## PRODUCTION_PREFLIGHT

1. En Plesk verificar vhost y document root de `api.admongas.com.mx`, SHA de **Deploy** y versión PHP **del pool**. En shell del checkout desplegado usar `git rev-parse HEAD` y `git status --short`. Si el destino es una copia sin Git, cotejar el artefacto de Deploy con hashes locales de archivos efectivos y revisar reglas de reenvío para `/api/v2`. En Plesk consultar **PHP Settings** del dominio para confirmar handler y versión. `php -v` informa solo el binario de la CLI. Seleccionar para alta y ensayo el binario Plesk que corresponda al pool.
2. En phpMyAdmin ejecutar [el SQL de Esmegas](ESMEGAS_DEVICE_BOOTSTRAP_READ_ONLY.sql), bloque por bloque, en la base aprobada. Comparar metadatos con el [manifiesto API02](../release/2026-12-29/PRODUCTION_API_02/MIGRATION_MANIFEST.tsv) y, cuando aplique, el [postflight por firmas](../release/2026-12-29/PRODUCTION_API_02/POSTFLIGHT_READ_ONLY.sql). Verificar versión MariaDB, un solo puente físico/canónico, fecha UTC, esquema, dispositivos y disponibilidad de los trabajadores. Las 38 personas son el número esperado, sujeto al conteo de producción.
3. Comprobar variables en el entorno efectivo del pool API, mediante el mecanismo privado de diagnóstico del administrador. El comando muestra estados, versión del proceso y extensión, sin volcar valores. Si se corre en CLI, solo acredita ese proceso. Confirmar que el pool y Portal3 reciban las mismas referencias de configuración privada para PIN administrativo y que compartan el esquema previsto. Comparar referencias/versiones en el sistema de secretos para no imprimir los valores.

```sh
php -r '
printf("PHP %s %s mysqli=%s\n", PHP_VERSION, PHP_SAPI, extension_loaded("mysqli") ? "OK" : "MISSING");
foreach (["CHECADOR_DEVICE_LINK_ENABLED","CHECADOR_DEVICE_BIOMETRIC_GRANT_ENABLED",
 "CHECADOR_IDENTITY_SYNC_ENABLED","CHECADOR_ADMIN_PIN_ENABLED","CHECADOR_BIOMETRIC_ADMIN_ENABLED",
 "CHECADOR_TEMPORARY_PIN_ONLY_ENABLED","CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED",
 "CHECADOR_ESMEGAS_DEVICE_BOOTSTRAP_ENABLED"] as $name) {
 printf("%s %s\n",$name,getenv($name)==="1"?"ENABLED":"DISABLED");
}
foreach (["DB_HOST","DB_NAME","DB_USER","DB_PASS","JWT_SECRET"] as $name) {
 printf("%s %s\n",$name,getenv($name)!==false&&getenv($name)!==""?"PRESENT":"ABSENT_OR_EMPTY");
}
printf("CHECADOR_ADMIN_PIN_HMAC_SECRET %s\n",strlen((string)getenv("CHECADOR_ADMIN_PIN_HMAC_SECRET"))>=32?"VALID_LENGTH":"MISSING_OR_INVALID");
foreach ([
 "CHECADOR_DEVICE_OPERATION"=>true, "CHECADOR_TEMPORARY_PIN_LOOKUP"=>true,
 "CHECADOR_TEMPORARY_PIN_ATTEMPT"=>true, "RAW_PUNCH"=>false
] as $prefix=>$fixedBytes) {
 $name=$prefix.($fixedBytes?"_HMAC_KEY_RING":"_KEY_RING");
 $ring=json_decode((string)getenv($name),true);
 $active=(string)getenv($prefix."_ACTIVE_KEY_ID");
 $ok=is_array($ring)&&$active!==""&&isset($ring[$active]);
 if ($ok) foreach ($ring as $id=>$key) {
   $ok=$ok&&is_string($key)&&$key!==""&&(!$fixedBytes||
     (is_string($id)&&preg_match("/^[A-Za-z0-9_-]{1,32}$/D",$id)&&strlen((string)base64_decode($key,true))===32));
 }
 printf("%s %s\n",$name,$ok?"VALID_STRUCTURE":"MISSING_OR_INVALID");
}
foreach (["CHECADOR_DEVICE_LINK_RATE_DIR","CHECADOR_ADMIN_PIN_RATE_DIR"] as $name) {
 $dir=getenv($name);
 printf("%s %s\n",$name,$dir&&is_dir($dir)&&is_writable($dir)?"WRITABLE":"UNAVAILABLE");
}
'
```

4. Confirmar directorios de rate limit fuera del document root y `flock` efectivo. Validar separación de claves de búsqueda del PIN, intentos, integridad y operaciones. Si Portal3 va a emitir PIN temporal directo, comprobar además su gate de emisión, configuración del escritor y keyring de búsqueda compartido según el contrato de acceso temporal. Para PIN-only, el API exige también `CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=1`, esquema de cobertura y adscripción/zona aplicables. Comprobar paso de encabezados, TLS, `Date` y caché en el vhost. El corte del escritor legacy de huella se valida antes de habilitar el gate biométrico.
5. Comprobar el host desde Windows o fuera de Plesk, sin enviar códigos, PIN, secretos ni seguir redirecciones. Estas lecturas comprueban dispatch y protección, no autentican un lector.

```sh
base=https://api.admongas.com.mx/api/v2
for path in devices/link devices/context devices/generations devices/telemetry \
  devices/station/identities/synchronize devices/station/biometric-roster \
  devices/station/admin-sessions/redeem devices/station/admin-workers \
  temporary-access/validate punch-events; do
  printf '%s ' "$path"
  curl -q --proto '=https' --silent --show-error --max-time 10 -o /dev/null -w '%{http_code}\n' "$base/$path"
done
```

Con el gate activo, link, generación, telemetría, sincronización, redeem y validate temporal responden 405 a GET. Contexto devuelve 401, roster 400 por encabezados ausentes y admin-workers rechaza la llamada sin sesión. GET de punch-events es una lectura institucional con su propio control. Un 404 en rutas con gate puede indicar gate apagado o que el vhost no apunta al candidato. No aceptar redirecciones, 5xx o un resultado incompatible sin diagnóstico.

## WORKER_ACCESS_READ_ONLY_SQL

El bloque final del mismo SQL muestra totales y banderas por ID del trabajador. Distingue una, cero o varias filas de acceso, presencia de huella y una, cero o varias identidades vigentes del lector. Si todavía no hay exactamente un lector activo en Esmegas, la columna de identidad vigente no certifica al equipo futuro. El indicador de huella significa contenido no vacío y no exporta ni valida la plantilla. Las adscripciones se cuentan por hojas vigentes y deben conciliarse con el validador institucional cuando hay historial anómalo.

El escritor institucional encontrado es [`ControlDocumentosPersonalService::addPersonal()`](https://github.com/DepAdmonGas/Portal3/blob/67ed45858d7c8dd9eb5bbd139b8f4d7bb3faf170/app/Services/ControlDocumentosPersonalService.php#L464). En el alta del trabajador crea dentro de la transacción una fila de acceso vacía con PIN inicial 0 y verifica unicidad. Para corregir solo filas ausentes, proponer una operación institucional aparte que reciba la lista de IDs aprobada, revalide Esmegas y adscripción en cada ejecución, bloquee trabajador y filas de acceso con el mismo orden de escritores institucionales, conserve una fila existente y rechace duplicados. En ausencia comprobada insertar la fila vacía equivalente, verificar la única fila resultante y auditar actor, motivo, ticket y UTC en el mismo commit. La simulación debe ser de solo lectura. Coordinar escritores si la tabla carece de unicidad por trabajador. No invocar el alta completa para reparar expedientes existentes.

## DEVICE_BOOTSTRAP_COMMAND

Después del preflight y la revisión de DDL, el operador prepara estas variables con los valores del ticket. `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` y, si corresponde, `DB_PORT` se inyectan por el canal privado de la cuenta administrativa. `TARGET` usa `hostname/server_id/base/usuario@host` con los campos server_host, server_id, selected_schema y sql_principal del SQL de preflight, verificado independientemente y con el principal que ejecutará el alta. `WORKPLACE` es la localidad canónica resultante y puede diferir del ID físico 6. Registrar el UUID en el ticket antes de simular.

```bash
args=(--target="$TARGET" --uuid="$UUID" --name="$DEVICE_NAME" --timezone="$IANA_TZ"
      --workplace="$WORKPLACE" --actor="$ACTOR_ID" --change="$CHANGE_REF" --reason="$REASON")
"$PHP_BIN" scripts/provision_esmegas_device.php --dry-run "${args[@]}"
# Solo después de la autorización productiva y con los mismos argumentos.
CHECADOR_ESMEGAS_DEVICE_BOOTSTRAP_ENABLED=1 "$PHP_BIN" scripts/provision_esmegas_device.php \
  --apply "${args[@]}" --confirm="ESMEGAS:6:$UUID:$CHANGE_REF"
# Conexión nueva. Debe informar ALREADY_PROVISIONED y el mismo device_id.
"$PHP_BIN" scripts/provision_esmegas_device.php --dry-run "${args[@]}"
```

## REQUIRED_MIGRATIONS

El alta requiere base de dispositivos y RAW (API02 01), historial Level 2 (08) y [auditoría nueva](../../migraciones/v2/2026_12_30_000001_create_device_bootstrap_audit.sql). El historial reutiliza su tabla existente. M11 registra acciones pero carece de motivo obligatorio y de una clave de cambio para esta alta; la nueva auditoría conserva ambos en el mismo commit. El [rollback](../../migraciones/v2/2026_12_30_000001_rollback_device_bootstrap_audit.sql) exige ventana sin escritores y tabla vacía. Para el flujo Windows, cotejar además 02 (link, grant y operaciones), 04–05 (RAW sellado e inmutable), 17 (zona canónica), 18 (auditoría de rechazos), 19/23 (ACL y auditoría M11), 41 (PIN y sesión). PIN-only requiere 03, 30, 31 y dependencias de programación y cobertura, incluidas 09, 20, 24 y 28. Confirmar padres ERP, historial laboral Portal3 y acceso de personal. Seleccionar únicamente DDL faltante y aprobado para el destino.

## WINDOWS_232_CONTRACT_COMPATIBILITY

El host del paquete auditado es `https://api.admongas.com.mx/api/v2`; las rutas que siguen se agregan a esa base una sola vez. El encabezado `X-Device-Id` usa el ID decimal de link. Mantener también UUID, credencial y zona en el perfil DPAPI CurrentUser. El POST de marcación biométrica usa `id_dispositivo`, `event_uuid`, `external_worker_reference`, `capture_method`, `source_timestamp` como `yyyy-MM-dd HH:mm:ss`, `source_timezone`, `device_generation` y `device_sequence`. PIN-only usa únicamente `temporary_pin` y `validation_uuid` en `/temporary-access/validate`. El PunchEvent `TEMPORARY_CODE` añade `metadata.request_uuid` del ACK de validación y `metadata.validation_uuid` de ese intento. Preservar ambos durante el reintento del evento.

## REQUIRED_API_SHA

Referencia de runtime comprobable `2b4e7d21c00d443df702441739794f5d127be59b`. El paquete SQL API02 está en `6ac7b6c5dbf0ad6ea24a2404fddace85aa6cf875`. Al comparar la referencia con `origin/work` local `aef7dada6084b0f5b0d6991a95c9fef41e00b91c`, `index.php` y `modelo/` coinciden y `.htaccess` incorpora el cierre de archivos de release de `230a577ecdbb791d1d711100c5bbd33913cd5d58`. Usar la versión aprobada que lleve ese runtime o uno equivalente y el cierre HTTP efectivo en el vhost. Ninguna referencia Git local acredita el SHA desplegado. En Plesk, cotejar el SHA de **Deploy** con el árbol que sirve el vhost. Si el destino no conserva metadatos Git, comparar hashes de los archivos efectivos con el artefacto desplegado y verificar las reglas del proxy. Si hay checkout Git en el destino, ejecutar allí `git rev-parse HEAD` y `git status --short`.

## TEST_RESULTS

| Comprobación ejecutada | Resultado |
|---|---|
| Alta, auditoría, rollback, reejecución y matriz de rutas Windows por CGI, con MariaDB 10.11.19-MariaDB-ubu2204 y PHP 8.5.13 | 46 PASS, 0 FAIL |
| Regresiones PHP de política PIN, contrato PIN, controlador PIN, administración biométrica y vinculación | 80 PASS, 0 FAIL |

Repetir con `bash tests/run_esmegas_device_bootstrap_isolated.sh` y la imagen local `docker.io/library/mariadb:10.11.19`. El runner usa socket privado, PHP CGI sin tráfico de red y un esquema sintético descartable. La secuencia comprobó maestro vacío de credenciales, emisión simulada con un digest conforme al contrato Portal3, canje real del API, rollback de grant/credencial/token, doble formato de autenticación, contexto, generación, sincronización, roster autónomo, PIN y sesión, CREATE/REPLACE y revisión obsoleta, Gatekeeper, ambos PunchEvents y telemetría. El ensayo usa las rutas reales del API con el contrato del cliente auditado. La emisión del Portal3 real, el binario Windows, el equipo físico y la terminación TLS no forman parte del fixture.

El ensayo reprodujo una sesión recién emitida que daba 401. El vencimiento salía del reloj leído al inicio del canje y la creación de una segunda lectura durante el INSERT. Si cambiaba el segundo entre ambas lecturas, la política rechazaba la duración. Ahora creación, actividad inicial y vencimiento se calculan desde la misma lectura UTC. La prueba verifica exactamente 300 segundos y un ciclo HTTP completo.

## EXACT_REMAINING_BLOCKERS

1. **Producción.** Confirmar SHA desplegado, PHP efectivo del pool, esquema y firmas, cuenta y privilegios, mapeo Esmegas, inventario, avance de los 38 trabajadores y configuración del vhost. Si el pool usa una versión diferente de PHP 8.5.13, repetir el ensayo con su binario compatible. Aprobar y aplicar el DDL de auditoría por separado cuando corresponda.
2. **Alta.** Autorización expresa para ejecutar el comando productivo con los valores del ticket. Verificar el readback de maestro, intervalo y auditoría antes de emitir el primer código.
3. **Portal3.** Comprobar permisos efectivos del Encargado, incluido el requisito adicional de Acceso Temporal y grant PIN en el commit inspeccionado. Revisar cualquier diferencia de ACL con el responsable de Portal3. La comprobación positiva de código se limita a la implementación exacta revisada.
4. **Windows.** Completar vinculación y canje desde el instalador auditado con la cuenta Windows operativa y validar captura/DBMatch, ACK y telemetría en el equipo real bajo el procedimiento de aceptación. El host auditado se comprobó como entrada del CGI aislado, no a través de Plesk.
