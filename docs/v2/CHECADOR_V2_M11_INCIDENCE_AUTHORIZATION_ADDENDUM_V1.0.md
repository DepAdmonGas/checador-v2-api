# M11 — Incidence authorization policy addendum V1.0

**Status:** Owner-authorized implementation addendum, 2026-12-07. The frozen M11 and P3G base contracts remain unchanged.

## Canonical rule set

Each new policy version may persist exactly these six type codes as a JSON object from code to boolean `requires_direction_approval`: `AUTHORIZED_LATENESS`, `AUTHORIZED_EARLY_DEPARTURE`, `VACATION`, `PERMISSION`, `DISABILITY`, and `OFFICIAL_MISSION`. Unknown, missing, duplicated, non-boolean, or malformed entries are rejected when supplied. A missing rule set on a later policy version inherits the last valid canonical set; if there is no valid prior set, the value remains `NULL` and no direct authorization is permitted. The initial approved values are `false,false,true,true,true,true` in the order above.

## Authority, scope, and versioning

Only an authenticated Direction user (institutional position 13) with effective capability `checador.configuracion.incidencias_autorizacion.editar` may change this field. The check uses the fresh user/position grant decision and the existing canonical locality resolver; a visible title or client-provided actor is not authority. Existing M11 policy-edit capability remains independently required for the policy version. Reads continue under `checador.configuracion.leer`.

Rules are prospective and append-only. M11’s existing locality row lock serializes version allocation. The effective version is selected by locality and local effective date at incidence creation. The authorized Portal3 writer stores its `id` on every newly created/corrected/authorized M06 revision. A revision with NULL policy is historical or unconfigured and cannot gain direct Encargado authority retroactively. Later M11 versions never change a pinned revision.

The writer accepts `incidence_authorization_rules` as an array of six `{type, requires_direction_approval}` objects, rejects duplicates and incomplete sets, stores canonical JSON, includes the value in idempotency comparison, reads it back in the transaction, and records `INCIDENCE_RULES_VERSIONED` in the existing `op_rh_v2_m11_configuration_audit` table. The same GET policy representation returns the parsed rule map.

## First policy initialization

After the additive migration is installed, an authorized Dirección user with the exact ACL capability and locality scope creates the first policy for a locality through the existing `POST /api/v2/attendance-policies` writer. The request must include a future `effective_from_local_date` and the complete canonical `incidence_authorization_rules` list below. Use the normal required M11 fields, a fresh `Idempotency-Key`, and the authenticated institutional JWT; do not write SQL directly. The response must be HTTP 201 (or an identical idempotent replay) with `incidence_authorization_configured: true`, and `GET /api/v2/attendance-policies?workplace_id=…&effective_date=…` must return the same six booleans before the configuration is considered initialized.

```json
[
  {"type":"AUTHORIZED_LATENESS","requires_direction_approval":false},
  {"type":"AUTHORIZED_EARLY_DEPARTURE","requires_direction_approval":false},
  {"type":"VACATION","requires_direction_approval":true},
  {"type":"PERMISSION","requires_direction_approval":true},
  {"type":"DISABILITY","requires_direction_approval":true},
  {"type":"OFFICIAL_MISSION","requires_direction_approval":true}
]
```

## Lifecycle and application

Under the approved initial matrix, an authorized Encargado may create ACTIVE revisions only for the two direct categories, with mandatory reason, actor, locality/worker scope, and policy reference. VACATION, PERMISSION, DISABILITY, and OFFICIAL_MISSION begin pending; only a separate authorized Direction actor may authorize or reject them with reason. Self-authorization is prohibited. Corrections create new revisions; rejection, cancellation, and revocation preserve prior rows. API remains a reader/materializer of Portal3-owned M06 records; its six M06 POST routes remain closed.

Only a current ACTIVE revision with valid provenance, approved actor separation, matching policy locality/version, matching canonical type rule, and authorized application scope can be materialized by the canonical evaluation. Pending, rejected, cancelled, revoked, stale, or NULL-policy revisions do not justify attendance. Materialization is idempotent per scheduled shift and revision; reevaluation preserves prior evaluation/application history and never modifies raw punches or objective metrics.

## Errors and persistence

Missing/invalid rules: `INVALID_INCIDENCE_AUTHORIZATION_RULES` (400). Missing effective rules or policy provenance for direct authority: deny closed (`INCIDENCE_POLICY_UNCONFIGURED`, 422). Stale M06 revision and concurrent policy version conflicts remain 409. Out-of-locality access remains 403. Writes require transaction, unique version/idempotency constraints, readback, and M11 audit insert before commit.

## Initialization procedure

Use the existing API writer `POST /api/v2/attendance-policies` with the existing required M11 fields, a future `effective_from_local_date`, `Idempotency-Key`, and all six rule objects with the approved matrix. The authenticated Direction account must hold both existing M11 edit capability and the new specific rule capability for the target locality. Verify the 201 response and then `GET /api/v2/attendance-policies?workplace_id={canonical_locality_id}&effective_date={date}`. This procedure is for authorized Portal3 integration; it is not a production initialization or a direct SQL write.

## Migration and compatibility

Apply `2026_12_07_000001_add_incidence_authorization_policy_provenance.sql` after M11 and M06 tables exist. JSON rules and revision policy FK are nullable; historic rows remain NULL, all prior readers can ignore the new fields, and prior writers continue to work with the additive schema. The rollback file drops the new association and field and must not be used once pinned revisions exist.
