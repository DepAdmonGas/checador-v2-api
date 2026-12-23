# API ↔ Lector Windows 2.3.2 — respuesta contractual final

**Fecha:** 2026-12-22<br>
**Cliente declarado por el equipo Windows:** `2.3.2-win-x86`<br>
**Alcance:** contraste de código y contratos locales de `portal-api-v.1.0.1`; no se consultaron servicios, bases de datos de preproducción o producción, ni el repositorio Windows.<br>
**Resultado de Windows recibido por handoff:** Release x86, sandbox de instalación limpia/actualización y 197/197 pruebas aisladas, según el equipo Windows; no se repitieron en este repositorio.

## Decisión ejecutiva

- **LECTOR_232_COMPATIBILITY:** compatible a nivel de contrato API para los flujos descritos. No se identificó un cambio de código indispensable en Windows 2.3.2.
- **READY_FOR_PHYSICAL_INTEGRATION:** **NO todavía**. El candidato requiere que preproducción tenga las dependencias SQL y el grant biométrico activo para el dispositivo de prueba, y que se comprueben `Date`, caché y TLS a través de la terminación real de Plesk. La API y sus gates no se activaron por esta revisión.
- **CLOCK_MONITOR_READY_TO_ENABLE:** **NO**. Conservar `V2_CLOCK_INTEGRITY_TELEMETRY_ENABLED=false` hasta cumplir las condiciones de §3.
- No se cambia ningún contrato público. Se agregaron encabezados de no caché a rutas autenticadas, una migración portable de auditoría y una prueba aislada para la marcación Telegram previa.

## 1. Compatibilidad endpoint por endpoint

| Endpoint / flujo | Resultado del contraste | Condiciones y límites |
|---|---|---|
| `POST /api/v2/devices/link` | Compatible para el bootstrap de vinculación | Es un flujo separado basado en token de vinculación, no reemplaza Device Auth diaria. `CHECADOR_DEVICE_LINK_ENABLED` permanece apagado por defecto. Si la prueba física incluye vinculación, requiere el esquema portable propuesto de tokens/grants y una habilitación aprobada; un dispositivo ya provisionado no lo necesita. |
| `GET /api/v2/devices/context` | Compatible con Device Auth | La API comprueba dispositivo, credencial y secreto; devuelve contexto de estación/estado. No-store/Pragma/Expires están en el controlador. La respuesta efectiva de Plesk todavía debe comprobarse. |
| `POST /api/v2/devices/generations` | Compatible | Acepta el trío Device Auth y registra la generación del mismo dispositivo autenticado. Requiere el grupo Level 2 instalado y preflight aprobado. Reintentos de la misma generación son idempotentes. |
| `GET /api/v2/devices/station/biometric-roster` | Compatible **solo con el modo autónomo autorizado** | Sin `CHECADOR_DEVICE_BIOMETRIC_GRANT_ENABLED=1`, el controlador exige además `X-Supervisor-Token`; 2.3.2 no lo envía. Con el gate exacto en `1`, basta Device Auth si hay un grant activo que coincida con dispositivo, estación física y credencial autenticada. El gate queda apagado por defecto; véase §2. |
| `GET /api/v2/device/workers/{ref}/entry-window` | Compatible con 2.3.2 | `pending_local_punches_count`, `last_local_pending_timestamp` y `last_local_pending_uuid` son opcionales. Su ausencia no produce 400. `current_timestamp_local` sí se valida si se envía. La consulta cruda del servidor incluye cualquier origen del trabajador dentro de la ventana; no filtra por `id_dispositivo`. El gatekeeper es una sugerencia de captura, no el evaluador final de modalidad. |
| `POST /api/v2/device/access-audits` | Compatible | Acepta el payload indicado y responde `201`; el `device_clock_status` de auditoría es texto libre (`SYNCHRONIZED` cabe en la columna) y no se usa como evidencia Level 2. Si falta la tabla responde `503`, nunca falso `201`. Requiere la migración portable de §4. |
| `POST /api/v2/punch-events` | Compatible con nivel 1 y nivel 2 | Mantiene compatibilidad con eventos sin generación/secuencia. En Level 2 ambos campos deben presentarse juntos; `device_sequence` debe ser entero JSON positivo. `BIOMETRIC` y `TEMPORARY_CODE` son admitidos; `TEMPORARY_CODE` exige `request_uuid` y `validation_uuid` en `metadata`. El API verifica la identidad de evento y secuencia en el ACK conforme a su contrato. |
| `POST /api/v2/devices/telemetry` | Compatible para los cuatro estados | `clock_status` se conserva como texto, sin lista cerrada de estados en la API; `SYNCED`, `DRIFT_WARNING`, `UNSYNCED` y `NTP_UNAVAILABLE` caben y se almacenan. Véase §3 para su interpretación. |
| `GET /api/v2/level2/window-status` | No es ruta de Lector | Es una lectura de Portal3 autenticada por JWT humano y ACL; sus respuestas también llevan no-store. Lector no debe llamarla con Device Auth. |
| `POST /api/v2/temporary-access/validate` | Compatible, con esquema/gates de acceso temporal | Usa Device Auth. La validación del PIN temporal de trabajador es distinta del PIN administrativo. La ruta no está restringida a local por código, pero sus gates de modalidad y llaveros deben provisionarse por ambiente y permanecer apagados salvo aceptación aprobada. |
| Administración biométrica | No es dependencia del catálogo de Lector 2.3.2 | Las rutas administrativas requieren sesión administrativa y `CHECADOR_ADMIN_PIN_ENABLED=1` junto con `CHECADOR_BIOMETRIC_ADMIN_ENABLED=1`; ambos gates permanecen apagados. El cliente del handoff no usa JWT de supervisor para descargar roster y no necesita estas rutas para leerlo cuando exista el grant de dispositivo. |

