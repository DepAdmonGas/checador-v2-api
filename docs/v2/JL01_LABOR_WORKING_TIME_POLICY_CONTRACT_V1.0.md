# JL01 — Labor Working Time Policy Contract V1.0

**Status:** OWNER-APPROVED FOR SCOPED JL01 IMPLEMENTATION; labor-counsel interpretations remain pending
**As-of review date:** 2026-12-07
**Component:** LaborWorkingTimePolicyService
**Architecture Freeze:** Unmodified; no operational integration authorized
**Scope:** Mexico federal labor rules for workers governed by Constitution Article 123(A) and the Federal Labor Law (LFT), as applicable

## 1. Purpose and limits

This contract specifies a deterministic, read-only policy component that selects approved working-time rules by effective civil date and returns limits and rule references. It is not a legal opinion, time clock, attendance evaluator, payroll calculator, authorization system, or source of worker/employer facts.

The service will not decide whether observed time was scheduled, worked, confirmed, authorized, extraordinary, or payable. It will not alter PunchEvents, schedules, Journey results, administrative evaluations, M11 policies, legacy attendance, or payroll. It will not access a database or external service.

No result may state legal compliance when an unresolved legal or business decision affects that result. Such results carry a pending/indeterminate state and reason.

## 2. Normative sources

