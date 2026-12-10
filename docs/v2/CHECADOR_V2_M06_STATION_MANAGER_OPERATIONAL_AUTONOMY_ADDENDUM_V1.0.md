# CHECADOR V2 — M06 Encargado: autonomía operativa V1.0

**Estado:** aprobado por el propietario para implementación.

**Fecha de aprobación:** 2026-12-04.

**Ámbito:** autorización y aplicación administrativa M06. No modifica Architecture Freeze, J1, J2 ni M11.

## 1. Sustitución de autoridad

Esta adenda sustituye únicamente la regla de `CHECADOR_V2_M06_PORTAL3_SQL_FULL_LIFECYCLE_ADDENDUM_V1.0.md` que reservaba exclusivamente a Dirección la confirmación final de FALTA, así como cualquier regla M06 que exija una segunda autorización de Dirección para incidencias ordinarias.

El Encargado puede registrar, resolver y autorizar incidencias ordinarias y confirmar una FALTA administrativa cuando posea la capacidad ACL efectiva requerida y el trabajador y la jornada estén dentro de su estación autorizada. La misma persona puede registrar y resolver una incidencia de otro trabajador si sus permisos efectivos cubren ambas acciones. No se heredan capacidades entre operaciones.

Dirección conserva las capacidades efectivas que ya tenga para supervisar, consultar, corregir y revocar resoluciones. La supervisión de Dirección no es una aprobación previa obligatoria.

## 2. Controles obligatorios

Cada acción vuelve a validar autenticación, CSRF cuando aplique, permiso ACL efectivo, alcance vigente de estación y trabajador, revisión esperada, transición permitida, concurrencia, idempotencia y trazabilidad. No se concede alcance global por puesto.

Un Encargado no puede autorizar, justificar ni confirmar la asistencia propia. Para una acción que pueda afectar a la asistencia del actor, el sistema debe resolver inequívocamente la identidad del usuario institucional autenticado al `op_rh_personal.id` mediante una relación canónica existente. Si dicha relación no existe, es ambigua o no puede comprobarse, la acción se rechaza sin escritura. No se comparan directamente IDs de `tb_usuarios` y `op_rh_personal`, ni se infiere la relación por nombre, estación o número de puesto.

La FALTA requiere una decisión humana explícita mediante el mecanismo y permiso efectivo existentes. El procesador automático puede detectar `POSIBLE_FALTA`, pero nunca confirmar por sí mismo una FALTA definitiva. Una marcación tardía o una contradicción conserva la evidencia y pasa por la reevaluación/revisión humana aplicable; no se borra una decisión confirmada silenciosamente.

## 3. Efectos y evidencia

La incidencia autorizada y aplicada puede justificar el resultado administrativo correspondiente a su categoría y periodo. Una incidencia pendiente o rechazada no justifica. La revocación conserva el historial, retira su efecto vigente mediante la evaluación canónica y permite reevaluar las jornadas afectadas.

La clasificación factual de puntualidad, las horas físicas de J2 y las marcaciones originales permanecen separadas. Una justificación no cambia timestamps, UUID, delta de llegada ni segundos trabajados. Una omisión justificada no crea una marcación, una huella ni horas trabajadas.

Se conservan las revisiones append-only, actor que registra, actor que resuelve, timestamps, motivo, evidencia y vínculos de aplicación. No se modifica el maestro M06 desde el procesador API; éste sólo realiza aplicaciones y evaluaciones derivadas autorizadas por la adenda M06 de aplicaciones derivadas.

## 4. Categorías y límites

La autorización funcional comprende retardo por salud o permiso, permiso de jornada completa y parcial cuando el esquema pueda representar su intervalo, incapacidad, vacaciones, salida anticipada, omisión justificada de entrada/salida y confirmación humana de FALTA, con los alcances de periodo aprobados. Vacaciones e incapacidad requieren su autoridad y evidencia administrativa correspondiente. Las contradicciones no se resuelven silenciosamente.

`OFFICIAL_MISSION` / comisión de trabajo queda expresamente sin cambios. Esta adenda no aprueba nuevos efectos para esa categoría.

El permiso parcial sólo puede aplicarse si su intervalo autorizado se representa en campos estructurados existentes y se valida inequívocamente. No se interpreta texto libre como intervalo autoritativo. Si el esquema no lo permite, el permiso parcial queda bloqueado hasta una aprobación específica de cambio de esquema; no se ejecuta migración por esta adenda.

## 5. Reconciliación y lectura

La autorización o revocación se procesa mediante el ciclo de vida M06 existente. La aplicación y reevaluación usan el reconciliador y los locks existentes, limitadas a las jornadas afectadas, idempotentes y recuperables por el procesador actual. No se añade temporizador, escritor, endpoint ni transporte.

Portal3 presenta únicamente resultados persistidos y aplica estas capacidades con su escritor M06 vigente. Lectura diaria y semanal deben usar la misma evaluación administrativa vigente y los vínculos de aplicación M06; no recalculan reglas ni sustituyen evidencia física.

## 6. Compatibilidad y despliegue

Esta adenda no cambia rutas, tablas, columnas, grants operativos, arquitectura ni configuración. No habilita escritores simultáneos: se conserva el corte de escritor M06 vigente y su secuencia operativa. La aplicación en PREPROD requiere validar separadamente la ACL efectiva y el vínculo institucional de identidad; esta adenda no modifica permisos reales.
