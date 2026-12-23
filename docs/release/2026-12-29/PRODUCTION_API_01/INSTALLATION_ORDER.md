# Orden y guardas

## Antes de cualquier DDL

Exigir autorización específica, ventana sin escritores ni DDL concurrente, plan de recuperación del operador y cuenta local identificada con visibilidad completa del esquema. Verificar que la cuenta pueda crear tablas, índices, FK, triggers y la función con el régimen de binlog aplicable. El creador se convierte en definidor de triggers y de la sonda M06. Elegir una cuenta estable y de mínimo privilegio. No modificar políticas del servidor para eludir un rechazo.

El instalador comprueba SHA-256, orden y longitud de la fase. Usa el cliente `mariadb` por socket local, sin opciones externas, reconexión ni continuación ante errores. Requiere autenticación local por socket previamente disponible. Identificar por un canal independiente el hostname de MariaDB, server_id, socket absoluto y cuenta efectiva `usuario@host`. La base queda fijada a `admongas_portal`. No se acepta una contraseña en entorno o argumentos.

Ejemplo de comprobación sin DDL, con valores de inventario ya validados por el operador y desde el paquete extraído.

```sh
python3 install.py BASE --hostname "$DB_HOSTNAME" --server-id "$DB_SERVER_ID" --socket "$DB_SOCKET" --account "$DB_ACCOUNT"
```

Para la segunda etapa, el primer argumento es `REMOTE`. El modo por defecto sólo consulta. La ejecución de cada etapa requiere autorización independiente, añadir `--apply` y escribir la frase exacta mostrada en una terminal. El proceso toma un bloqueo asesor de sesión, repite las guardas y comprueba el resultado en esa misma conexión. El cierre libera el bloqueo. El bloqueo sólo coordina instancias de este instalador.

## Secuencia

| Paso | Responsable y contenido | Criterio de avance |
|---|---|---|
| 0 | ERP existente y Portal3, historial `op_rh_personal_localidad_version` | `PREFLIGHT_READ_ONLY.sql` sin filas. Verificar en particular `op_rh_puestos.id` INT firmado para M06. El inventario detalla `tb_puestos.id`, que es otra clave. |
| 01–07 | API, dispositivos, credenciales, identidades, RAW, solicitudes temporales, sello, snapshots, generaciones, telemetría y Level 2 | Sin datos iniciales ni política automática |
| 08–17 | API, turnos, J1, J2, incidencias y ajustes, evaluaciones, comparaciones, referencias de snapshot, zona horaria y auditoría | Protecciones históricas instaladas |
| 18–28 | API, estructura de permisos vacía, descanso, M11, plantillas, linaje, snapshots de asignación, cobertura e intervalos J1 | Cobertura usa el historial de Portal3. El índice definitivo de plantilla incluye ámbito |
| 29–39 | API, PIN temporal y protecciones, trazabilidad de retardo y falta, vínculo Level 2, M06, vigencias, auditoría M11 y sonda | Firma `BASE.tsv` exacta y `m06_required_trigger_count() = 21` |
| Intermedio | Portal3 instala `2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql` y luego `2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql` con ambas auditorías y triggers propietarios | BASE intacta, `REMOTE_PREFLIGHT_READ_ONLY.sql` y `PORTAL3_OWNER_READ_ONLY.sql` sin filas. Portal3 valida sus definiciones completas, incluidos cuerpos de triggers, vigencias, checks, índices y auditorías |
| 40 | API, captura remota | Hace anulables tres campos de origen RAW para eventos Portal y crea cinco tablas. No reescribe hechos |
| 41 | API, modalidades, completitud y enlaces J1/J2 | Firma `FINAL.tsv` exacta y sonda M06 en 21 |

La fase BASE se ejecuta completa y en orden. La fase REMOTE exige exactamente el resultado de BASE antes de aplicar 40 y 41. Ninguna fase admite reanudación parcial. El historial de adscripción se exige antes de comenzar para evitar un fallo tardío en 27. Las tablas de Roles y las cuatro de Portal3 no se crean en este paquete.

## Interpretación del control

Se comprueban MariaDB 10.11.19, collation de base utf8mb3_general_ci, motor y formato, SQL_MODE, cliente utf8mb4, controles FK, unique y CHECK activos, nombres, tipos e índices críticos, enlaces de adscripción, padres y colisiones. Si una característica del destino difiere del entorno ensayado, detener y cotejar. No cambiar el servidor para forzar coincidencia.

`POSTFLIGHT_READ_ONLY.sql` produce firmas por tabla y categoría, en orden determinista, sin datos ni contadores AUTO_INCREMENT. Comparar la salida del cliente `--default-character-set=utf8mb4 --batch --skip-column-names` byte a byte con el TSV correspondiente. Comprende columnas y expresiones, índices por posición, FK y acciones, CHECK, triggers con cuerpo y contexto SQL, y rutina. La identidad del definidor se valida por separado en la instalación. El ámbito se limita al espacio V2 del API. Cualquier diferencia, objeto adicional, falta de visibilidad o error detiene el procedimiento. Las firmas proceden de la instalación aislada, no de preproducción.
