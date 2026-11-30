# Aclaración V1.0 — ingesta con generación no registrada

Decisión del propietario, 2026-11-30. Esta aclaración complementa el contrato de ingesta y el handoff Level 2; no sustituye Architecture Freeze ni autoriza cambios en el Lector.

Una nueva solicitud V2 gobernada cuya generación no esté registrada para el dispositivo autenticado se rechaza con HTTP 400 `INVALID_GENERATION`, sin crear PunchEvent ni metadato Level 2 y sin avanzar el watermark. El Lector conserva la solicitud original y, conforme al handoff, registra la generación antes de reintentar con el mismo UUID y secuencia. Las generaciones históricas registradas no se rechazan solo por estar cerradas.

La inserción nueva del PunchEvent y su metadato gobernado se confirma como una unidad; ante un error del sidecar se revierte la inserción nueva. Los eventos históricos existentes permanecen inmutables. Las solicitudes sin tupla Level 2 conservan el tratamiento Nivel 1 existente.

La compatibilidad efectiva con el Lector requiere verificar su implementación y coordinar la puesta en operación; esta aclaración no acredita esa validación.