Los endpoints de generación, telemetría, contexto, marcaciones, catálogo, Gatekeeper, auditoría, link y acceso temporal tienen encabezados de no caché en el código API. Esto no demuestra que un reverse proxy los preserve.

**PRODUCTION_ENDPOINT_COMPATIBILITY:** el dispatch V2 del API no restringe las rutas operativas de Lector a `APP_ENV=local`; las rutas existen para perfil productivo. Los controles que requieren activación explícita son gates default-off (link, grant del roster, administración biométrica y modalidades de PIN temporal), no bloqueos locales que haya que retirar. No se leyeron ni configuraron valores de ambiente. Los controladores PHP de Device Auth no demuestran que el request haya llegado por TLS: el cliente usa HTTPS, pero Plesk debe forzar/terminar TLS correctamente y preservar host/encabezados; esa verificación física sigue pendiente. La compatibilidad de rutas Telegram de producción se registra por separado en `PRODUCTION_COMPATIBILITY_20261222.md` y tampoco acredita despliegue.

## 2. Catálogo biométrico y autenticación canónica

**BIOMETRIC_ROSTER_STATUS:** **contrato compatible; preproducción bloqueada por gate y grant.**

La ruta usa Device Auth (`X-Device-Id`, `X-Credential-Key`, `Authorization: Bearer …`). Si el modo de grant está apagado, API también requiere el JWT/token de supervisor y su permiso efectivo `biometricos.leer`; ese modo no coincide con el arranque autónomo de 2.3.2. La excepción aprobada para lectura de estación está implementada detrás de `CHECADOR_DEVICE_BIOMETRIC_GRANT_ENABLED=1`: se valida un grant vigente y no revocado para el dispositivo autenticado, su estación física actual y la credencial autenticada. El usuario no aporta el ID de estación.

La proyección consulta `op_rh_personal_acceso.huella`; no selecciona ni expone PIN, password o hash. La identidad externa del lector se conserva como string y la proyección falla cerrada ante mapeos ausentes/ambiguos. No se encontró una incompatibilidad de payload que exija actualizar Windows.

Para la prueba física autónoma se requiere la definición portable `op_rh_v2_device_biometric_grants` del borrador V1.2 y un grant de prueba autorizado, único y acotado a credencial/estación/dispositivo. Ese SQL sigue siendo propuesta, fuera del manifiesto ejecutable; no debe instalarse ni habilitarse como si ya estuviera aprobado. Si se prueba el onboarding `/devices/link`, también hace falta `op_rh_v2_device_link_tokens`. No se necesita una sesión administrativa para descargar el catálogo.

## 3. Integridad del reloj, Date, caché y Level 2

### Estados y procesamiento efectivo

