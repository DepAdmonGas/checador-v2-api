# Cierre B02/B03 — candidato de implementación

Estado: decisiones funcionales autorizadas; implementación y validación integral pendientes.

Este documento acompaña los contratos J1 V1.1 y de ajustes administrativos. No modifica Architecture Freeze, la ventana ordinaria J1 de cuatro horas ni la autoridad institucional de M06.

## B02 — Salida tardía de jornada nocturna inequívocamente abierta

La ventana ordinaria de cuatro horas permanece para todas las jornadas. Se admite una excepción únicamente para una jornada anterior cuya revisión canónica J1 vigente tenga un único segmento `PARTIAL_MISSING_OUT`, con una entrada original válida y asociada, sin salida válida, sin otra revisión efectiva que cambie esa condición y sin conflicto de pertenencia con otra jornada/segmento. La identidad del colaborador, dispositivo y estación física deben verificarse por los mecanismos existentes. Se mantiene el lock por trabajador y la idempotencia del evento original.

La excepción conserva `fecha_jornada_local` de la jornada abierta. No cambia `occurred_at`, UUID, método de captura ni los datos crudos. No inventa una salida programada ni concede por sí sola cierre J1/J2. La evaluación de Level 2 conserva sus límites y estado real; evidencia `UNKNOWN` o `INCOMPLETE` continúa sin acreditar cierre. Si existe una entrada válida u otra asignación candidata que compita, el evento se conserva como pendiente/revisión mediante el mecanismo existente o se rechaza con el resultado contractual correspondiente; nunca se elige una jornada por orden de ejecución.

La admisión debe recorrer, bajo concurrencia controlada, el gate de dispositivo, la ingesta real, el escritor J1 y la reconciliación batch. Extender únicamente el gate no satisface este addendum.

### Evidencia operativa aportada (no prueba de causa)

La lectura operativa comunicada encontró una marcación de entrada recibida por código temporal, con UUID y secuencia persistidos y sin flags de validación. En el resultado consultado no apareció una salida cruda asociada ni un intento coincidente para el día siguiente. Por tanto, la evidencia acredita la entrada consultada y la ausencia de salida en ese resultado; no acredita que la salida se intentó a una hora específica ni explica por qué no se persistió. No se altera el registro existente ni se fabrica una salida.

La reproducción sintética previamente observada del gate confirma que el comportamiento cambia de salida anterior permitida a selección de entrada del nuevo día al rebasar el límite de cuatro horas. Es evidencia del límite del código en la fixture; no determina la hora del intento operativo.

### Resolución histórica del caso

- Si posteriormente se encuentra una salida física ya transmitida, debe recuperarse por su UUID/evento original y procesarse con la excepción J1 de este documento, conservando su hora física y fecha laboral original.
- Si nunca se transmitió, B03 puede registrar una corrección/omisión administrativa atribuida y revisable. Ese registro no es una marcación física, no inventa una hora, y no acredita horas trabajadas que el modelo/evidencia no permita calcular.

## B03 — Omisiones y correcciones administrativas

Las omisiones de entrada/salida, correcciones y revocaciones son decisiones administrativas explícitas. El escritor existente `AdministrativeEvaluationService::createAdjustmentRevision()` es el único punto de persistencia disponible para ajustes; cualquier ruta debe autenticar al actor, exigir ACL y estación, fijar la jornada/worker objetivo desde registros canónicos, exigir motivo y revisión vigente, aplicar idempotencia/concurrencia y ejecutar reevaluación con ese mismo servicio. Una corrección/revocación conserva la revisión anterior y su atribución.

Un ajuste no inserta, modifica ni simula `PunchEvent`. Una hora sólo puede registrarse como interpretada administrativamente cuando el contrato y el dato fuente la permitan; jamás se copia el horario programado como una hora real. Los seis endpoints POST del ciclo de vida M06 permanecen cerrados y Portal3 conserva la escritura del maestro y las revisiones M06.

El servicio interno existente inicia/termina su propia transacción y actualmente admite valores predeterminados de actor `1`; por ello no debe exponerse directamente sin una fachada autenticada que valide y suministre identidad, permiso, alcance, motivo e idempotency key, y sin una corrección que elimine esos defaults inseguros. La compatibilidad del modelo para omisión de entrada/salida debe demostrarse con readback de evaluación; el ajuste por sí solo no crea un pareo J1 ni cálculo J2.

## Validación requerida antes de declarar cierre

Para B02: gate + HTTP de ingesta + readback crudo + J1 canónico + batch; límites de cuatro horas, excepción únicamente con revisión abierta, competencia por siguiente jornada, station/device/worker invalid, repetición, idempotencia, offline y concurrencia. Verificar que J1 conserva el día original y que Level 2 no es promovido artificialmente.

Para B03: omisión/corrección/revocación vía ruta autenticada y escritor único; actor/ACL/scope, idempotencia y carreras; historial y decisiones humanas; originales crudos intactos; sin horas o pareos fabricados; evaluación administrativa y readback antes/después.
