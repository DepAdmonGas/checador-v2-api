# Checador V2 — Compatibilidad J2 con fronteras BREAK P1 V1.2

**Estado:** extensión autorizada, implementada y verificada en MariaDB aislada<br>
**Contrato base:** `CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.0.md` (conservado congelado)<br>
**Algoritmo break-aware:** `v2.4-p2.1`<br>
**Fecha:** 2026-12-22

## 1. Regla de compatibilidad

J2 consume una revisión P1 específica, identificada por `id_pareo_jornada`, su fingerprint y versión. Para P1 `v2.5-p1-v12`, J2 conserva una fila calculada por ordinal de segmento, expone el `tipo_segmento` de horario y solo suma segmentos `WORK` al total trabajado. BREAK mantiene `segundos_trabajados = NULL` y no aporta ni resta minutos al total.

El segmento BREAK P1 contiene referencias a RAW que coinciden con la salida del WORK anterior y entrada del WORK siguiente. Las lecturas persistidas existentes resuelven sus horas/UUID desde esas referencias; la duración observada se obtiene con diferencia UTC. No se añade una segunda asociación de eventos, ni se modifica RAW.

## 2. Versiones y preservación

`v2.4-p2` permanece disponible para resultados históricos. El cálculo break-aware usa `v2.4-p2.1` y un fingerprint distinto; una revisión P1 V1.2 no reutiliza por identidad un cálculo P2 previo. Las revisiones históricas quedan intactas y no se migran ni se reclasifican.

## 3. Estados incompletos y evidencia

Cuando P1 indique `PENDING_SYNC_COMPLETION`, P2 mantiene estado `PENDING_SYNC`, incluso si existen métricas observables provisionales. `UNKNOWN` remoto no se convierte en evidencia completa. Los segmentos incompletos permanecen sin duración inferida; los intervalos inválidos y la competencia conservan sus estados fail-closed.

## 4. Persistencia

La tabla P2 ya guarda una fila por segmento con `tipo_segmento`, `segundos_programados`, `segundos_trabajados` y el vínculo al segmento P1 exacto. La compatibilidad descrita no requiere migración. Cualquier P2 calculado desde una revisión P1 V1.2 se añade como nueva revisión; ninguna fila histórica se actualiza.