| Estado enviado por Windows | Almacenamiento API | Efecto en atribución temporal Level 2 | Consecuencia downstream |
|---|---|---|---|
| `SYNCED` | Se guarda como estado de telemetría | Puede contribuir a `VERIFIED` únicamente si además pasan continuidad y salud de telemetría, secuencias/frontera/ACK, recepción frente a observación, y consistencia de `source_timestamp` con zona efectiva. | Si falta cualquier evidencia positiva necesaria, Level 2 sigue `UNKNOWN` o `INCOMPLETE`; una etiqueta por sí sola no confirma J1/J2. |
| `DRIFT_WARNING` | Se guarda | `time_window_attribution=DEGRADED`; la evidencia de frontera positiva no se selecciona con ese heartbeat. | El Level 2 global no se convierte en `VERIFIED`; J1/J2 que dependan de Level 2 positivo permanecen pendientes o sin evidencia concluyente. |
| `UNSYNCED` | Se guarda | Igual que cualquier valor no vacío distinto de `SYNCED`: `DEGRADED`. | No se confirma una clasificación que requiera tiempo Level 2 positivo. |
| `NTP_UNAVAILABLE` | Se guarda | `DEGRADED`; no hay rama especial que lo eleve a sincronizado. | Mismo tratamiento conservador que `UNSYNCED`. |
| null / cadena vacía | La columna permite null | Atribución `UNKNOWN` cuando no exista otra degradación; no se acepta como salud positiva. | Pendiente/unknown según el nivel y la modalidad. |

El API **no autentica una atestación criptográfica del `ClockIntegrityMonitor`**. `SYNCED` es una declaración del cliente. Por lo tanto, sí puede participar en una evidencia positiva compuesta, pero no es prueba suficiente ni independiente del reloj. La API contrasta `observed_at_utc` contra `server_received_at_utc`, requiere que ambos timestamps y el evento de origen sean coherentes, y usa `max_clock_drift_seconds=300` en `POLICY_V1.0_DEFAULT`. Una brecha de salud, secuencia o entrega puede mantener `UNKNOWN`/`INCOMPLETE` aunque el cliente diga `SYNCED`.

Para una ventana biométrica cuya conclusión J1/J2 depende de Level 2 positivo, `UNKNOWN` o atribución degradada conserva el resultado como pendiente; no se transforma en entrada/salida confirmada por esta bandera. Las modalidades `REMOTE_ONLY`, `BIOMETRIC_ONLY` y `MIXED` continúan resolviéndose por la política fuente efectiva y los servicios J1/J2; el estado de reloj no autoriza una fuente.

### Umbral de 30 segundos

Los 30 segundos de Windows son más estrictos numéricamente que los 300 segundos de Level 2, así que no relajan el control de API. No son todavía el umbral canónico del proyecto y miden una comparación distinta (reloj del cliente frente a respuesta API, contra observación recibida frente a servidor en Level 2). Mantenerlo como provisional es compatible mientras el monitor esté apagado. Antes de habilitarlo, hay que acordar una política canónica para tolerancia, RTT máximo, salto de reloj y TTL; no ajustar el umbral API a 30 de forma unilateral.

### HTTP Date y caché

El cliente usa el encabezado **de respuesta HTTP** `Date` como referencia; no se requiere un `Date` de petición. PHP/API no fija ni verifica un `Date` de proxy. Apache/nginx/Plesk normalmente puede generar o modificar ese encabezado fuera del código, así que el runtime local no demuestra el valor efectivo ni su frescura.

Los controladores API ahora emiten `Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0`, `Pragma: no-cache` y `Expires: 0` en rutas Lector sensibles. En preproducción se debe verificar que Plesk preserve esos valores y no sirva respuestas cacheadas; si hay regla de caché, excluir todas las rutas autenticadas `/api/v2/` del proxy/cache y conservar TLS/hostname validation. No habilitar monitor con solo un `phpinfo`, lint o inspección del controlador.

`CLOCK_MONITOR_READY_TO_ENABLE: NO` hasta que aceptación de preproducción demuestre simultáneamente:

1. `Date` RFC 7231 presente, UTC y actualizado en respuestas autenticadas 200/201 del API a través del host/proxy real; comparación repetida con reloj UTC independiente y RTT registrado.
2. Ausencia de `Age`, `Warning: 110/111`, `X-Cache: HIT` u otros indicadores de HIT; `Cache-Control`/Pragma/Expires preservados incluso en respuestas de error y después de repetición.
3. NTP/estado de reloj del servidor, TLS y hostname verificados en el terminador real de TLS; sin confiar en el reloj del dispositivo para validar su propia referencia.
4. Umbral/RTT/TTL de Windows aprobados y consumo de `DRIFT_WARNING`, `UNSYNCED` y `NTP_UNAVAILABLE` comprobado en telemetría, Level 2 y alertas/lectura operativa.
5. Prueba sintética de que `SYNCED` solo no produce Level 2 positivo si faltan frontera, secuencia, continuidad, ACK o timestamps coherentes.

