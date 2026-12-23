# Orden de instalación y guardas

El instalador tiene dos etapas: BASE y REMOTE. La fase BASE ejecuta 40 migraciones (`01–13`, `15–41`); la fase REMOTE ejecuta `42` y `43`. La migración diagnóstica `13` de comparación está en otro directorio y nunca se ejecuta desde el instalador principal.

## Antes de cualquier DDL

Se requiere autorización específica, ventana sin escritores ni DDL concurrente, plan de recuperación y cuenta local identificada con visibilidad completa del esquema. Verificar que la cuenta pueda crear tablas, índices, FK, triggers y la función con el régimen de binlog aplicable. El creador queda como definidor de triggers y de la sonda M06. Usar una cuenta estable y de mínimo privilegio. No modificar políticas del servidor para eludir un rechazo.

El instalador comprueba SHA-256, nombres, orden y longitud de fase. Usa el cliente `mariadb` por socket local, sin opciones externas, reconexión ni continuación ante errores. Requiere autenticación local por socket previamente disponible. Identificar por un canal independiente hostname de MariaDB, `server_id`, socket absoluto y cuenta efectiva `usuario@host`. La base está fijada a `admongas_portal`. No se acepta contraseña en entorno ni argumentos.

Ejemplo de comprobación sin DDL, desde el paquete extraído:

```sh
python3 install.py BASE --hostname "$DB_HOSTNAME" --server-id "$DB_SERVER_ID" --socket "$DB_SOCKET" --account "$DB_ACCOUNT"
```

REMOTE se invoca con el primer argumento `REMOTE`. El modo por defecto sólo consulta. Cualquier DDL requiere autorización separada, `--apply` y la frase interactiva exacta. La ejecución vuelve a consultar las guardas y coteja el resultado en esa misma conexión.

## Secuencia

| Orden | Etapa y contenido | Criterio |
|---|---|---|
| Previo | ERP y Portal3: historial `op_rh_personal_localidad_version`, identidad, identidad audit, autorizaciones y autorización audit | `PREFLIGHT_READ_ONLY.sql`, `REMOTE_PREFLIGHT_READ_ONLY.sql` y `PORTAL3_OWNER_READ_ONLY.sql` sin filas; Portal3 entrega DDL/triggers propios validados |
| BASE 01 | Dispositivos, credenciales, identidad de trabajador y RAW | ERP padre compatible; inventario sin colisiones |
| BASE 02 | Tokens de enlace, concesiones biométricas y solicitudes de operación | Padres de dispositivo, credencial, estación, usuario y personal existentes |
| BASE 03–13, 15–40 | Acceso temporal, sellado, snapshots, Level 2, jornadas, M06, auditoría y sonda, en secuencia | `BASE.tsv` exacto y `m06_required_trigger_count() = 21` |
| BASE 41 | PIN, rate limit y sesión administrativa | PIN precede a la sesión por FK; `BASE.tsv` exacto |
| Intermedio | Portal3 instala su historial/identidad/autorizaciones, incluidas auditorías y triggers | BASE intacta; ambos preflight REMOTE sin filas y owner check completo |
| REMOTE 42 | Captura remota | Hace anulables tres campos de origen RAW y crea cinco tablas; no reescribe hechos |
| REMOTE 43 | Políticas de modalidad, completitud y enlaces J1/J2 | `FINAL.tsv` exacto y sonda M06 en 21 |

La instalación se inicia desde esquema limpio. BASE se ejecuta completa y en orden. REMOTE sólo puede comenzar si BASE coincide exactamente. Ninguna etapa admite reanudación parcial. Las seis tablas adicionales están dentro de BASE; la fase diagnóstica queda separada. Tablas de Roles y las cinco tablas propietarias de Portal3 no se crean aquí.

## Interpretación del control

El preflight verifica MariaDB 10.11.19, collation de base `utf8mb3_general_ci`, motor, SQL mode, charset cliente, controles FK/unique/CHECK, nombres, tipos e índices críticos, adscripción, padres y colisiones. Si el destino difiere del ensayo, detener y cotejar; no cambiar el servidor para forzar coincidencia.

`POSTFLIGHT_READ_ONLY.sql` genera firmas deterministas por objeto, sin datos ni contadores AUTO_INCREMENT. Se comparan byte a byte con `BASE.tsv` o `FINAL.tsv`: columnas, expresiones, índices por posición, FK y acciones, CHECK, triggers/cuerpo/contexto SQL y rutina. Una diferencia, objeto adicional, falta de visibilidad o error detiene el procedimiento. La identidad del definidor se valida durante instalación.
