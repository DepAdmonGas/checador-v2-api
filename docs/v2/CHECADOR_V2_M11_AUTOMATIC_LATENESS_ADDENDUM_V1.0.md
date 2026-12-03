# Checador V2 — Clasificación administrativa automática de retardo V1.0

**Estado:** aprobado por el propietario para implementación y pruebas aisladas el 2026-12-02. La activación operativa y las migraciones en bases operativas requieren autorización posterior.

**Complementa:** `CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.0.md`, `CHECADOR_V2_M11_ATTENDANCE_POLICY_CONFIGURATION_ADDENDUM_V1.0.md`, los contratos P3-G y las adendas M06. Architecture Freeze permanece intacto.

## 1. Alcance

La evaluación administrativa podrá conservar una clasificación automática de llegada para una jornada programada. La ingesta, el pareo J1 y los segundos físicos de J2 no cambian. La clasificación no crea una incidencia, justificación, decisión humana, sanción, efecto de nómina ni FALTA.

Para la localidad efectiva y fecha laboral de la jornada se seleccionará la última versión M11 con `effective_from_local_date` menor o igual a esa fecha, utilizando la política persistida. No se inventa una versión histórica ni se utilizan los parámetros actuales en fechas anteriores a su vigencia.

La entrada debe estar identificada inequívocamente en la revisión J1 de la que deriva J2. Se usa el delta factual de llegada del segmento correspondiente, expresado en segundos. Se propone `RETARDO` sólo si `delta_llegada_segundos > retardo_tolerance_minutes * 60`; en el límite no hay retardo. Sin horario, política, entrada o evidencia suficiente, el resultado es `INDETERMINADO` o `PROVISIONAL` según corresponda; no se deduce una ausencia. La fecha laboral y la localidad de la jornada efectiva, incluidos turnos nocturnos y cobertura autorizada, gobiernan la selección.

La clasificación original es independiente de la justificación autorizada: una incidencia o ajuste humano vinculado se conserva con su propia identidad y estado, sin sustituir ni modificar el resultado automático. Las reglas de concurrencia y prioridad de las evaluaciones administrativas existentes deben preservarse.

## 2. Cambio físico aditivo autorizado

El encabezado de `op_rh_v2_evaluaciones_administrativas` tiene un único `estado_evaluacion` para el resultado administrativo general y `version_politica` corresponde actualmente a la política del evaluador, no a una FK M11. Las incidencias y ajustes almacenan actores humanos obligatorios. Usar esos campos como un retardo automático mezclaría resultados y decisiones y no conservaría la procedencia inequívoca.

Campos autorizados para esa tabla existente, sin nueva tabla y sin backfill histórico:

| Campo propuesto | Propósito |
| --- | --- |
| `estado_retardo_automatico` nullable | `RETARDO`, `SIN_RETARDO`, `INDETERMINADO` o `PROVISIONAL`; `NULL` significa evaluación histórica sin esta clasificación. |
| `id_politica_m11` nullable | Identidad de `op_rh_v2_attendance_policy_versions` aplicada; no confundir con `version_politica`. |
| `tolerancia_retardo_segundos` nullable | Snapshot de la tolerancia empleada; no inferir un snapshot para filas antiguas. |
| `id_calculo_segmento_entrada` nullable | Segmento J2 desde el cual se obtiene el delta factual y su vínculo al segmento J1. |
| `id_marcacion_entrada` nullable | PunchEvent reconocido como entrada por ese segmento J1. |

Los tipos, claves foráneas, índices y procedimiento de migración y reversión deben verificarse contra el esquema efectivo antes de cualquier aplicación operativa. La huella de las evaluaciones nuevas deberá incluir clasificación, política y entrada; las revisiones ya existentes no se actualizarán. La transacción deberá persistir y releer el resultado junto con la evaluación administrativa. Una revisión nueva de J1/J2 o un cambio legítimo en las entradas produce una revisión adicional, manteniendo idempotencia y trazabilidad.

