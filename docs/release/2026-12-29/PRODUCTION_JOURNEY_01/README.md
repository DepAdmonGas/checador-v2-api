# CHECADOR-PROD-JOURNEY-01

Paquete local para preparar un runner Journey productivo separado de PREPROD. Está dirigido a Debian 12, Plesk y MariaDB 10.11.19, con PHP CLI de Plesk 8.4. La instalación deja ambos units inactivos. No contiene secretos ni realiza DDL.

## Destino declarado

- API: `/var/www/vhosts/admongas.com.mx/api.admongas.com.mx`
- PHP CLI: `/opt/plesk/php/8.4/bin/php`
- Base admitida por el código: `admongas_portal`
- Unit/timer/wrapper: `checador-journey-prod.service`, `checador-journey-prod.timer`, `/usr/local/libexec/checador-journey-prod`
- Cuenta Unix propuesta: `checador-journey-prod`, grupo privado homónimo
- Cuenta MariaDB propuesta: `checador_journey_prod@localhost`; requiere crearla y conceder los permisos mínimos después de aprobación

La unidad ejecuta `--batch-execute`, pero el ejemplo mantiene deshabilitados los gates de configuración y entorno. El runtime rechazará la operación antes de conectar mientras ambos grupos de autorización permanezcan cerrados.

## Orden

1. Revisar `PRODUCTION_READINESS.md`, `RUNTIME_COMPATIBILITY.md` y `PREPROD_PROD_ISOLATION.md`.
2. Una persona autorizada verifica la identidad real de MariaDB con consultas READ ONLY y completa, fuera de Git, los perfiles privados y el entorno del servicio.
3. Verificar las 66 tablas con el preflight del paquete `PRODUCTION_API_02`; no aplicar migraciones como parte de este paquete.
4. Crear la identidad Unix dedicada y la cuenta SQL propuesta con los privilegios de `REQUIRED_SQL_GRANTS.md`.
5. Ejecutar `PREFLIGHT_READ_ONLY.sh` y luego `INSTALL_DISABLED.sh` en la ventana aprobada. El instalador falla si alguno de sus destinos ya existe y nunca modifica unidades PREPROD.
6. Revisar con `VERIFY_READ_ONLY.sh`. La activación requiere una autorización posterior y separada, más la adopción del commit API que contiene el pin de base.

## Archivos

- Los JSON `.example` son plantillas incompletas y no autorizan conexiones.
- `journey-prod.env.example` sólo registra gates en `0`; no define `DB_PASS`.
- `PREFLIGHT_READ_ONLY.sh` revisa código, archivos y configuración local; no conecta a MariaDB.
- `INSTALL_DISABLED.sh` instala únicamente unit, timer y wrapper; recarga la definición de systemd y no hace `enable`, `start` ni `restart`.
- `VERIFY_READ_ONLY.sh` sólo consulta el estado del unit/timer instalado.
- `SHA256SUMS` cubre todos los archivos del paquete excepto a sí mismo.

El servicio no debe coexistir con otro writer Journey productivo de igual alcance. Para una futura operación `--remote-source` se requiere acordar exclusión de modo y habilitar sus gates por separado; no se incluye un segundo timer.
