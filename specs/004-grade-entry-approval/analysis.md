# Analysis — 004 Grade Entry & Approval (speckit-analyze, 2026-11-06)

Saved by coordinator from the tasks agent report (agent could not write files). Original A-xx ids cited in tasks.md map to the findings below in order (A-01 … A-12).

**Tasks**: 102 — Setup 4, Foundational 20, US1 12, US2 10, US3 8, US4 5, US5 9, US6 8, US7 4, US8 7, US9 8, Polish 7.
**MVP**: Setup + Foundational + US1. Smallest releasable increment (module still closed): US1–US4.
Includes FeatureSwitch fail-closed tests, 23-branch load harness S1–S5 (p95 ≤ 5 s burst, 0 lost writes), migration rehearsal, changelog 2.9.0, SOP, ReleaseVersionAndSopTest.

## Findings (0 critical, 5 high fixed, 5 medium, 2 low)
| ID | Severity | Finding | Resolution |
|---|---|---|---|
| A-01 | HIGH | research.md used `unlock.decide` | → `marks.unlock_decide` |
| A-02 | HIGH | spec.md named non-existent `AssessmentPeriod` | → `operational_windows.period_key` |
| A-03 | HIGH | research R3 per-entry audit fallback (removed by INTEGRATION) | Removed; `AuditLedger::recordMany` only |
| A-04 | HIGH | IMPORT-source sheet behaviour, `MarkReader` / `MarkSheet::isApproved` for 005 lacked tasks | New tasks added |
| A-05 | HIGH | FeatureSwitch ownership not tasked | New tasks (004 owns) |
| A-06 | MEDIUM | FR-010 testable only with fake roster resolver until 005 binds real one | Fake resolver in tests |
| A-07 | MEDIUM | SC-001 (40 students < 10 min) is manual | Manual QA step in quickstart |
| A-08 | MEDIUM | `RulesEngine::compute` → `RuleEngine::evaluate`; `audit:verify` → `audit:verify-chain` | Fixed in plan/research |
| A-09 | MEDIUM | `BranchExamCode` → `branches.exam_center_code` | Fixed |
| A-10 | MEDIUM | Closed-module rollback text said 403 | → 423 |
| A-11 | LOW | BusyRetry location | `app/Support/Database/BusyRetry.php` (shared with 005) |
| A-12 | LOW | T049 needs existing official-signatories service located | Resolve during implementation |
