# B01 — Atribución durable de confirmación humana de FALTA

**Estado:** aclaración de implementación autorizada para el API; la migración de producción requiere despliegue separado.
**Ruta existente:** `POST /api/v2/administrative-evaluations/evaluate`.
**Arquitectura:** no modifica Architecture Freeze ni relaciona `tb_usuarios` con `op_rh_personal`.

## Decisión y aceptación del propietario — 2026-12-04

El propietario aprobó la persistencia durable de confirmaciones humanas de FALTA, la autoridad del Encargado con JWT, ACL efectiva, alcance de estación y confirmación explícita, la supervisión posterior de Dirección y la publicación de este candidato. También acepta expresamente el riesgo residual de mantener independientes `tb_usuarios` y `op_rh_personal`, utilizando atribución durable y supervisión como control compensatorio.

Esta aceptación de riesgo es una decisión del propietario y no equivale a una afirmación de la revisión técnica: **el sistema no detecta automáticamente si el actor y el trabajador objetivo son la misma persona**. No existe ni se crea una relación entre esas entidades. La revisión técnica acredita las salvaguardas implementadas y probadas de autenticación, usuario activo, ACL, alcance, motivo, snapshot del puesto, atomicidad, concurrencia, idempotencia e historial; el riesgo residual aceptado queda explícito para supervisión posterior.

## Requisitos de la operación

La evaluación ordinaria conserva su contrato actual. Para solicitar una confirmación humana explícita de FALTA, el consumidor envía el mismo endpoint con `authorize_falta: true` y un motivo. La petición requiere un JWT institucional activo, el permiso efectivo `checador-v2-incidencias-autorizacion.editar`, alcance de estación y el gate humano existente. El servidor vuelve a resolver usuario, puesto, ACL y alcance dentro de la transacción.

Encabezados:

```http
Authorization: Bearer <JWT institucional>
Idempotency-Key: <cadena no vacía, máximo 64 caracteres>
Content-Type: application/json
```

Payload de confirmación:

```json
{
  "worker_id": 123,
  "workplace_id": 1,
  "work_date": "2026-11-20",
  "expected_calculation_revision_id": 456,
  "authorize_falta": true,
  "human_decision_reason": "Motivo de la confirmación humana"
}
```

`expected_calculation_revision_id` es opcional; si se envía, debe ser la revisión canónica vigente. El motivo se recorta y debe contener de 1 a 2000 bytes. El cliente no puede enviar `actor_user_id`, `actor_position_id`, `id_puesto`, `revisado_por_usuario_id`, `revisado_por_puesto_id`, `motivo_revision_humana` ni `idempotency_key_hash`; el API responde `400 ACTOR_CONTEXT_MUST_COME_FROM_JWT`.

## Reglas de decisión

- El actor y puesto provienen del usuario activo resuelto por el `sub` del JWT, nunca del cuerpo.
- El puesto se guarda como snapshot, aunque cambie después en `tb_usuarios`.
- El permiso es la capacidad existente `checador-v2-incidencias-autorizacion.editar`, con la ACL directa o por puesto que resuelve el helper institucional. El puesto 6 queda limitado a su estación; Dirección conserva el alcance autorizado que ya tenía.
- No se crea una relación entre el usuario administrativo y el trabajador.
- Esta atribución permite trazabilidad y supervisión posterior; no prueba ni bloquea por sí sola que el actor y el trabajador sean la misma persona. El API no compara IDs de tablas distintas ni infiere identidad. La habilitación operativa del Encargado queda sujeta a la revisión de seguridad y a la cláusula aprobada para ese control compensatorio.
- La confirmación sólo procede si el evaluador canónico confirma elegibilidad: jornada programada, sin marcaciones (`UNMATCHED_NO_PUNCHES` en J1 y J2), Level 2 `VERIFIED`, sin incidencias/aplicaciones que impidan FALTA y revisión de cálculo vigente. En otro caso se rechaza; no se crea decisión parcial.
- El procesador automático no puede emitir `FALTA` ni una decisión humana aprobada.
- Las evaluaciones son append-only. Reconciliaciones posteriores preservan la decisión humana; sus registros históricos previos a B01 permanecen sin atribución (`NULL`).

## Persistencia y atomicidad

La fila de `op_rh_v2_evaluaciones_administrativas` es el único registro de decisión y atribución. Evaluación, atribución, revisión, motivo, hash de idempotencia y timestamp se insertan en una sola transacción InnoDB junto con sus enlaces derivados. Un error revierte la transacción completa.

