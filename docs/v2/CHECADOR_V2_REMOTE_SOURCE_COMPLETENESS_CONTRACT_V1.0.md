# Contrato de evidencia de completitud para asistencia remota V1.0

**Actividad:** CHECADOR-REMOTE-19<br>
**Identificador:** `REMOTE-SOURCE-P01/V1.0`<br>
**Estado:** `IMPLEMENTED_VERIFIED_LOCAL; DDL_PROPOSAL_ONLY; NOT_DEPLOYED`<br>
**Fecha:** 2026-12-22

## 1. Propósito y límites

Este contrato establece cuándo existe evidencia positiva de que se observaron todas las fuentes de marcación autorizadas para una jornada y su ventana temporal. La completitud de fuente y la atribución temporal son resultados separados del pareo de eventos, de la integridad criptográfica de cada RAW, de la completitud de jornada y de cualquier decisión administrativa.

`PunchEvent` sigue siendo un hecho original inmutable. La evidencia REMOTE-19 es derivada, versionada, reproducible y append-only. No demuestra presencia física por medio de Telegram, no reemplaza Level 2 físico, no genera sanciones y no escribe nómina ni asistencia legacy.

El contrato no activa HTTP, batch ni timers. La persistencia local requiere `CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED=1` y `CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1`; ambos gates permanecen apagados por defecto.

## 2. Política explícita de fuentes

Una política efectiva identifica trabajador, localidad, versión, fecha local de vigencia, modo, actor aprobador, referencia de aprobación, motivo y fecha de registro. Es append-only. La política efectiva es la última versión cuya fecha de vigencia no excede la fecha local de la jornada.

Modos permitidos:

| Modo | Fuentes obligatorias |
| --- | --- |
| `REMOTE_ONLY` | `PORTAL_TELEGRAM_VERIFIED` |
| `BIOMETRIC_ONLY` | `BIOMETRIC_DEVICE` con evidencia positiva estable de Level 2 |
| `MIXED` | ambas fuentes anteriores; cada una debe cerrar por su propio contrato |

Una autorización de asistencia remota no determina este modo. Tampoco lo determina el conteo o la ausencia observada de RAW. Política inexistente o no resoluble produce `UNKNOWN`.

## 3. Evidencia remota requerida

Para cada RAW remoto en la ventana, la evaluación vuelve a verificar:

1. Procedencia `PORTAL_TELEGRAM_VERIFIED` y ausencia de dispositivo físico.
2. Sobre HMAC del RAW completo con clave disponible; una clave desconocida produce `UNKNOWN` y un sello inválido produce `INCOMPLETE`.
3. Relación única operación confirmada → desafío consumido → solicitud de confirmación `CONFIRMED` → RAW.
4. Coincidencia de trabajador, localidad, UUID y hora del RAW con el recibo persistido.
5. Identidad y autorización remota válidas en el instante histórico del evento. Revocaciones posteriores no invalidan un evento válido anterior; falta de historial verificable no se supone válido.
6. Ausencia de confirmaciones huérfanas y de RAW remotos sin asociación exigible.
7. Ausencia de operaciones capaces de confirmar evidencia dentro de la ventana después del punto de evaluación.

La identidad y autorización remotas acreditan quién fue autorizado a usar el canal y bajo qué alcance. No se presentan como evidencia biométrica.

## 4. Ventana y cierre

La ventana UTC se deriva del contexto operativo canónico de J1 para el horario materializado, incluidos sus segmentos y márgenes de captura anticipada o tardía. El margen base es cuatro horas antes del inicio más temprano y cuatro horas después del fin más tardío; una salida tardía persistida puede extender el límite efectivo.

Los RAW se almacenan con precisión de segundos. La ventana sólo queda cerrada cuando `asOf >= window_to_utc + 2 segundos`. Antes de esa frontera, la evaluación es `UNKNOWN` aunque ya existan cuatro RAW.

La marca temporal remota permitida es la hora UTC que asigna el servidor al confirmar; no se acepta una hora provista por el cliente para retrofechar el RAW. Una evaluación posterior que encuentre un evento válido dentro de la ventana genera otra huella y otra referencia de evidencia. No modifica el registro previo; J1/J2 pueden añadir revisiones usando el mecanismo existente. Un evento posterior a la ventana no se atribuye a esa jornada.

## 5. Operaciones abiertas y vencidas

