# Analysis — 008 Reports & Statistics (speckit-analyze, 2026-11-06)
Saved by coordinator from the tasks agent report.

**Tasks**: 52. **MVP**: Foundational + US1 (comparison from aggregates), then other P1 (gender, subjects, lists gate) before opening. PDF export (T043) hidden while `PdfRenderer::available()` is false.
**Findings**: 0 critical.

| Severity | Finding | Resolution |
|---|---|---|
| HIGH | Needed queue worker | Stale-marker + scheduled `reports:rebuild-aggregates --stale` |
| HIGH | Read `assessment_periods` | → `operational_windows.period_key` |
| HIGH | Indexes on `results`/`result_lines` | → `enrollment_results`/`subject_results` |
| HIGH | Approval vocabulary mismatch with 005 | `ResultRow.approval_state` (PRELIMINARY/APPROVED), `stat_outcome` |
| MEDIUM | Capabilities mapping | PASS_FAIL_LISTS, GENERAL_SHEET |
| MEDIUM | Imported years slices | Created on `HistoricalImportExecuted` |
| LOW | Response envelope | adds `status`, `code` |

**Remaining**: "رئيس وحدة الامتحانات" = existing role `hq_exams_director` — attach report permissions to it too (coordinator note); (resolved 2026-11-06, INTEGRATION §11: C-2 tie style = DENSE 1,2,2,3 in T001/T031/T033 and 003 policy `reports.tie_mode`; C-20 outlier threshold 30 confirmed); verify 003 ships `reports.top_students_count` (T003).
