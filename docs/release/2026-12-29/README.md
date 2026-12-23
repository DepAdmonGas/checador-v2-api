# Checador V2 API — release candidate

**Prepared:** 2026-12-23
**Scope:** local source and SQL package review. No production, preproduction, Plesk, operational database, or service was changed by this release-preparation candidate.

## Package order

- `PRODUCTION_API_02/` is the canonical production SQL package. It supersedes `PRODUCTION_API_01/`, which is retained only as a historical validation record. Do not install both.
- `M06_PREPROD_FINAL/` contains a preproduction-scoped repair reference and isolated test procedure. It is not part of the production install order. Its target checks are fail-closed.
- The root `MIGRATION_MANIFEST.tsv` and `MIGRATION_DEPENDENCIES.md` describe the production candidate order and review gates. They are not execution authorization.

## Publication boundary

Environment-specific worker, attendance, and administrator-eligibility evidence is not included in the clean public candidate. Read-only operational diagnostics must be parameterized and run only by an authorized operator against the intended environment. They are not release inputs.

The repository contains no live policy rows, user grants, JWTs, credentials, biometric templates, PINs, or operational exports in this candidate. Test rows and IDs in isolated harnesses are synthetic.

## Deployment boundary

Publishing source does not authorize database migration, deployment, service activation, or gate changes. The API and Journey gates remain separate and default off. Before an environment change, validate its own schema, parent dependencies, database identity, least-privilege grants, secrets provisioning, backups, and rollback/recovery plan.
