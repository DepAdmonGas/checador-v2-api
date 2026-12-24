# Configuración y comprobaciones READ ONLY

## Identidad Plesk ya reportada

Debian 12, Plesk Obsidian, MariaDB 10.11.19, PHP CLI `/opt/plesk/php/8.4/bin/php`, API `/var/www/vhosts/admongas.com.mx/api.admongas.com.mx`, DB productiva `admongas_portal`. El servicio preprod reportado es `admongas:psacln`; este paquete no lo cambia.

## Datos por confirmar desde una sesión autorizada

Primero verificar con consulta de solo lectura desde una sesión local autorizada, sin mostrar credenciales:

```sql
SELECT DATABASE() AS database_name, CURRENT_USER() AS account,
       @@hostname AS hostname, @@socket AS socket, @@datadir AS datadir,
       @@server_id AS server_id, @@port AS port, VERSION() AS version;
```

Debe ejecutarse conectada a `admongas_portal`. Capturar los valores de identidad en el archivo root policy privado. No publicar la salida ni sustituir valores desconocidos por el hostname de Plesk. Consultar también `SHOW GRANTS FOR CURRENT_USER()` en canal privado para la cuenta final.

## Archivos privados

- `/etc/checador/journey-prod.json`: copiar el ejemplo y completar UID dedicado, estaciones aprobadas y cuenta exacta; dueño `checador-journey-prod`, modo `0600`. Mantener todas las banderas `false`.
- `/etc/checador/journey-production-policy.json`: archivo root-owned, grupo privado del servicio, `0640`; copiar datos de identidad sólo de una comprobación READ ONLY independiente. `profile_authorized`, `dry_run_authorized` y `batch_write_authorized` permanecen `false` hasta autorización separada.
- `/etc/checador/journey-host-identity`: huella root controlada compartida con el runtime PREPROD actual. No cambiar su grupo `psacln` porque podría quitar lectura a PREPROD. Dar al usuario productivo sólo ACL de lectura sobre este archivo y verificar con `getfacl`/`namei`; no añadirlo a `psacln`. La huella del policy debe coincidir byte por byte.
- `/etc/checador/journey-prod.env`: `0600 root:root`; incluir gates explícitos en `0`. Si después se autoriza escribir, colocar DB_PASS allí por un mecanismo de secretos autorizado. No usar argumentos CLI, shell `source`, logs o archivos de este paquete.

El servicio necesita leer el árbol del API y escribir sólo en `/var/lib/checador/journey-prod`. Su usuario no debe pertenecer a `psacln`. El SQL socket debe ser accesible mediante una ACL puntual para ese usuario o grupo, sin ampliar permisos del socket ni del grupo general. La instalación de esas ACL queda fuera de `INSTALL_DISABLED.sh` y requiere una operación revisada.

No añadir `journey-prod.json` como `0640`: el runtime exige que la configuración privada tenga modo sin lectura de grupo/otros. Tampoco poner el password dentro del JSON.
