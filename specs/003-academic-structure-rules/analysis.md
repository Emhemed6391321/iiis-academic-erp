# Analysis — 003 Academic Structure & Rules (speckit-analyze, 2026-11-06)

**Scope**: spec.md, plan.md, research.md, data-model.md, contracts/, tasks.md (T001–T133) vs constitution v1.0.0 and docs/studies-exams/INTEGRATION.md.

## Coverage
- All 78 FRs and SC-001..SC-012 map to ≥1 task.
- Tasks: Setup 5, Foundational 27, US1 13, US3 10, US2 9, US4 17, US5 8, US6 4, US7 7, US8 15, US10 2, US9 3, Polish 13 = 133.
- MVP: Setup + Foundational + US1 + US3 + US4 + US5 (enough for 004 to consume `RuleSetResolver`). Shippable release: all P1 + US8 (004 also needs US2 migration 09 and US8 migration 10).

## Findings
| Severity | Finding | Resolution |
|---|---|---|
| HIGH | Spec/research said 003 creates both roles; INTEGRATION assigns `hq_studies_exams_office_director` to 002 | Tasks attach only (migration 13 `firstOrFail`); spec terms, US10 intro, FR-072 patched |
| HIGH | research used retired `recordPromotion()` and temporary `SystemAuditTrail` adapter | Tasks use `EnrollmentLedger::createFollowUp` and `AcademicAudit` over `AuditLedger` |
| HIGH | No task guarding additive/portable/ordered migrations (K-8, FR-075) | Added T132 |
| HIGH | No audit-coverage-per-mutation test (SC-004, FR-070) | Added T133 |
| HIGH | `source` vocabulary (R9) missing `REGISTRATION` | Asserted in T101/T104 |
| MEDIUM | Spec Key Entities listed `AssessmentPeriod`, `BranchExamCode` | Patched to `operational_windows.period_key`, `branches.exam_center_code` |
| MEDIUM | FR-063/Q-005b per-type age vs `registration_age.intisab_min_age` | FR-063 patched |
| MEDIUM | quickstart `backup:restore-rehearsal` vs INTEGRATION `iiis:rehearse-migration` | T129 uses 001's command |
| MEDIUM | Path of 002 `RegistrationEnrollmentService` unknown | T001 gate verifies; T111 "path per 002" |
| MEDIUM | Deletion-guard rows bundled before tables exist | Split across T053, T074, T107 |
| LOW | US3 ordered before US2 (equal priority); T129, T085 may exceed 2h | Noted in tasks.md dependencies |

## Remaining
- Client confirmations C-7..C-15 remain `SEED_ASSUMPTION` review items; rule packs never auto-publish.
- research.md R9/R11 and quickstart §5 still carry superseded names — INTEGRATION.md wins.
- External gates G1/G3 (001 and 002 live) are verified only by T001 and T131.

### Resolved 2026-11-06 (INTEGRATION §11)
- C-3 `appeals.day_counting` is a setting (ANNOUNCEMENT_IS_DAY_1 / NEXT_DAY / WORKING_DAYS), seeded ANNOUNCEMENT_IS_DAY_1 editable; UI task T093a added.
- C-7 computer/English minimum per year per subject (32 seeded, no global value).
- C-12 `raise_scope=SUBJECT_TOTAL_AND_EXAM_MIN`; golden case G8b added to T020.
- C-14, C-9, C-10/C-11, C-13 confirmed; C-7/C-12 no longer pending client confirmation (still editable drafts).
