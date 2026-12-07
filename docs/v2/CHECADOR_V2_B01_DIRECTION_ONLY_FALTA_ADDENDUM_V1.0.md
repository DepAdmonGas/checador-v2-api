# B01 — Dirección only human FALTA addendum V1.0

**Status:** Owner-authorized 2026-12-07. Does not rewrite earlier valid confirmations or the immutable B01 base.

Definitive human confirmation of `FALTA` requires both the existing effective authorization capability `checador-v2-incidencias-autorizacion.editar` and fresh authenticated institutional position 13 (`DIRECCION_OPERACIONES_PUESTO_ID`) at request and transaction time. Position labels and caller-supplied identity are never trusted. Existing station/locality resolver and objective Level2 completeness gate remain mandatory. Encargado can read the evaluation and request review through the established workflow, but an evaluation request cannot create a final `FALTA` on their authority.

Direction's decision requires a reason and actor-scoped idempotency key, pins the current calculation revision under lock, preserves separation constraints and durable actor/position/reason attribution, commits atomically, and verifies persisted readback. Historical attribution columns remain NULL; past records are not rewritten. Automatic evaluation never confirms a final FALTA.