## 4. MIXED, Telegram y cola local omitida

**GATEKEEPER_MIXED_STATUS:** **compatible para hechos ya persistidos en servidor; no conoce hechos locales que 2.3.2 no transmita.**

`PortalCaptureV2Controller` persiste Telegram en `op_rh_v2_marcaciones_crudas` con la estación física resuelta, `id_dispositivo=NULL`, `metodo_captura=PORTAL_TELEGRAM_VERIFIED` y completitud de fuente `UNKNOWN`. La consulta de Gatekeeper selecciona por trabajador y ventana de tiempo, no por ID de dispositivo ni método. Por ello incluye una marcación Telegram anterior válida. La prueba aislada `TEST_MIXED_REMOTE_PRIOR_WITH_LEGACY_OPTIONAL_FIELDS` confirmó que una marca previa de ese tipo permite `ALLOW_EXIT` sin que 2.3.2 envíe `pending_local_punches_*`; la ausencia de esos parámetros no falla.

Gatekeeper no consulta la política efectiva BIOMETRIC_ONLY/REMOTE_ONLY/MIXED. Su respuesta permite o rechaza capturar un hecho y no es la clasificación final de asistencia. La política fuente se conserva en J1/J2 y completitud de fuente; una fuente no autorizada o evidencia incompleta no se convierte en pareo confirmado.

Un evento local que no llegó al servidor y no se comunica en esos parámetros es **desconocido**. La API no inventa su cantidad, hora, UUID ni dirección. Si la cola local está incierta, la prueba debe sincronizarla antes de usar una respuesta Gatekeeper para dirección; una incertidumbre visible en eventos persistidos cae en ambigüedad o clasificación pendiente conforme a reglas existentes. J1/J2 conserva sus estados pendientes cuando falta evidencia completa. No se exige cambio a Windows 2.3.2 salvo que una aceptación futura requiera que el servidor conozca la cola offline no transmitida.

## 5. Requisitos SQL y orden portable

No se ejecutaron migraciones. Antes de cada DDL, ejecutar el preflight de solo lectura, comparar columnas, tipos, PK/UK/índices, FK/checks/triggers y revisar datos huérfanos. El manifiesto no es una secuencia automática de instalación.

| Familia / objeto | Estado y necesidad para 2.3.2 | Orden / límite |
|---|---|---|
| `op_rh_v2_dispositivos`, credenciales, identidad, `op_rh_v2_marcaciones_crudas` | Base necesaria para autenticación, catálogo e ingesta | `2026_09_28_000001_create_v2_raw_punch_tables.sql`, tras preflight de tablas legacy y sus tipos. |
| Generaciones, historial de estación, metadata Level 2, telemetría, políticas de cobertura y evaluación de ventana | Necesarios para generación, secuencia, telemetría y evidencia Level 2 | `2026_10_05_000002_create_v2_level2_server_tables.sql`, después de base raw. Su fila `POLICY_V1.0_DEFAULT` es una escritura estática de configuración que exige revisión aparte. |
| `op_rh_v2_marcaciones_intentos_auditoria` y triggers append-only | Necesaria para persistir rechazos y poder responder `201`; sin tabla, auditoría devuelve 503 | Usar solo `2026_10_20_000002_create_v2_access_audit_tables_portable.sql` después de comparar objeto/índices/triggers. La `000001` original fija `bd_admongas_v2_preprod` y no se promueve a producción. Rollback portable es destructivo y solo referencia. |
| Catálogo biométrico / grant de estación | El roster lee `huella` legacy; no requiere una tabla nueva para la lista. La autenticación autónoma sí requiere `op_rh_v2_device_biometric_grants` y grant aprobado | El borrador V1.2 es SQL no calificado/portable pero sigue siendo propuesta, no migración seleccionada. Gate `CHECADOR_DEVICE_BIOMETRIC_GRANT_ENABLED` apagado por defecto. |
| Vinculación | Solo si se hace onboarding/relink en la prueba | `op_rh_v2_device_link_tokens` está en el mismo SQL propuesto y `CHECADOR_DEVICE_LINK_ENABLED` queda apagado. No necesario si se entrega una identidad de dispositivo previamente provisionada. |
| PIN temporal de trabajador | Necesario solo si se usa `TEMPORARY_CODE`/validación PIN | Requiere base `2026_10_01_000001_create_v2_temporary_access_tables.sql`, binding `2026_11_30_000001_add_v2_temporary_access_punch_binding.sql` y esquema dual-origin `2026_11_30_000002_temporary_access_dual_origin_v11.sql`, según preflight. El último no tiene rollback compañero. Gates/llaveros se configuran por ambiente; no incluir valores reales en paquete. |
| PIN y sesión administrativa (`op_rh_v2_admin_pin`, `op_rh_v2_admin_session`, `op_rh_v2_admin_pin_limit`) | No son dependencia del roster autónomo de Lector 2.3.2; solo para el flujo administrativo biométrico separado | `CHECADOR_ADMIN_PIN_ENABLED` y `CHECADOR_BIOMETRIC_ADMIN_ENABLED` quedan apagados. El DDL es propuesta histórica y no debe ejecutarse/promoverse por esta integración. |

