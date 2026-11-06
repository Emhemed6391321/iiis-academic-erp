# Analysis — 002 Registration Fixes (speckit-analyze, 2026-11-06)

Saved by coordinator from the tasks agent report.

**Tasks**: 95 — Setup/gate 4, Foundational 21, US1 3, US2 14, US3 14, US4 9, US6 5, US5 5, US7 5, US8 3, US9 2, Polish 10.
**MVP**: Foundational + P1 stories (US1, US2, US3, US4, US6). Foundational is release-blocking for 003–008 (creates `hq_studies_exams_office_director` and the request registry). US1 alone is a small standalone fix.
**Gate**: not to production until 001 is live and a verified PREDEPLOY backup exists (G2, T001/T092).
**Coverage**: all 48 FR and 10 SC. Naming matches INTEGRATION (RegistrationEnrollmentService, 11 permissions, version 2.7.0, migrations 2026_11_12_*).

## Findings (0 critical, 3 high, 7 medium, 2 low)
| Severity | Finding | Resolution |
|---|---|---|
| HIGH | Assumptions said director role from 003 | spec.md fixed: 002 sole creator |
| HIGH | 5 MB vs 10 MB document limit | spec.md fixed: 10 MB |
| HIGH | research §7 listed retired `decide.grade_unlock`/`.results_approval` | Fixed |
| MEDIUM | US8.5 cross-ref | → 001 FR-028 |
| MEDIUM | Appendix A row 4 | ENROLLMENT_TYPE_CHANGE (current year) vs NEXT_YEAR_TYPE_CHANGE (005) |
| MEDIUM | Decisions branch isolation | Read-only BranchScope (T018) |
| MEDIUM | Untested edge cases | T044 (approval after window), T031 (failed upload keeps draft) |
| MEDIUM | 4th `'2006-01-01'` literal at scripts.blade.php:1997 | T027 |
| MEDIUM | Phones optional, non-Libyan basic-education cert | RESOLVED 2026-11-06: C-4 phones stay mandatory (seeded required:true), C-5 cert required (editable) (T015/T029) |
| MEDIUM | Removing `check.window:REGISTRATION` changes 403 to routing | Tests cover 3 window states |
| LOW | SC-010 needs pilot users | Accepted |
| LOW | ExceptionalRegistrationPayload storage | Student row + request payload |

## Remaining — all resolved (INTEGRATION §11, 2026-11-06)
- C-4 phones mandatory: spec FR-013, research, T029 updated.
- C-5 basic-education cert required for non-Libyans: confirmed.
- C-6: 90-day archive removed entirely (spec, plan, data-model, research, contracts, quickstart); T053 removed, `registration.rejected_retention_days` and `REGISTRATION_ARCHIVED_REJECTED` dropped; settings keys 7 -> 6.
