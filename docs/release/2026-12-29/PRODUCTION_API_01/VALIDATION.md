# Evidencia local del 23 de diciembre de 2026

## MariaDB

Podman rootless, imagen local `docker.io/library/mariadb:10.11.19`, servidor `10.11.19-MariaDB-ubu2204`, red none, skip_networking=1, puerto 0. El runner desecha su propio contenedor y volúmenes anónimos al terminar. Todas las escrituras de pruebas, incluidas las que se espera que fallen, se dirigen al socket interno de la instancia efímera.

- El ensayo usa padres sintéticos con tipos, signedness y collations del inventario. El ID de `op_rh_puestos` se modela según la FK M06 y queda sujeto a verificación. Se comparan DDL y filas de 13 tablas del ERP sintético antes y después. Las tablas de comparación legacy se representan como centinelas. No se verifican las 651 tablas del ERP productivo.
- El historial laboral se reproduce desde `tests/fixtures/op_rh_personal_localidad_version.sql` del candidato. El doble de Portal3 cubre las referencias necesarias, unicidad de identidad activa, vínculo con usuario, trabajador y autorización, y las columnas de consulta de auditorías. La guarda de propietario lo rechaza deliberadamente por ausencia de las comprobaciones y triggers reales. La prueba usa el mismo plan, conexión por etapa, guardas estructurales y verificador del instalador para el DDL API. No acredita la lógica propietaria, una sesión de producción ni una prueba de extremo a extremo.
- Instalar sin historial o pasar a REMOTE antes de BASE queda bloqueado. La ausencia de tablas remotas se detecta antes de modificar RAW. La instalación limpia completa 39 + 2 migraciones. Se verifican 703 columnas, 466 filas de metadatos de índices, 104 FK, 42 CHECK, 45 triggers y una rutina contra firmas congeladas. Las collations de las 59 tablas API inventariadas se contrastan por nombre, incluidas las seis provisionales únicamente en la etapa separada.
- Se ejercitan rechazos por FK, unicidad, CHECK, cambios y eliminación de RAW, intentos, J1/J2, evaluaciones, comparación, operaciones, retos, confirmaciones, auditoría remota, política y evidencia. Se comprueba que la alteración de RAW conserve la fila biométrica sintética. Para M06 se comprueban secuencia y control, publicación incompleta, actualizaciones y bajas de borradores, selección incompatible, restricciones y evidencia inmutable. La referencia sintética de permiso está denegada e inactiva. No se prueba un otorgamiento efectivo.
- Se reproduce el error MariaDB 1054 al actualizar una selección de puesto. En el DDL original tres triggers consultaban la columna inexistente `r.id_rule` del alias de reglas. El derivado 36 utiliza su PK `r.id` en `trg_m06_resp_position_update_draft`, `trg_m06_resp_user_update_draft` y `trg_m06_resp_user_delete_draft`. Se conservan `OLD.id_rule` y `NEW.id_rule` de las tablas hijas. Se probaron las tres rutas tras la corrección. Las firmas cambiaron únicamente para los dos grupos de triggers afectados.
- Se rechazan una instalación parcial incompatible con centinela, la segunda ejecución de ambas fases y una columna inesperada. Los hashes de referencia no se regeneran al probar. El DDL de revisión sólo acredita que compila, sin afirmar equivalencia con el esquema real.

## Regresión del candidato

12 suites PHP, 289 comprobaciones satisfactorias. Ejecutar desde la raíz del candidato, sin base operativa.

```sh
set -eu
for suite in device_link_unit admin_pin_policy biometric_admin_behavior biometric_roster_contract journey_batch_processor journey_v11_evaluation_plan remote_policy_projection_and_production_gates temporary_access_v11_configuration device_access_audit_api journey_batch_level2 journey_v11_classification_unit journey_v11_closure_policy; do
  php "tests/v2_${suite}_tests.php"
done
```

En el orden indicado se obtuvieron 16, 13, 34, 30, 46, 26, 14, 15, 20, 37, 29 y 9 comprobaciones. No se ejecutó el E2E que requiere otro repositorio.
