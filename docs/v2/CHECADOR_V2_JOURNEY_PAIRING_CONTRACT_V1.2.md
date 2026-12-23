# Checador V2 — Pareo de jornada J1 V1.2

**Estado:** APROBADO, IMPLEMENTADO Y VERIFICADO EN ENTORNO LOCAL AISLADO<br>
**Fecha de aprobación:** 2026-12-22<br>
**Algoritmo:** `v2.5-p1-v12`<br>
**Base normativa:** J1 V1.1; V1.0 y V1.1 permanecen disponibles e inalterados en sus reglas.

## 1. Alcance

Esta revisión agrega semántica de fronteras para segmentos ordenados `WORK/BREAK/WORK`. J1 conserva hechos RAW inmutables y determina su asociación con una jornada versionada. J2 calcula métricas técnicas sobre la revisión P1 exacta. La revisión no determina incidencias, retardo administrativo, nómina ni presencia biométrica.

V1.2 usa los mismos `PunchEvent`, `ScheduledShift`, política J1, resolución de identidad/localidad, reglas de competencia y controles de evidencia de V1.1. No crea un flujo exclusivo para Portal/Telegram.

## 2. Selección y compatibilidad

- El valor persistido para esta revisión es `v2.5-p1-v12`.
- La selección V1.2 es explícita por el llamador del servicio y queda detrás de un gate de persistencia local/CLI con valor predeterminado deshabilitado.
- Las rutas HTTP existentes no seleccionan V1.2 automáticamente. El batch, scheduler y API no cambian de versión por la presencia de una pausa.
- V1.0 (`v2.4-p1`) y V1.1 (`v2.5-p1-v11`) conservan su algoritmo, fingerprints, resultados y reproductibilidad histórica. No se reescriben ni recategorizan jornadas guardadas.
- Una repetición bajo V1.2 crea/reutiliza únicamente la revisión cuyo fingerprint corresponda a V1.2; no convierte una revisión histórica en V1.2.

## 3. Estructura de segmentos

Los segmentos de una jornada programada deben tener ordinal único, orden temporal no solapado y fechas UTC válidas. Un `BREAK` que use esta semántica debe estar entre segmentos `WORK` adyacentes. Los descansos múltiples se representan con un `BREAK` distinto entre cada par de segmentos `WORK` correspondiente. Un segmento `BREAK` inicial, final o consecutivo no se reinterpreta como comida: se conserva la condición estructural no resoluble y la evaluación falla cerrada.

Jornadas continuas con solo `WORK` mantienen el pareo de V1.1 y reciben el identificador V1.2 únicamente si se selecciona explícitamente esa versión. La jornada `DAY_OFF` conserva el tratamiento canónico existente.

## 4. Fronteras observadas de BREAK

Para `WORK(n) / BREAK(n+1) / WORK(n+2)`:

1. La salida RAW que pareó como salida de `WORK(n)` es también la referencia observada de inicio del BREAK.
2. La entrada RAW que pareó como entrada de `WORK(n+2)` es también la referencia observada de fin del BREAK.
3. La fila de `BREAK` conserva ambas referencias en `id_marcacion_entrada` y `id_marcacion_salida`, respectivamente.
4. Cada evento RAW se asocia una sola vez en `op_rh_v2_pareos_marcaciones_asociadas`, con su rol canónico de `WORK`. Las referencias repetidas en la fila descriptiva de BREAK no insertan una segunda asociación ni duplican el evento.
5. Si un evento no tiene un rol único o puede resolver fronteras incompatibles, la jornada queda parcial o ambigua. No se asigna un mismo evento a dos posiciones laborales incompatibles.

La hora programada del BREAK describe la expectativa. El inicio y fin observados se leen de los dos eventos referenciados; su duración es la diferencia UTC exacta. El cálculo no impone la duración programada ni una hora de comida fija, no redondea ni descuenta el BREAK dos veces.

## 5. Ventanas, excedentes y evidencia

La selección de entrada/salida WORK reutiliza las reglas temporales V1.1: entrada anticipada efectiva, agrupación de posibles repeticiones desde el primer evento, prioridad de salida, ventanas completas, atribución exclusiva y competencia entre jornadas/segmentos. Los BREAK no agregan slots autónomos de entrada/salida. Eventos adicionales se conservan como excedentes/no asignados o en estado ambiguo de acuerdo con la clasificación vigente; nunca se descartan ni se convierten automáticamente en una frontera.

La versión no sustituye la evidencia Level 2 física ni acredita completitud de Portal/Telegram. `UNKNOWN`/`INCOMPLETE` siguen abiertos o pendientes; las coincidencias de fecha no acreditan completitud. REMOTE-19 queda fuera de esta revisión.

## 6. J2 y lecturas persistidas

J2 suma únicamente la duración de segmentos `WORK`. El segmento `BREAK` conserva tipo y referencias a sus eventos observados, pero no aporta segundos trabajados. Las lecturas existentes de segmentos pueden obtener las horas UTC/UUID de inicio y fin del BREAK a través de las referencias P1. La duración observada no reemplaza ni altera el total trabajado.

Una revisión P1 V1.2 nueva se calcula como una revisión P2 nueva mediante el algoritmo break-aware `v2.4-p2.1`; resultados P1/P2 previos permanecen inmutables. Una revisión parcial, ambigua o con completitud desconocida no se presenta como resultado final.

## 7. Persistencia y migraciones

El contrato físico vigente ya contiene:

- `op_rh_v2_pareos_segmentos.id_marcacion_entrada` y `id_marcacion_salida`, ambas FK no únicas a RAW;
- `op_rh_v2_pareos_marcaciones_asociadas` con unicidad `(id_pareo_jornada, id_marcacion_cruda)`;
- `version_algoritmo VARCHAR(32)`.

V1.2 guarda las referencias compartidas solo en las filas de segmento y una sola asociación canónica por RAW. No requiere columna, tabla, trigger ni migración. Los disparadores append-only y las FK actuales continúan vigentes.

## 8. Casos de aceptación

Para `WORK 08:00–14:00 / BREAK 14:00–15:00 / WORK 15:00–17:00` y cuatro eventos `08:07:31, 14:00:00, 15:00:00, 17:00:00`, se esperan tres segmentos: WORK exacto `08:07:31–14:00:00`, BREAK exacto `14:00:00–15:00:00` por referencias compartidas, y WORK exacto `15:00:00–17:00:00`. Cada evento se asocia una vez. J2 calcula `05:08:29 + 02:00:00 = 07:08:29` de trabajo; el BREAK observado es `01:00:00` y el transcurrido total es `08:08:29`. La llegada factual es `+00:51:31`; una tolerancia de 30 minutos deja un excedente factual de `00:21:31`, sin alterar reglas ni crear una clasificación administrativa en J1/J2.

La matriz exigida CHECADOR-REMOTE-18 quedó validada: 29 escenarios de clasificación en memoria, descanso en MariaDB aislada, y los casos persistidos de completitud desconocida, no doble descuento, inmutabilidad RAW, J2 e interfaz de lectura. El detalle y las ejecuciones quedan en el Activity Ledger. La validación local no autoriza uso HTTP, batch, activación automática, producción o preproducción.
