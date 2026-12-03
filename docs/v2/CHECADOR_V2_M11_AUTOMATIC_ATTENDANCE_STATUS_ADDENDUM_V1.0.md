# Checador V2 — M11 automatic attendance status addendum V1.0

**Status:** Authorized for API implementation and isolated validation by the owner on 2026-12-03. Operational activation, applying migrations to PREPROD/production, and bulk policy updates are not authorized by this addendum.

**Complements:** `CHECADOR_V2_M11_ATTENDANCE_POLICY_CONFIGURATION_ADDENDUM_V1.0.md`, `CHECADOR_V2_M11_AUTOMATIC_LATENESS_ADDENDUM_V1.0.md`, the applicable J1/J2 and M06 addenda. Architecture Freeze and base contracts remain unchanged.

## 1. Policy authority and scope

The API's existing append-only writer and `op_rh_v2_attendance_policy_versions` remain the only M11 policy configuration mechanism. Policy selection occurs only after resolving the authorized schedule and effective worker assignment/coverage; it uses that scheduled journey's effective workplace, its local work date, and the latest version whose `effective_from_local_date` is not later than that date. A temporary coverage journey uses the authorized destination/effective workplace policy, never the worker's home-workplace policy. The batch is a read-only policy consumer.

`retardo_tolerance_minutes` remains the sole source for lateness tolerance. `incidence_deadline_days` retains its existing M06 `PUNCH_ATTENDANCE` use and is independent of lateness tolerance. Neither value is a global setting. The existing early-entry setting and its behavior are unchanged.

The additive `possible_absence_threshold_minutes` parameter belongs to each versioned workplace policy. When present it must be an integer strictly greater than that version's `retardo_tolerance_minutes`. Sixty minutes is an authorized initial reference for an explicitly configured new version; it is not a default and does not authorize changing or backfilling any existing version. Existing versions remain `NULL` for this parameter. A missing or invalid effective policy/parameter cannot authorize `POSIBLE_FALTA`; the result remains indeterminate where that parameter is required.

No value of 20 minutes, 5 days, or 60 minutes is imposed across workplaces. No historical policy is updated, no bulk update is authorized, and the API must not infer a policy for a date before its effective version.

## 2. Temporary states

For a `SCHEDULED` journey, the existing batch may append an independent `estado_entrada_temporal` result to the existing administrative-evaluation history. This value is separate from `estado_evaluacion`, `estado_revision_humana`, and `estado_retardo_automatico`. It does not create or authorize an M06 `FALTA`, justification, sanction, payroll effect, or human decision.

- `ENTRADA_PENDIENTE`: no J1-recognized entry and current time is at or before scheduled start plus effective lateness tolerance.
- `ENTRADA_VENCIDA`: no J1-recognized entry and current time is after tolerance but before the configured possible-absence threshold.
- `POSIBLE_FALTA`: no J1-recognized entry, the applicable threshold is configured, and current time is at or after scheduled start plus that threshold. This is a temporary operational alert and does not require closure of the journey or a definitive Level 2 evaluation.
- `ENTRADA_RECONOCIDA`: an entry is unambiguously associated by the current J1 revision. Punctuality remains the responsibility of the existing automatic lateness classifier and uses the original occurrence time.
- `NO_APLICA`: the journey is not `SCHEDULED`.
- `INDETERMINADO`: required schedule, effective policy, threshold, or current J1 state is unavailable/ambiguous. A missing possible-absence threshold leaves the status indeterminate. Ambiguous/conflicting punches remain indeterminate. Level 2 confidence is an independent result: an open window (`WINDOW_OPEN`), confirmed incomplete coverage (`INCOMPLETE`), and unknown coverage (`UNKNOWN`) must remain distinguishable and must never be represented as `VERIFIED` merely because `POSIBLE_FALTA` is raised. A possible-absence alert does not claim telemetry continuity or repair Level 2 evidence.

The tolerance boundary is inclusive for `ENTRADA_PENDIENTE`; threshold attainment is inclusive for `POSIBLE_FALTA`. A missing possible-absence threshold does not get replaced by 60 minutes. Temporal status does not change J1/J2 results or seconds worked. Late punches trigger the existing re-evaluation path, preserve UUID and occurrence time, and supersede the temporal observation only through a new append-only result. Human M06 decisions remain unchanged.