La clasificación se intenta desde que exista una entrada inequívocamente clasificada y evidencia suficiente, sin requerir la salida o cierre de jornada. Si J2 provisional no aporta un delta fiable, se utiliza la fuente canónica autorizada posterior a J1, sin duplicar su algoritmo. Una entrada o atribución no confirmada nunca se presenta como retardo definitivo.

## 3. Activación y lectura

El batch actual no ejecuta `AdministrativeEvaluationService`; habilitar la producción automática requiere integrar explícitamente la evaluación administrativa en un punto canónico posterior a J2, respetando locks, gates, recuperación e idempotencia. No se autoriza una reclasificación masiva histórica. El contrato de lectura de Portal3 debe exponer la clasificación y sus referencias de política y entrada separadas de la justificación humana. La activación y los permisos SQL se validarán antes de operar.

## 4. Estado de validación de implementación (informativo)

La suite focalizada de clasificación/migración pasó 26/26 aserciones en MariaDB 11.8.8 aislada: delta anticipado, puntualidad, interior y límite de tolerancia, un segundo posterior, tolerancia cero, política efectiva por fecha, falta/ambigüedad de evidencia, preservación de FALTA y revisión humana, enlace de incidencia autorizada sin reemplazar el retardo, idempotencia, lectura posterior, lock y proyección provisional positiva/negativa. El ciclo batch real pasó para una entrada a las 06:35 antes de la salida: J2 quedó `PENDING_SYNC`, sin segundos trabajados; el estado automático quedó `PROVISIONAL`, la consulta devolvió `POSIBLE_RETARDO` y Level 2 devolvió `UNKNOWN/WINDOW_OPEN`, sin persistir una evaluación Level 2 prematura. El mismo readback clasificó el límite exacto de 1,200 s como `SIN_POSIBLE_RETARDO`.

En la instancia E2E sintética con esta migración, el callback del batch compartido con identidad SERVICE sintética pasó sobre J1/J2 canónicos para puntualidad/idempotencia, retardo con ventana cerrada y Level 2 `VERIFIED`, jornada nocturna y entrada sin salida, sin alterar el estado/segundos J2. El ciclo batch completo también pasó para la entrada anterior a la salida prevista, con `WINDOW_OPEN` provisional. El runner global terminó con error en `REPORT_PERSISTED_LOCAL_PUNCHES_NOT_DISPLAYED` (HTTP 200, dos filas y horarios vacíos) antes de los bloques M06/Comodines posteriores; por tanto no se acredita el E2E global ni M11 para Comodines. No se afirma que la ejecución global o una ejecución batch de página/checkpoint con Level 2 `VERIFIED` y retardo concluyente haya pasado.

La versión probada de MariaDB fue 11.8.8; PREPROD/10.11.19 no se usó. La configuración operativa, la autorización/permisos SQL y la migración operativa requieren validación y autorización independientes. Este estado no altera las reglas contractuales de las secciones anteriores.

## 5. Migración y reversión

La migración preparada es `migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql`. Antes de aplicarla, verificar la identidad del entorno, `SHOW CREATE TABLE` de las cuatro tablas referenciadas, que no existan las cinco columnas o nombres de constraints, los permisos y el respaldo aprobado por la operación. Ejecutarla únicamente después de la autorización operativa correspondiente. El DDL de MariaDB no forma parte de una transacción de la evaluación; no debe suponerse que su rollback es transaccional.

Después de aplicarla, comprobar en `information_schema.COLUMNS` que las cinco columnas son anulables y en `information_schema.REFERENTIAL_CONSTRAINTS` las tres referencias a política, segmento y marcación. Verificar que los registros históricos siguen con los cinco valores `NULL`; no actualizar filas históricas.

