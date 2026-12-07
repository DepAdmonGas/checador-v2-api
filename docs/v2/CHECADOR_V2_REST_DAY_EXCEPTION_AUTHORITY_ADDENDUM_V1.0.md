# Rest-day scheduling and administrative exception addendum V1.0

**Status:** Owner-authorized 2026-12-07. Applies only through the existing scheduling and canonical administrative evaluation mechanisms.

Ordinary prospective weekly scheduling and normal day-off assignments remain available to an authorized Encargado under `checador.programacion.editar` and existing locality scope. This permission does not authorize an exceptional retrospective change or administrative reclassification of a past rest day.

Direction-only exceptions include worked rest days, administrative justification of punches recorded on a rest day, retrospective schedule changes that affect a completed day's classification, and other exceptional reclassification. They require a distinct effective Direction capability, specific reason, actor provenance, target shift/locality validation, expected-version concurrency, append-only history and readback. A valid exception must not change raw punches or claim missing physical attendance. No M06 category is created for rest days. Without a canonical exception record, preserve the ordinary DAY_OFF result and do not infer approval from scheduling edits.
