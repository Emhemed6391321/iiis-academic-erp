# Analysis — 007 Historical Import (speckit-analyze, 2026-11-06)
Saved by coordinator from the tasks agent report.

**Tasks**: 67. T001 = VPS checks (queue worker/cron, PHP upload limits, free disk).
**MVP**: full P1 chain on a ≤5,000-row batch (templates, staging, validation, matching, approval, chunked execution, legacy-number search). Rollback (US11) required before first prod run. Gates: load test T060/T061, rehearsal on restored prod backup T065.
**Findings**: 0 critical.

| Severity | Finding | Resolution |
|---|---|---|
| HIGH | `results` table name | → `enrollment_results` / `subject_results` |
| HIGH | Migrations `2026_11_*` | → `2027_01_05_*` window |
| HIGH | `subjects.is_historical` | → 003 `kind='LEGACY'` |
| HIGH | Spec "Depends on" omitted 001, 005 | spec.md fixed |

**Remaining**: C-1 audit per chunk (client); branch_id for newly created historical students (T002 proposes branch of latest enrollment — confirm); `students.view` permission existence (T048); branch codes 201..320 gaps for Tripoli/West (C-16). plan/research/quickstart keep stale wording — tasks.md authoritative.