**Owner clarification for T06 (2026-12-03):** the temporary alert is based on an elapsed, explicitly configured station threshold and absence of a J1-recognized entry. It is independent from operational coverage confidence and does not establish that coverage was healthy, complete, or known. The batch retains and exposes Level 2 and J1 evidence separately; ambiguous/conflicting J1 evidence still prevents the alert. This clarification supersedes any interpretation that required definitive Level 2 closure before the temporary alert could be recorded.

The batch evaluates through its existing CLI path and worker lock, including when J1/J2 are otherwise up to date. A new evaluation is warranted only when the resulting status or its authorized policy/schedule/evidence references change; a changing cycle timestamp alone is not part of the identity. Historical evaluations are never updated or backfilled.

## 3. Persistence and read projection

The implementation reuses `op_rh_v2_attendance_policy_versions` and `op_rh_v2_evaluaciones_administrativas`; it creates no table. The additive policy field is nullable. The temporal state and the optional snapshot of the configured possible-absence threshold are nullable columns on the append-only administrative evaluation. Existing rows remain `NULL`. The existing M11 policy reference identifies the immutable policy version; the evaluation remains linked to its J2 calculation and therefore to the governing J1 pairing. Policy writes remain restricted to the existing API writer and its ACL/idempotency/audit controls.

Portal3 should read only the latest administrative evaluation for the journey that also references the current J2 calculation and current J1 pairing. This projection uses the evaluation's `id_calculo_jornada`; the calculation's `id_pareo_jornada`; and the Level 2 status on that current pairing. A canonical row projection is:

```sql
SELECT e.id AS administrative_evaluation_id,
       e.id_jornada_programada,
       e.id_calculo_jornada,
       e.revision_numero AS administrative_revision,
       e.estado_entrada_temporal,
       e.estado_retardo_automatico,
       e.id_politica_m11,
       e.tolerancia_retardo_segundos,
       e.umbral_posible_falta_segundos,
       e.estado_evaluacion,
       e.estado_revision_humana,
       c.id_pareo_jornada,
       c.estado_calculo,
       p.estado_pareo,
       p.estado_completitud_l2
FROM op_rh_v2_evaluaciones_administrativas e
JOIN op_rh_v2_calculos_jornada c
  ON c.id = e.id_calculo_jornada
 AND c.id_jornada_programada = e.id_jornada_programada
JOIN op_rh_v2_pareos_jornada p
  ON p.id = c.id_pareo_jornada
 AND p.id_jornada_programada = e.id_jornada_programada
WHERE e.id_jornada_programada = ?
  AND e.id = (
      SELECT e2.id
      FROM op_rh_v2_evaluaciones_administrativas e2
      WHERE e2.id_jornada_programada = e.id_jornada_programada
      ORDER BY e2.revision_numero DESC, e2.id DESC
      LIMIT 1
  )
  AND c.id = (
      SELECT c2.id
      FROM op_rh_v2_calculos_jornada c2
      WHERE c2.id_jornada_programada = e.id_jornada_programada
      ORDER BY c2.revision_numero DESC, c2.id DESC
      LIMIT 1
  )
  AND p.id = (
      SELECT p2.id
      FROM op_rh_v2_pareos_jornada p2
      WHERE p2.id_jornada_programada = e.id_jornada_programada
      ORDER BY p2.revision_numero DESC, p2.id DESC
      LIMIT 1
  );
```

The referenced policy version is `id_politica_m11`; the saved tolerance and possible-absence seconds are evaluation-time snapshots. M06 application links are read separately from `op_rh_v2_evaluaciones_incidencias` for the returned evaluation ID. Present `estado_entrada_temporal` independently from automatic lateness, human decision, Level 2 coverage, and M06 result. Historical rows are retained but must not be displayed as current. `POSIBLE_FALTA` is only a temporary observation, never an administrative absence.

## 4. Migration and activation boundary

The additive migration is `migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql`. It adds one nullable policy parameter with a database check that it exceeds the tolerance when present, and two nullable evaluation columns. It performs no data update or backfill. No migration has been applied to an operational database by this implementation task. Existing activation remains controlled by the private batch configuration `automatic_lateness_from_local_date` and the existing CLI/batch gates; this addendum does not authorize operational activation or historical replay.