El SQL portable propuesto de link/grant define ambas tablas con PK `BIGINT UNSIGNED`; token hash único e índice de dispositivo/expiración; para grants, unicidad de un dispositivo activo mediante columna generada e índice compuesto dispositivo/estación/credencial/estado. No define FKs a las tablas padre. Antes de convertirlo en migración instalable deben contrastarse tipos reales, parent rows, privilegios y la atomicidad de alta/revocación; el archivo actual sigue rotulado propuesta. El DDL administrativo tiene FK de sesión a PIN y unicidades para sesión activa, pero también sigue siendo propuesta. Ninguno se incorpora como DDL automático aquí.

**SQL_RELEASE_REQUIREMENTS:** incluir el equivalente portable de auditoría en el paquete y mantener separados el SQL propuesto de grants/vinculación, el PIN de trabajador y la sesión administrativa. No promover ninguna migración que nombre explícitamente preproducción.

## 6. Aceptación física en preproducción

Realizarla después de que el propietario confirme el preflight y prepare únicamente datos sintéticos de prueba. No copiar secretos, huellas, PINs o respuestas completas a tickets/logs.

1. Registrar commit/versión del API que recibe la prueba, versión de instalador Windows y estación de sandbox autorizada. Confirmar endpoint HTTPS, cadena TLS y hostname con validación normal; sin seguir redirecciones.
2. Ejecutar primero las comprobaciones de encabezados del §3 desde un cliente externo al host Plesk. Guardar solo fecha/estado/headers sanitizados y medición independiente UTC/RTT. Verificar que una respuesta repetida no tenga HIT ni `Age`.
3. Preparar/preflight de base y aplicar solo SQL aprobado por un procedimiento aparte. Para catálogo autónomo, verificar grant activo de la credencial de prueba y luego habilitar el gate por el procedimiento de ambiente; restaurar el valor de gate aprobado al concluir. Este documento no autoriza ese cambio.
4. Con identidad de prueba ya provisionada, comprobar `/devices/context`, `/devices/station/biometric-roster`, `/devices/generations` y `/devices/telemetry` con Device Auth. Verificar contenido del roster sin exportar templates y comprobar que solo se proyectan trabajadores con identidad inequívoca.
5. Probar una respuesta `entry-window` con parámetros opcionales omitidos y una entrada Telegram sintética previa persistida. Confirmar `ALLOW_EXIT` o `ALLOW_PENDING_CLASSIFICATION`; probar además dos eventos incompatibles para confirmar ambigüedad/pending sin inferir turno. Si la cola local tiene eventos pendientes, no usar la respuesta de servidor como si esa cola estuviera vacía.
6. Probar intento anticipado y `POST /device/access-audits`: `201` solo tras readback sintético idempotente. Repetir exactamente el mismo `attempt_uuid` y revisar `ALREADY_AUDITED`; no consumir secuencia de marcación.
7. Probar una marcación L1 y una L2 sintéticas: UUID estable, generación registrada, secuencia contigua, `201/200` ACK con mismo `event_uuid`; reintento idéntico y colisión controlada. No usar trabajadores o marcaciones reales.
8. Enviar cada clock status usando generaciones/secuencias sintéticas. Verificar persistencia, resultado `DEGRADED`/`UNKNOWN`, y que `SYNCED` solo no crea Level 2 `VERIFIED`. Revisar J1/J2 únicamente con datos sintéticos y gates de prueba autorizados.
9. Verificar que los fallos de transporte/5xx preservan la cola DPAPI y que los 401/403 son respuestas autoritativas conforme al comportamiento declarado por Windows. Confirmar el resultado de `TEMPORARY_CODE` solo si se autorizó su flujo y su esquema/gates existen.
10. Hacer readback SQL de generaciones, telemetría, metadatos Level 2, raw punches y auditoría; luego comprobar ausencia de duplicados por replay. No borrar evidencia de auditoría mediante rollback.