1. Constitution Article 123(A), sections IV and XI, and transitory clauses 1–4, as amended by the decree published 2026-03-03: [DOF decree, record 5781417](https://dof.gob.mx/nota_detalle.php?codigo=5781417&fecha=03/03/2026).
2. LFT Articles 58–61, 63–66, 68–71, 73–75, 132(XXXIV), 994(IV Bis), and transitory clauses 1–7, as amended by the decree published 2026-05-01: [DOF decree, record 5786537](https://dof.gob.mx/nota_detalle_popup.php?codigo=5786537).
3. For unchanged definitions and rest/break provisions, LFT Articles 60, 63–65, 69–75 in the official Chamber of Deputies text, read with the 2026 decree: [Chamber of Deputies LFT text](https://portalhcd.diputados.gob.mx/LeyesBiblio/PortalWeb/Leyes/Vigentes/PDF/125_230421.pdf). That PDF identifies its consolidation date as 2021-04-23; the 2026 DOF decree controls where it amended the law.

This contract records the decrees and technical implications; it does not replace legal counsel's interpretation or later binding STPS rules.

## 3. Confirmed statutory rules

### 3.1 Ordinary weekly maximum

The transitory calendar sets the maximum ordinary weekly duration, effective January 1 of each listed year:

| Effective year | Weekly maximum | Internal seconds |
|---|---:|---:|
| 2026 | 48 hours | 172800 |
| 2027 | 46 hours | 165600 |
| 2028 | 44 hours | 158400 |
| 2029 | 42 hours | 151200 |
| 2030 | 40 hours | 144000 |

The maximum is not a target schedule. LFT Article 59 permits the parties to set a shorter duration and, by agreement, distribute working hours. A shorter contractual or collective condition must not be overwritten by this statutory ceiling.

### 3.2 Daily maximum and shift category

LFT Articles 60–61:

| Category | Local-time definition | Daily maximum | Internal seconds |
|---|---|---:|---:|
| Day | 06:00 inclusive to 20:00 exclusive | 8 hours | 28800 |
| Night | 20:00 inclusive to 06:00 exclusive | 7 hours | 25200 |
| Mixed | Day and night, with night period under 3.5 hours | 7.5 hours | 27000 |

A mixed shift with a night period of at least 3.5 hours is deemed night work. The statute defines categories and maxima; assignment of a category to a worker/shift remains an input from an approved source. The service must not infer a contractual schedule or resolve disputed time-zone/civil-time facts.

### 3.3 Rest during and between work periods

- LFT Article 63: a continuous workday includes a rest break of at least 30 minutes (1800 seconds).
- Article 64: if the worker cannot leave the workplace during rest or meal time, that interval counts as effective working time.
- Articles 69–70: at least one full-pay rest day for each six days worked; for continuous operations, the parties set the day by agreement.
- Article 71: Sunday work carries at least a 25% premium over ordinary day pay.
- Articles 73–75: work on weekly rest days and mandatory rest days has separate consequences and pay rules. JL01 exposes the category/reference only; it does not calculate wages.
- Article 74 enumerates mandatory rest days. They are distinct from an employer-selected weekly rest day.

An interval is not removed from observed/actual work merely because a break was scheduled. Whether it counts as effective time follows the statutory condition and evidence; missing facts leave the result indeterminate.

### 3.4 Extraordinary time

The 2026 LFT decree and transitory clause 4 establish this ordinary extraordinary-time maximum:

| Effective year | Weekly Article 66 maximum | Internal seconds |
|---|---:|---:|
| 2026 | 9 hours | 32400 |
| 2027 | 9 hours | 32400 |
| 2028 | 10 hours | 36000 |
| 2029 | 11 hours | 39600 |
| 2030 | 12 hours | 43200 |

Under LFT Article 66, ordinary extraordinary work is paid at 100% above ordinary wage and may be distributed up to four hours a day, on no more than four days in the period. Article 68 states workers are not obliged to work beyond the chapter's limits; it permits no more than four hours per week above Article 66's limit, with 200% above ordinary wage for that excess. Article 68 also caps ordinary plus extraordinary work at twelve hours a day. The constitutional text prohibits extraordinary work by persons under 18. LFT Article 65 separately addresses strictly necessary work during disaster/imminent danger; JL01 does not conflate it with Article 66 overtime.

**Evidence rule:** prior authorization is not a prerequisite for recognizing or recording time actually worked. If evidence supports actual work, the service may identify time beyond a limit as an observed/excess interval even when authorization is absent. Authorization, legal classification, and pay treatment remain separate facts/decisions. An unauthorized-hours flag cannot erase worked seconds or turn them into zero.

### 3.5 Electronic workday record

LFT Article 132(XXXIV), added by the 2026-05-01 decree, requires an employer to electronically record each covered worker's workday, including start and end times, and provide it to the authority when requested. The record has full evidentiary effect if it is established that worker and employer agreed to it. LFT Article 994(IV Bis) adds a 250–5,000 UMA penalty for an employer obligated to comply.

Transitory clause 5 makes the general STPS provisions for scope and exceptions effective 2027-01-01. A DOF search on 2026-12-07 for “registro electrónico de la jornada” returned no results; this is a search result, not proof that no applicable instrument exists. The scope/exceptions and any later publication must be rechecked in the DOF immediately before implementation and before any operational compliance claim. Until confirmed, JL01 reports record-scope state as unknown/pending, not “exempt” or “compliant.”

### 3.6 Preservation of salary and benefits

The Constitution's 2026-03-03 transitory clause 4 and the LFT 2026-05-01 transitory clause 7 prohibit reducing salaries, wages, or benefits because of the working-time reduction. JL01 does not calculate or mutate compensation.

## 4. Rules requiring legal interpretation

These issues remain pending until labor counsel approves a written rule:

1. How to test the weekly ceiling for a seven-day workweek containing dates on both sides of January 1, when the statutory ceiling changes.
2. Whether and how actual hours at multiple establishments of the same legal employer aggregate for daily/weekly limits, extraordinary limits, and record duties. A worker-level, employer-wide aggregate is a proposed conservative control, not a confirmed express rule in the cited provisions.
3. The reference week anchor and treatment of irregular, split, variable, or overnight schedules where the applicable legal week is disputed.
4. Handling of a shift crossing midnight, including the day to which daily limits and rest are attributed. Civil-time segmentation is technically necessary; the legal attribution rule is pending.
5. Interactions among shift-category daily limits, weekly ordinary distribution by agreement, extraordinary time, weekly rest, mandatory rest days, and collective/individual terms.
6. Applicability of STPS electronic-record rules and exceptions once operative general provisions are confirmed.
7. Emergency time under Article 65 and populations or activities governed by special statutes or Constitution Article 123(B).

For a range crossing an unresolved boundary, the service must return separate rule segments with an explicit unresolved evaluation state, or reject a compliance determination. It must never silently choose an interpretation.

## 5. Employer decisions and source facts

These are not created by statute or JL01 and must be supplied/approved by the employer or an authorized labor decision-maker:

- The worker's agreed daily distribution and contractual weekly hours when shorter than the statutory maximum.
- Applicable individual/collective instrument, shift category, agreed break, weekly rest day, workplace timezone, employer identity, and worker-to-employer relationship.
- Whether extraordinary work was requested or approved, by whom, and when.
- Which source is authoritative for each fact and what evidence supports confirmation.

A missing employer decision is represented as missing/unknown. It is not filled from the statutory ceiling, a nearby worker, station template, or attendance data.

## 6. Technical rules for the pure service

- PHP 8.x pure deterministic calculation; no database, I/O, clock reads, environment reads, globals, or calls to operational modules.
- Durations and limits are integer seconds. Calendar dates, local times, timezone identifiers, and UTC instants are distinct inputs; no implicit timezone conversion.
- Effective-dated policy is selected by supplied civil date using immutable rule records. Each result identifies policy ID/version, effective date, and SHA-256 fingerprint of canonical rules.
- The service returns limits and findings; it does not persist them. Any future consumer must store the selected version/fingerprint with its result.
- Distinguish at minimum: scheduled seconds, observed/worked seconds, confirmed worked seconds, ordinary ceiling, candidate excess seconds, authorized extraordinary seconds, and payable time. The policy service will not synthesize missing values or calculate payable time.
- Missing evidence yields PROVISIONAL/INDETERMINATE; never legal compliance.
- Negative durations, malformed dates, invalid time zones, overlapping policy versions, and unsupported years fail closed with explicit validation errors.
- Historical reproducibility requires immutable policy version and fingerprint. New rules append a version; they do not rewrite old result inputs or conclusions.
- No automatic integration, listener, route, batch, database writer, or invocation from Journey, Administrative Evaluation, M11, or the automatic processor.

## 7. Proposed service contract

Proposed class: LaborWorkingTimePolicyService.

Pure operations:
- Select a published policy version for a date.
- Return normalized statutory maxima and citations.
- Classify a local interval as day/night/mixed only when approved shift facts and timezone are supplied; otherwise return UNKNOWN.
- Split intervals at local midnight and effective-date boundaries for reporting while marking unresolved legal attribution.
- Evaluate only comparisons whose required inputs and interpretations are approved.

No API endpoint or persistence model is included.

## 8. Approval and implementation gate

The project owner approved this normative contract and the matching scoped JL01 authorization addendum on 2026-12-07. Implementation is limited to that authorization and the isolated feature branch. This approval is not labor-counsel advice: interpretations listed in §4 remain pending and cannot be encoded as legal pass/fail conclusions. The Architecture Freeze remains unchanged and the global implementation gate remains NO outside the scoped JL01 companion authorization.

## 9. Proposed test matrix

- Yearly limits 2026–2030, including one second below/at/above each boundary.
- Effective-date selection immediately before/at/after each January 1.
- Cross-year week returns pending/indeterminate; no silent weekly-cap selection.
- Day, night, mixed under 3.5 h, exactly 3.5 h, and above 3.5 h night portions.
- Daily maxima by category; weekly ordinary limits; extraordinary annual, daily, days-per-week, excess-over-Article-66, and combined daily limits.
- Overnight intervals across midnight and annual effective date; preserve actual seconds and mark attribution pending where required.
- Break counts as effective time when worker cannot leave; scheduled break never blindly subtracts observed time.
- Contractual weekly cap below law remains independent and is not raised to the statutory ceiling.
- Multi-establishment service is reported separately; global compliance remains pending until aggregation is approved.
- Unauthorized but evidenced work remains in worked seconds and is not discarded.
- Missing, contradictory, and provisional evidence never produces confirmed/payable/compliant states.
- Policy version/fingerprint selection; adding a new effective version does not alter prior-version results.
- Reject invalid inputs, policy gaps/overlaps, and unsupported dates.

## 10. Change control

Changes require a new contract version, dated source review, documented approval, and tests. No update to Architecture Freeze, master contracts, or operational modules is implied.
