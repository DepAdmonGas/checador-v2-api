# J1 V1.1 — excepción acotada para salida tardía de jornada abierta

Estado: excepción autorizada e implementación validada en entorno sintético aislado.

## Alcance

La ventana técnica ordinaria de cuatro horas posteriores al fin programado permanece sin cambios para todas las jornadas. Exclusivamente puede considerarse una marcación posterior cuando la última revisión canónica J1 V1.1 de la jornada anterior conserva exactamente un segmento `PARTIAL_MISSING_OUT`, con una marcación de entrada original válida, reconocida y asociada, sin salida, y no existe conflicto de identidad, estación, segmento ni atribución con otra jornada. El estado global de la cabecera puede permanecer `PENDING_SYNC_COMPLETION` por Level 2; eso no sustituye el estado del segmento ni convierte evidencia incompleta en verificada.

La extensión se limita a la jornada cuya revisión abierta se comprobó y al conjunto de eventos físicos ya recibidos hasta la hora de evaluación. No amplía otras ventanas ni cambia M11. Los eventos se someten a los mismos filtros de UUID/idempotencia, trabajador, estación física, dispositivo, validación e integridad que el camino ordinario. La resolución debe ejecutarse bajo el lock del trabajador y verificarse de nuevo antes de persistir.

Si cualquier evento puede pertenecer también a otro turno/segmento, o la revisión canónica ya no cumple las condiciones, no se asigna por orden de ejecución: se conserva la clasificación pendiente/ambigua mediante el mecanismo existente. La excepción no fuerza cierre, no cambia el estado real de Level 2, no habilita cálculo J2 para datos incompletos y no crea horas trabajadas.

La fecha laboral sigue siendo la fecha original de inicio del turno y `ocurrido_at_utc`, UUID, método de captura y demás hechos de PunchEvent son inmutables. Una entrada capturada mediante código temporal no requiere un nuevo PIN para esta excepción si la solicitud de salida fue autenticada y autorizada por los mecanismos biométricos ya existentes.

## Resultado de validación sintética

El recorrido HTTP loopback verificó una entrada TEMPORARY_CODE autenticada y vinculada, el batch creó una revisión J1 `EXACT_PAIR` asociada a la jornada de origen y la salida BIOMETRIC conservó su timestamp original posterior a cuatro horas. El replay del mismo UUID no duplicó la marcación. En el fixture, Level 2 permaneció `PENDING_SYNC_COMPLETION` y J2 `PENDING_SYNC` por falta de telemetría suficiente; la excepción no convirtió esa evidencia en `VERIFIED` ni calculó horas trabajadas.

## Evidencia operativa

La evidencia de lectura comunicada para el caso nocturno contiene una entrada `TEMPORARY_CODE` recibida con validación vacía. No se encontró una salida cruda asociada en el resultado consultado ni un intento coincidente. Esto no demuestra la hora ni la causa de un intento ausente. La regla no altera la entrada existente ni inventa una salida.

## Cierre

El cierre técnico conserva los requisitos vigentes de tiempo, Level 2 `VERIFIED` y ausencia de competencia. La excepción permite recuperar la atribución de un evento a un segmento canónicamente abierto; no constituye por sí misma evidencia de entrega completa o autorización de J2.
