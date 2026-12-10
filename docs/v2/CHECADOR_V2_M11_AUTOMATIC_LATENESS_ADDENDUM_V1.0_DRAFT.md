# Checador V2 — Clasificación administrativa automática de retardo V1.0

**Estado:** borrador para aprobación contractual y del cambio de esquema. La decisión funcional descrita fue solicitada por el propietario; este documento no acredita aprobación de su diseño físico ni autoriza su despliegue.

**Complementa:** `CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.0.md`, `CHECADOR_V2_M11_ATTENDANCE_POLICY_CONFIGURATION_ADDENDUM_V1.0.md`, los contratos P3-G y las adendas M06. Architecture Freeze permanece intacto.

## 1. Alcance

La evaluación administrativa podrá conservar una clasificación automática de llegada para una jornada programada. La ingesta, el pareo J1 y los segundos físicos de J2 no cambian. La clasificación no crea una incidencia, justificación, decisión humana, sanción, efecto de nómina ni FALTA.

Para la localidad efectiva y fecha laboral de la jornada se seleccionará la última versión M11 con `effective_from_local_date` menor o igual a esa fecha, utilizando la política persistida. No se inventa una versión histórica ni se utilizan los parámetros actuales en fechas anteriores a su vigencia.

La entrada debe estar identificada inequívocamente en la revisión J1 de la que deriva J2. Se usa el delta factual de llegada del segmento correspondiente, expresado en segundos. Se propone `RETARDO` sólo si `delta_llegada_segundos > retardo_tolerance_minutes * 60`; en el límite no hay retardo. Sin horario, política, entrada o evidencia suficiente, el resultado es `INDETERMINADO` o `PROVISIONAL` según corresponda; no se deduce una ausencia. La fecha laboral y la localidad de la jornada efectiva, incluidos turnos nocturnos y cobertura autorizada, gobiernan la selección.

La clasificación original es independiente de la justificación autorizada: una incidencia o ajuste humano vinculado se conserva con su propia identidad y estado, sin sustituir ni modificar el resultado automático. Las reglas de concurrencia y prioridad de las evaluaciones administrativas existentes deben preservarse.

## 2. Cambio físico mínimo propuesto, pendiente de aprobación

El encabezado de `op_rh_v2_evaluaciones_administrativas` tiene un único `estado_evaluacion` para el resultado administrativo general y `version_politica` corresponde actualmente a la política del evaluador, no a una FK M11. Las incidencias y ajustes almacenan actores humanos obligatorios. Usar esos campos como un retardo automático mezclaría resultados y decisiones y no conservaría la procedencia inequívoca.

Propuesta para esa tabla existente, sin nueva tabla y sin backfill histórico:

| Campo propuesto | Propósito |
| --- | --- |
| `estado_retardo_automatico` nullable | `RETARDO`, `SIN_RETARDO`, `INDETERMINADO` o `PROVISIONAL`; `NULL` significa evaluación histórica sin esta clasificación. |
| `id_politica_m11` nullable | Identidad de `op_rh_v2_attendance_policy_versions` aplicada; no confundir con `version_politica`. |
| `tolerancia_retardo_segundos` nullable | Snapshot de la tolerancia empleada; no inferir un snapshot para filas antiguas. |
| `id_calculo_segmento_entrada` nullable | Segmento J2 desde el cual se obtiene el delta factual y su vínculo al segmento J1. |
| `id_marcacion_entrada` nullable | PunchEvent reconocido como entrada por ese segmento J1. |

El diseño de tipos, claves foráneas, índices, restricciones de nulidad y procedimiento de migración/reversión debe revisarse contra el esquema efectivo y su volumen antes de su aprobación. La huella de las evaluaciones nuevas deberá incluir clasificación, política y entrada; las revisiones ya existentes no se actualizarán. La transacción deberá persistir y releer el resultado junto con la evaluación administrativa. Una revisión nueva de J1/J2 o un cambio legítimo en las entradas produce una revisión adicional, manteniendo idempotencia y trazabilidad.

## 3. Activación y lectura

El batch actual no ejecuta `AdministrativeEvaluationService`; habilitar la producción automática requiere integrar explícitamente la evaluación administrativa en un punto canónico posterior a J2, respetando locks, gates, recuperación e idempotencia. No se autoriza una reclasificación masiva histórica. El contrato de lectura de Portal3 debe exponer la clasificación y sus referencias de política y entrada separadas de la justificación humana. La activación y los permisos SQL se validarán antes de operar.

## 4. Criterios de aceptación pendientes

Probar en MariaDB aislada puntualidad, anticipación, tolerancia interna y límite exacto, un segundo posterior, cero tolerancia, cambio de versión, turno nocturno, cobertura efectiva, entrada pendiente, repetición, justificación, ausencia de horario o política, historial y conservación del J2 físico. La falta de política o entrada no se transformará en `SIN_RETARDO` definitivo.