| Dato | Campo persistido | Fuente |
|---|---|---|
| Usuario institucional | `revisado_por_usuario_id` | `tb_usuarios.id` resuelto del JWT |
| Puesto al decidir | `revisado_por_puesto_id` | snapshot de `tb_usuarios.id_puesto` bloqueado durante la operación |
| Estación y trabajador | `id_estacion`, `id_personal` | contexto evaluado validado por ACL y jornada; entidades distintas |
| Jornada y cálculo | `id_jornada_programada`, `id_calculo_jornada` | revisión canónica vigente |
| Revisión y resultado | `revision_numero`, `estado_evaluacion='FALTA'`, `estado_revision_humana='REVIEWED_APPROVED'` | evaluación canónica append-only |
| Motivo | `motivo_revision_humana` | texto de la petición autenticada |
| Momento UTC | `creado_at_utc` | `UTC_TIMESTAMP()` en el mismo `INSERT` |
| Correlación idempotente | `idempotency_key_hash` | SHA-256 namespaced por usuario y clave; la clave original no se guarda |

El índice `uk_v2_eval_human_falta_idempotency` impone unicidad. Mismo actor, clave y payload devuelve la evaluación existente; la misma clave con contenido divergente devuelve conflicto. Filas anteriores conservan sus cuatro nuevos campos en `NULL`, sin backfill ni inferencia retroactiva.

## Respuesta exitosa

HTTP `200`:

```json
{
  "status": "success",
  "data": {
    "decision": "FALTA_CONFIRMED",
    "worker_id": 123,
    "workplace_id": 1,
    "work_date": "2026-11-20",
    "journey_id": 789,
    "calculation_revision_id": 456,
    "evaluation_id": 987,
    "revision_number": 2,
    "administrative_status": "FALTA",
    "human_review_status": "REVIEWED_APPROVED",
    "actor_user_id": 10,
    "actor_position_id": 6,
    "reason": "Motivo de la confirmación humana",
    "authorized_at_utc": "2026-12-04T20:00:00Z",
    "idempotent_replay": false
  }
}
```

En un replay exacto `idempotent_replay` vale `true` y se devuelven los mismos identificadores.

## Lectura auditable

La lectura existente `GET /api/v2/administrative-evaluations?worker_id=...&workplace_id=...&work_date=...` expone en `data.evaluation` los campos `actor_user_id`, `actor_position_id` y `human_decision_reason`, además de `created_at_utc`. Antes de migrar, las tres referencias nuevas se proyectan como `null`, por lo que el endpoint de lectura sigue siendo compatible. La clave de idempotencia en hash no se expone.

## Errores

El cuerpo conserva la forma `{ "status":"error", "code":<HTTP>, "error":"<código>", "message":"..." }`.

| HTTP | Código | Condición |
|---:|---|---|
| 400 | `HUMAN_DECISION_REASON_REQUIRED` | Motivo ausente o fuera del límite |
| 400 | `ACTOR_CONTEXT_MUST_COME_FROM_JWT` | El cliente intenta enviar atribución o identidad del actor |
| 401 | `UNAUTHORIZED` | JWT ausente, inválido, vencido o usuario inactivo |
| 403 | `FUNCTION_PERMISSION_DENIED` | Falta `checador-v2-incidencias-autorizacion.editar` |
| 403 | `STATION_SCOPE_DENIED` | Estación fuera del alcance efectivo |
| 404 | `WORKER_NOT_FOUND` / `CALCULATION_NOT_FOUND` | Sujeto o cálculo canónico inexistente |
| 409 | `IDEMPOTENCY_CONFLICT` | Clave repetida con contenido divergente |
| 409 | `STALE_REVISION_CONFLICT` | Revisión de cálculo esperada obsoleta |
| 409 | `HUMAN_FALTA_NOT_ELIGIBLE` | Evidencia o prerequisitos canónicos insuficientes |
| 409 | `HUMAN_FALTA_ALREADY_DECIDED` | Ya existe decisión humana efectiva para la jornada |
| 409 | `ACTOR_AUTHORITY_CHANGED` | Usuario o puesto dejó de estar activo durante el proceso |
| 503 | `HUMAN_FALTA_ATTRIBUTION_SCHEMA_REQUIRED` | Falta cualquier campo B01 o el índice único; la operación queda cerrada |
| 500 | `SERVER_ERROR` | Fallo interno; la transacción no conserva una decisión parcial |

## Esquema aditivo

La migración local `migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql` es necesaria antes de habilitar confirmaciones. Es forward-only porque eliminar estos campos borraría trazabilidad. Debe aplicarse únicamente mediante procedimiento de despliegue aprobado; esta entrega no la ejecuta en Plesk.