La reversión de esquema es destructiva si existen resultados nuevos. Primero suspender el escritor y conservar los resultados conforme al procedimiento aprobado. Si existe cualquier valor no nulo en cualquiera de las cinco columnas, no ejecutar DROP: la reversión necesita una decisión explícita que preserve esa evidencia. Si se demuestra que todas están vacías, un operador autorizado podrá retirar primero las claves foráneas `fk_eval_retardo_politica`, `fk_eval_retardo_segmento` y `fk_eval_retardo_marcacion`, luego los índices `idx_eval_retardo_politica`, `idx_eval_retardo_segmento` y `idx_eval_retardo_marcacion` y finalmente las cinco columnas, con un `ALTER TABLE` revisado. Nunca desactivar los triggers de inmutabilidad para modificar evaluaciones.

## 6. Lectura SQL prevista

El lector institucional debe aplicar previamente la autorización de actor, trabajador y localidad. En el siguiente ejemplo `?` representa parámetros preparados `worker`, `workplace`, `work_date`. La evaluación sólo se expone si corresponde tanto a la última revisión J1 como al último J2 de esa revisión y si es la última revisión administrativa de la jornada. Una evaluación ausente o su campo de retardo NULL no significa puntualidad.

```sql
SELECT j.id AS jornada_id, j.fecha_jornada_local, j.tipo_jornada,
       j.scheduled_start_utc, j.scheduled_end_utc, j.timezone_local,
       p.id AS pareo_id, p.revision_numero AS pareo_revision,
       p.estado_pareo, p.estado_completitud_l2,
       c.id AS calculo_id, c.revision_numero AS calculo_revision,
       c.estado_calculo, c.segundos_trabajados_totales,
       e.id AS evaluacion_id, e.revision_numero AS evaluacion_revision,
       e.estado_evaluacion, e.estado_revision_humana,
       e.estado_retardo_automatico, e.tolerancia_retardo_segundos,
       CASE
         WHEN e.estado_retardo_automatico='PROVISIONAL'
          AND e.id_politica_m11 IS NOT NULL
          AND e.id_marcacion_entrada IS NOT NULL
          AND e.tolerancia_retardo_segundos IS NOT NULL
          AND seg.delta_llegada_segundos IS NOT NULL
          AND seg.delta_llegada_segundos > e.tolerancia_retardo_segundos
           THEN 'POSIBLE_RETARDO'
         WHEN e.estado_retardo_automatico='PROVISIONAL'
          AND e.id_politica_m11 IS NOT NULL
          AND e.id_marcacion_entrada IS NOT NULL
          AND e.tolerancia_retardo_segundos IS NOT NULL
          AND seg.delta_llegada_segundos IS NOT NULL
          AND seg.delta_llegada_segundos <= e.tolerancia_retardo_segundos
           THEN 'SIN_POSIBLE_RETARDO'
         ELSE NULL
       END AS indicacion_retardo_provisional,
       e.id_politica_m11, pol.policy_version, pol.effective_from_local_date,
       e.id_marcacion_entrada, m.event_uuid, m.id_dispositivo, m.ocurrido_at_utc,
       seg.id AS calculo_segmento_id, seg.delta_llegada_segundos
FROM op_rh_v2_jornadas_programadas j
JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id
  AND p.revision_numero=(SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=j.id)
JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id
  AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_pareo_jornada=p.id)
LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_jornada_programada=j.id
  AND e.id_calculo_jornada=c.id
  AND e.revision_numero=(SELECT MAX(e2.revision_numero) FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=j.id)
LEFT JOIN op_rh_v2_attendance_policy_versions pol ON pol.id=e.id_politica_m11
LEFT JOIN op_rh_v2_calculos_segmentos seg ON seg.id=e.id_calculo_segmento_entrada AND seg.id_calculo_jornada=c.id
LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=e.id_marcacion_entrada
WHERE j.id_personal=? AND j.id_estacion=? AND j.fecha_jornada_local=?;
```