## 7. Cambios de esta intervención y pruebas

**Cambios API realizados:**

- Añadidos `Cache-Control`, `Pragma` y `Expires` no-cache en generación, telemetría, contexto y estado Level 2; también en ingesta, Gatekeeper y auditoría de rechazos. Roster, vinculación y temporal ya tenían directivas de no caché.
- Preparados migración y rollback portable para auditoría append-only sin `USE` ni nombres de esquema preproducción.
- Agregada prueba aislada de marcación Telegram persistida y parámetros pending ausentes; ampliada prueba estática de no-store a 10 controladores/rutas.
- No se modificaron rutas, payloads públicos, gates, credenciales, usuarios, grants reales ni servicios. No se ejecutó SQL en base operativa, ni push/despliegue.

| Validación local | Resultado |
|---|---|
| `tests/v2_device_entry_window_api_tests.php` | 21/21 PASS; incluye Telegram previo con `pending_local_punches_*` omitidos. Es prueba aislada de dominio con fixture/mock, no E2E de preproducción. |
| `tests/v2_device_access_audit_api_tests.php` | 20/20 PASS |
| `tests/v2_biometric_roster_contract_tests.php` | 30/30 PASS |
| `tests/v2_biometric_admin_behavior_tests.php` | 34/34 PASS |
| `tests/v2_lector_authenticated_no_store_tests.php` | 10/10 PASS |
| `php -l` en controladores y pruebas modificados | PASS |
| Level 2 runtime/MariaDB | No ejecutado: el runner requiere autorización y socket de una instancia desechable aislada; no había uno configurado para esta intervención. Se contrastó la lógica y prueba L2T16 existente en código. |
| Windows | 197/197 PASS reportado en el handoff del equipo; no reproducido aquí y no se accedió a su repositorio. |

## 8. Resultado solicitado

- **LECTOR_232_COMPATIBILITY:** compatible a nivel contractual; sin corrección indispensable de Windows identificada.
- **BIOMETRIC_ROSTER_STATUS:** compatible solo con gate de grant de dispositivo habilitado después de aprobación y grant de preproducción exacto; actualmente condicionado.
- **GATEKEEPER_MIXED_STATUS:** Telegram persistido participa; ausencia de parámetros opcionales tolerada; cola local no comunicada sigue siendo desconocida.
- **TELEMETRY_STATUS:** cuatro estados admitidos y almacenados como texto; los valores no sincronizados degradan evidencia temporal.
- **CLOCK_MONITOR_READY_TO_ENABLE:** NO.
- **LEVEL2_STATUS:** secuencias/telemetría/evidencia compatibles; `SYNCED` por sí solo nunca basta.
- **ACCESS_AUDIT_STATUS:** endpoint y payload compatibles; release necesita la migración portable y preflight.
- **PRODUCTION_ENDPOINT_COMPATIBILITY:** compatible por dispatch/código; gates por ambiente siguen default-off y TLS/Plesk no verificados.
- **SQL_RELEASE_REQUIREMENTS:** detallados en §5; ninguna migración ejecutada.
- **WINDOWS_CHANGES_REQUIRED:** ninguna indispensable para el contrato actual. La cola local omitida no es visible a API; cambiar cliente solo sería necesario si se exige esa visibilidad remota.
- **TEST_RESULTS:** suites API aisladas 21/21, 20/20, 30/30, 34/34 y 10/10; PHP lint PASS; Windows 197/197 según handoff.
- **RESPONSE_DOCUMENT_PATH:** `docs/release/2026-12-29/API_LECTOR_FINAL_RESPONSE_20261222.md`.
- **READY_FOR_PHYSICAL_INTEGRATION:** NO hasta cumplir precondiciones de esquema/grant y comprobación HTTP real de Plesk/TLS; luego el instalador 2.3.2 puede entrar a aceptación física sin una actualización obligatoria del cliente.
