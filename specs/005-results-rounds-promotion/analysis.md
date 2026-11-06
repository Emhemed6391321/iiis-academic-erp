# Analysis — 005 Results, Rounds & Promotion (speckit-analyze, 2026-11-06)

Saved by coordinator from the tasks agent report (agent could not write files). Original A-xx ids cited in tasks.md map to the findings below in order (A-01 … A-14).

**Tasks**: 106 — Setup 5, Foundational 19, US1 14, US2 8, US3 8, US4 7, US5 7, US6 5, US7 23, Polish 10.
**MVP**: US1. First releasable increment: US1 + US2 + US3 + US7.
Includes rollover kill-and-resume (SIGKILL) rehearsal on restored prod backup, ResultGate matrix, 410 guard on legacy rollover, changelog 2.10.0, SOP, ReleaseVersionAndSopTest.

## Findings (0 critical, 6 high addressed, 5 medium, 3 low)
| ID | Severity | Finding | Resolution |
|---|---|---|---|
| A-01 | HIGH | Spec default for excused absence = special exam; INTEGRATION seeds SECOND_ROUND | Changed to SECOND_ROUND (per-year setting); C-10 confirmed per-year setting |
| A-02 | HIGH | research R2: evaluator delegates to engine | Now pure mapper over `LevelResult.outcome` |
| A-03 | HIGH | Stale `AssessmentPeriod`, `ACTIVE`, round-cycle wording | Corrected |
| A-04 | HIGH | No request types for rollover-run decision, recompute approval, year close/reopen | Use `RESULTS_APPROVAL` + `payload.kind`; controllers enforce specific permission (confirm with INTEGRATION) |
| A-05 | HIGH | Rollover must not change source enrollments yet 005 writes outcome statuses | Fingerprint covers immutable fields only; `annual_status` only via `EnrollmentLedger::changeStatus` |
| A-06 | HIGH | `ResultsReadModel`, `YearCloseGuard`, `AdmissionRulesService` target-year Intisab age, 410 legacy guard lacked tasks | Tasks added |
| A-07 | MEDIUM | `rollover_v2` had no default | Seeded ON → legacy rollover returns 410 from deploy day |
| A-08 | MEDIUM | 004 must refuse new sheets for a closed year | Task T094 |
| A-09 | MEDIUM | FR-029 Intisab annual renewal has no mechanism | RESOLVED (N-2): rollover creates PROVISIONAL INTISAB enrollment; branch confirms in registration window; unconfirmed = dropout (T107-T108) |
| A-10 | MEDIUM | Quickstart paths | Now `/api/v1` |
| A-11 | MEDIUM | research R6/R8 old wording (`WITHDRAWN`, `CANCELLED`, `results.close_year`) | Tasks follow INTEGRATION |
| A-12 | LOW | RESOLVED 2026-11-06: C-3, C-10, C-11, C-13, C-17 (INTEGRATION §11) | Seeded as per-year settings |
| A-13 | LOW | T100 SIGKILL rehearsal needs 004 live | Release blocker |
| A-14 | LOW | Appeal day counting assumption (announcement = day 1) | RESOLVED C-3: `appeals.day_counting` is a setting (3 values), seeded ANNOUNCEMENT_IS_DAY_1 |

## Remaining — resolved 2026-11-06 (INTEGRATION §11)
- C-3 appeal day counting is a setting (003 T093a); T049 covers 3 modes. N-2 Intisab renewal: FR-029 + T107/T108 + PROVISIONAL status. C-9/C-13/C-14 confirmed. Nothing open from the client list.
