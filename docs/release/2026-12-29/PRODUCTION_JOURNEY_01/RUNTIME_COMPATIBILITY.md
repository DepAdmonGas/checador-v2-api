# Compatibilidad del runtime Journey

## Perfil y conexiones

`journey_processor.php` acepta el profile `production`; `JourneyEnvironmentProfile::connectProduction()` consume `/etc/checador/journey-production-policy.json`, comprueba `/etc/checador/journey-host-identity`, fuerza socket local y contrasta siete campos de identidad SQL. No cae a `BD()` ni a credenciales genéricas cuando el perfil es productivo. El batch abre un checkpoint de dominio separado para production, DB, cuenta SQL, estaciones, fecha inicial, modo y `remoteSource`.

El cambio de esta actividad endurece la base admitida en el profile y en la política a `admongas_portal`. No cambia el contrato HTTP, el algoritmo J1/J2, los gates existentes ni la cuenta de PREPROD.

## Batch y fuentes

- Sin `--remote-source`, el runner usa `JourneySharedExecutionService`, la ruta J1 V1.1 y J2 existente, y lee RAW junto con horario, M11, M06 y evidencia Level 2. RAW puede contener hechos del lector, PIN, Portal3 y Telegram; el runner no convierte la ausencia de argumentos en ausencia de esos hechos.
- Con `--remote-source`, usa `RemoteJourneyCliProcessor`, evaluación de completitud por política/fuente, J1 V1.2 y J2 source-aware. Exige gates adicionales. No se activa ni se incluye como segunda unidad periódica aquí.
- Ambos modos consultan el mismo scope de jornada y usan el lock SQL de ejecución por trabajador/estación/fecha. Sus checkpoints son distintos porque el modo forma parte de la clave. No programe ambos modos sobre el mismo scope: el lock excluye simultaneidad, pero no impide revisiones sucesivas distintas.
- El batch no recibe `pending_local_punches_*`; completa con datos durables disponibles en API y etiqueta bloqueos/espera cuando la evidencia es insuficiente.

La unidad preparada usa el modo normal. Si la aceptación funcional exige el modo source-aware para jornadas remotas, la decisión de operación debe cambiar el comando a `--remote-source --batch-execute`, configurar su perfil/gates separados y dejar el modo normal fuera del mismo alcance. Telegram no se habilita por este paquete.

## Protecciones que permanecen

PREPROD continúa limitado a `bd_admongas_v2_preprod`, cuenta, socket, hostname, datadir, server_id, UID y allowlist existentes. Ningún campo production se reutiliza para PREPROD. El unit productivo y su checkpoint tienen nombres/rutas independientes; una cuenta Unix dedicada evita heredar lectura del grupo general `psacln`.