Una incidencia aplicable se identifica por `op_rh_v2_evaluaciones_incidencias.id_evaluacion_administrativa`, `id_incidencia_aplicacion`, `op_rh_v2_incidencias_aplicaciones.id_incidencia_revision` y la revisión y maestro M06. El estado de autorización proviene de `op_rh_v2_incidencias_revisiones.estado_revision` y `aprobado_por_usuario_id`, verificando que `revision_numero = maestro.revision_actual` y `maestro.estado_actual = 'ACTIVE'`. Para un caso `PUNCH_ATTENDANCE`, `op_rh_v2_incidencia_chequeos` vincula el maestro, `naturaleza`, `tipo_chequeo`, dispositivo y UUID de la marcación. Los ajustes se enlazan mediante `op_rh_v2_evaluaciones_ajustes`; no se deduce una justificación a partir de un registro pendiente ni se cambia el retardo original. La presentación y sus efectos siguen sujetos al contrato M06 aplicable.

`indicacion_retardo_provisional` es una proyección canónica de lectura, no un estado administrativo persistido ni definitivo. El `CASE` se evalúa en la consulta con el snapshot `tolerancia_retardo_segundos` y el delta del segmento J2 referenciado; Portal3 presenta el alias recibido y no vuelve a implementar el umbral. `POSIBLE_RETARDO` no convierte `PROVISIONAL` en `RETARDO`, no cierra Level 2 y no crea una decisión humana. `SIN_POSIBLE_RETARDO` significa únicamente que la entrada provisional reconocida está dentro del snapshot de tolerancia. `NULL` significa que no aplica o que faltan referencias/datos suficientes. Para `RETARDO` o `SIN_RETARDO` definitivos, se presenta ese estado y el alias queda `NULL`.

El batch sólo intenta esta clasificación desde la fecha civil `automatic_lateness_from_local_date` del objeto JSON privado pasado con `--config`. En PREPROD el perfil existente lee `/etc/checador/journey-preprod.json`; la ruta debe estar fuera del repositorio, ser archivo regular no enlazado, pertenecer a root y no tener bits de grupo/otros (normalmente `0600`), además de cumplir la autorización del perfil. El valor usa formato `YYYY-MM-DD` y es la primera fecha laboral elegible, inclusive. Si la clave falta o es `null`, la clasificación no se ejecuta. No es una variable de entorno ni habilita por sí sola la escritura: gates CLI/batch, perfil, identidad SERVICE, alcance, conexión, migración y permisos existentes siguen obligatorios. La fecha debe corresponder al inicio operativo autorizado para no reclasificar historia.

La identidad SQL de ejecución necesita `SELECT` sobre `op_rh_v2_calculos_jornada`, `op_rh_v2_jornadas_programadas`, `op_rh_v2_pareos_jornada`, `op_rh_v2_calculos_segmentos`, `op_rh_v2_pareos_segmentos`, `op_rh_v2_marcaciones_crudas`, `op_rh_v2_attendance_policy_versions`, `op_rh_v2_evaluaciones_administrativas`, `op_rh_v2_evaluaciones_incidencias`, `op_rh_v2_evaluaciones_ajustes`, `op_rh_v2_incidencias_maestro`, `op_rh_v2_incidencias_revisiones`, `op_rh_v2_incidencias_aplicaciones` y `op_rh_v2_ajustes_administrativos`. Requiere `INSERT` únicamente en `op_rh_v2_evaluaciones_administrativas` y, al conservar vínculos administrativos vigentes, `op_rh_v2_evaluaciones_incidencias` y `op_rh_v2_evaluaciones_ajustes`. El clasificador no requiere `UPDATE`, `DELETE`, `ALTER`, `CREATE`, `GRANT` ni `DROP`; el resto del batch mantiene sus permisos ya contratados. La migración aditiva la ejecuta un operador autorizado, no esta identidad runtime.