- Una operación `CHALLENGE_REQUIRED` o `CHALLENGE_PENDING` que aún puede confirmar antes de su vencimiento mantiene la fuente `UNKNOWN`.
- El vencimiento del desafío por sí solo no resuelve una operación vigente: puede solicitarse otro desafío y por eso la fuente sigue `UNKNOWN`.
- Cuando vence el plazo de la operación sin RAW, la evidencia registra `resolved_expired_operations` con estado efectivo `EXPIRED` y resolución `OPERATION_DEADLINE_PASSED_WITHOUT_RAW`. La evaluación no cambia el estado operativo de captura.
- Una cancelación terminal sin RAW queda resuelta y no bloquea el cierre.
- Confirmaciones huérfanas o incongruencias operación/recibo/RAW producen `INCOMPLETE`.

PortalCapture obtiene el bloqueo canónico del trabajador durante inicio, generación de desafío y confirmación. El evaluador toma el mismo bloqueo y después inicia su primera lectura consistente de REPEATABLE READ. Si una confirmación ya está en curso, la evaluación espera su commit/rollback antes de fijar el snapshot; si comienza después, queda serializada detrás de la evaluación. La restricción única de operación abierta por trabajador evita dos operaciones simultáneas. La prueba no altera la operación real ni realiza una transacción de captura.

## 6. Resultados

`source_completeness_status` y `time_window_attribution` admiten `VERIFIED`, `INCOMPLETE` y `UNKNOWN` de manera independiente:

- `VERIFIED`: política explícita, ventana cerrada y todos los orígenes requeridos aportan evidencia verificable.
- `INCOMPLETE`: sello inválido, vínculo contradictorio, fuente no autorizada para el modo, confirmación huérfana u otra evidencia con contradicción positiva.
- `UNKNOWN`: ventana abierta, operación todavía resoluble, política/fuente esperada no determinada, clave o historial no verificable, o cobertura física no demostrada.

Una jornada puede seguir incompleta después de que su fuente esté `VERIFIED`. J1 clasifica el pareo faltante (incluido cero RAW) como jornada parcial/no pareada; no la deja indefinidamente en espera de sincronización. J2 `v2.4-p2.2` consume sólo segundos WORK y conserva BREAK fuera del total. La finalidad requiere fuente y atribución temporal verificadas, pareo exacto y cálculo válido. Una fuente completa con marcaciones faltantes no obtiene finalidad `FINAL`; se persiste como `DATA_INCOMPLETE`.

Para `REMOTE_ONLY`, Level 2 no es requisito y su columna histórica puede seguir indicando `PENDING_SYNC_COMPLETION`; fuente remota verificada y estado de telemetría física son dimensiones distintas. Para `BIOMETRIC_ONLY` y `MIXED`, la evidencia física estable de Level 2 sigue siendo obligatoria. `UNKNOWN` no se promociona a completo.

## 7. Persistencia y replay

El servicio guarda una representación JSON canónica de evidencia, la huella SHA-256 de entradas y la referencia versionada `SHA256(contract_version || NUL || fingerprint)`. Las tablas propuestas y los campos derivados son append-only. Un replay idéntico devuelve la misma evaluación; nueva evidencia produce una referencia nueva.

La migración propuesta crea:

- `op_rh_v2_attendance_source_policy_versions`;
- `op_rh_v2_source_completeness_evaluations`;
- referencias nullable de completitud/fuente para P1 y P2, y `estado_finalidad` para P2;
- triggers de inmutabilidad para política y evaluaciones.

El rollback está en `migraciones/v2/2026_12_22_000001_remote_source_completeness_rollback.sql`. Migración y rollback sólo se ejecutaron contra MariaDB desechable. No se aplicaron a `bd_admongas`, producción ni preproducción.

## 8. Integración y validación local

La implementación integra la evaluación de completitud con J1/J2 detrás de los gates CLI existentes. Las pruebas aisladas usan exclusivamente fixtures sintéticos. Sus resultados no acreditan completitud ni asistencia de ninguna persona, localidad o periodo real.

## 9. Límite operativo

La instalación de esquema, la configuración de políticas, la materialización de horarios y la apertura de gates requieren autorización y validación independientes por ambiente. Este contrato no contiene lecturas de personal ni evidencia operativa; no atribuye una modalidad a un trabajador.
