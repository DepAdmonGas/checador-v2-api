# Evidencia local del 23 de diciembre de 2026

## MariaDB

Podman rootless, imagen local `docker.io/library/mariadb:10.11.19`, servidor `10.11.19-MariaDB-ubu2204`, red none, skip_networking=1, puerto 0. El runner desecha su propio contenedor y volúmenes anónimos al terminar. Todas las escrituras de pruebas, incluidas las que se espera que fallen, se dirigen al socket interno de la instancia efímera.

- El ensayo usa padres sintéticos con tipos, signedness y collations del inventario. El fixture y ambas guardas exigen la PK autoincremental, firmada y NOT NULL de op_rh_puestos.id, según confirmación del solicitante. Se comparan DDL y filas de 13 tablas del ERP sintético antes y después. Las tablas de comparación legacy se representan como centinelas. No se verifican las 651 tablas del ERP productivo.
- El historial laboral se reproduce desde `tests/fixtures/op_rh_personal_localidad_version.sql` del candidato. El doble de Portal3 cubre las referencias necesarias, unicidad de identidad activa, vínculo con usuario, trabajador y autorización, y las columnas de consulta de auditorías. La guarda de propietario lo rechaza deliberadamente por ausencia de las comprobaciones y triggers reales. La prueba usa el mismo plan, conexión por etapa, guardas estructurales y verificador del instalador para el DDL API. No acredita la lógica propietaria, una sesión de producción ni una prueba de extremo a extremo.
- Instalar sin historial o pasar a REMOTE antes de BASE queda bloqueado. La ausencia de tablas remotas se detecta antes de modificar RAW. La instalación limpia completa 40 + 2 migraciones. Se validan 59 tablas BASE y 66 al concluir REMOTE. Se verifican 723 columnas, 480 filas de metadatos de índices, 106 FK, 48 CHECK, 43 triggers y una rutina contra firmas congeladas. Las seis collations de tablas ERP usadas por el fixture se contrastan por nombre; el postflight verifica collation y definición de todas las tablas API instaladas.
- Se ejercitan rechazos por FK, unicidad, CHECK, cambios y eliminación de RAW, intentos, J1/J2, evaluaciones, operaciones, retos, confirmaciones, auditoría remota, política y evidencia. Se comprueba que la alteración de RAW conserve la fila biométrica sintética. Para M06 se comprueban secuencia, publicación válida e incompleta, operaciones de borrador, cambios y traslados denegados en ambos sentidos con versiones publicadas, y evidencia inmutable. La referencia sintética de permiso está denegada e inactiva. Una concesión activa separada existe sólo en el fixture de publicación positiva.
- Se reproduce el error MariaDB 1054 al actualizar una selección de puesto. En el DDL original tres triggers consultaban la columna inexistente `r.id_rule` del alias de reglas. La migración 37 utiliza su PK `r.id` en `trg_m06_resp_position_update_draft`, `trg_m06_resp_user_update_draft` y `trg_m06_resp_user_delete_draft`. Se conservan `OLD.id_rule` y `NEW.id_rule` de las tablas hijas. Se probaron las tres rutas tras la corrección. Las firmas cambiaron únicamente para los dos grupos de triggers afectados.
- Se rechazan una instalación parcial incompatible con centinela, la segunda ejecución de ambas fases y una columna inesperada. Los hashes de referencia no se regeneran al probar. El DDL de diagnóstico se ensaya por separado, incluidas las protecciones de su encabezado. Las seis definiciones canónicas derivadas de `PLESK_API02.txt` compilaron en la instalación BASE. Se validaron tipos, nulabilidad, índices, tres columnas generadas, seis FK RESTRICT y seis CHECK; el comportamiento SQL específico de dispositivo/PIN suma 34 aserciones aceptadas y rechazadas. Las cuatro tablas diagnósticas se ensayaron aparte y no están en BASE ni REMOTE.

## Reparación M06

Se reprodujo el 1054 con los tres cuerpos defectuosos del repositorio. El runner comprobó la captura de definiciones originales, sustitución con el mismo contexto, firmas corregidas y rechazo de la segunda ejecución. Las tres operaciones funcionan sobre borradores y las modificaciones y traslados hacia o desde versiones publicadas se rechazan. El adjunto confirma nombres, eventos, tres cuerpos defectuosos y valores de `firma`, y la tabla M06 confirma que la PK padre es `id`. No aporta DEFINER, SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION ni ACTION_ORDER de los tres triggers, tampoco los tres SHOW CREATE TRIGGER. El significado/canonicalización de la columna `firma` no se documenta. `M06_PREFLIGHT_READ_ONLY.sql` pide sólo esos metadatos y definiciones; el instalador limpio no depende de ellos.

## Regresión del candidato

12 suites PHP, 289 comprobaciones satisfactorias. Ejecutar desde la raíz del candidato, sin base operativa.

```sh
set -eu
for suite in device_link_unit admin_pin_policy biometric_admin_behavior biometric_roster_contract journey_batch_processor journey_v11_evaluation_plan remote_policy_projection_and_production_gates temporary_access_v11_configuration device_access_audit_api journey_batch_level2 journey_v11_classification_unit journey_v11_closure_policy; do
  php "tests/v2_${suite}_tests.php"
done
```

En el orden indicado se obtuvieron 16, 13, 34, 30, 46, 26, 14, 15, 20, 37, 29 y 9 comprobaciones. No se ejecutó el E2E que requiere otro repositorio.

## Cotejo de seis tablas contra Plesk

Fuente: `PLESK_API02.txt`, SHA-256 `af5cab8370086802e78862682809773de8402a0e4027a94b448f5f248b640144`. El cotejo abarca `op_rh_v2_device_link_tokens`, `op_rh_v2_device_biometric_grants`, `op_rh_v2_device_operation_requests`, `op_rh_v2_admin_pin`, `op_rh_v2_admin_pin_limit` y `op_rh_v2_admin_session`. Se conservaron tipo, signedness, charset/collation de columnas y tablas, nullability, valores predeterminados, expresiones STORED, PK, índices únicos/secundarios, seis CHECK de operación y seis FK. Las FK de operación y sesión son `RESTRICT` en UPDATE/DELETE. No hay triggers en estas seis tablas. Sólo se quitaron los valores contadores `AUTO_INCREMENT=N` propios del conjunto poblado de preproducción.

La prueba completa se volvió a ejecutar después de fijar el manifiesto y las firmas de referencia. El fixture ERP es sintético y no representa una verificación de las 651 tablas del ERP real; los gates siguen apagados y la ejecución de migraciones queda sujeta a la autorización de operación correspondiente.
