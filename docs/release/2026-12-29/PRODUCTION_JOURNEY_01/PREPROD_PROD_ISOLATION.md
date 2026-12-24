# Aislamiento PREPROD y production

| Límite | PREPROD | Production |
|---|---|---|
| DB | `bd_admongas_v2_preprod` | `admongas_portal` exacta |
| Perfil | `preprod`, `journey-preprod` | `production`, `journey-production` |
| Política root | `journey-preprod-policy.json` | `journey-production-policy.json` |
| SQL | `checador_motor_preprod@localhost` | propuesta `checador_journey_prod@localhost` |
| Unix | servicio actual reportado `admongas:psacln`; no se modifica | usuario/grupo privado propuesto `checador-journey-prod` |
| Unit/timer | actuales `checador-journey-preprod.*`; no se tocan | `checador-journey-prod.*`, instalado deshabilitado |
| Checkpoint | path/config PREPROD existente | `/var/lib/checador/journey-prod` |
| Gates | configuración y gates PREPROD existentes | cerrados en ejemplo; gates production separados |

El code path `isPreparedPreprod()` y `connectPreprod()` conserva DB, usuario y socket exactos. Production requiere su política root, y ahora rechaza cualquier `database_identity.database` distinta de `admongas_portal`. La comparación no se limita al hostname: también valida cuenta, socket, datadir, server_id y port.

`JourneyBatchCheckpoint` aplica flock exclusivo al directorio local; la clave productiva incluye `environment`, identidad del host, DB, cuenta, servicio, scope, modo y si se usa `remoteSource`. Los locks de Journey son MariaDB advisory locks por trabajador/estación/jornada, por lo que dos procesos sobre el mismo hecho no ejecutan a la vez. Esto no es autorización para instalar dos timers ni para que un perfil PREPROD escriba sobre production.

La unidad propuesta usa un principal Unix dedicado. No conceder lectura de secretos a `psacln`. La política/huella pueden ser root-owned y legibles sólo por el grupo privado del servicio; JSON de servicio `0600` del usuario dedicado; environment con DB_PASS `0600 root:root`, leído por systemd antes de bajar privilegios. El paquete no instala ni repara estos secretos.
