> **Aligned with INTEGRATION.md** (2026-11-06) - API prefix `/api/v1/marks`; `MarksAuditor` is a test seam over `AuditLedger`. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Quickstart — 004 (developer verification)

Prereqs: 001 and 003 merged (or their test doubles bound), testing SQLite in WAL.

1. Migrate a **copy** of the DB: `php artisan migrate --pretend`, then `php artisan migrate` twice (second is a no-op).
2. Open module `marks_entry` via the GM module-state setting.
3. Fixture: rule-set version (limits 80/20, central for S2), 3 enrollments, open period for branch A.
4. Manual path (reuse the existing Tripoli branch_manager QA account; do not create another):
   a. POST `/api/v1/marks/sheets` → enter 40 / ABSENT_UNEXCUSED / CHEATING → save → reload: values + versions persisted.
   b. Enter 85 on a max-80 cell → 422, nothing saved.
   c. Approve with an empty required cell → 422 listing students; fill → approve → `branch_approved`; edit → 423 with unlock hint.
   d. As office director approve central (S2 sheet); an S1 sheet is absent from the queue.
   e. Request unlock for one cell → director approves → only that cell editable → edit → reapprove → locked; `AD-…` number issued.
   f. Generate seat numbers twice → identical; add a student → next sequence only.
   g. Second browser tab edits the same cell → 409 with the current value.
5. Audit: the 001 chain-verify command passes; each change shows the 7 fields; make `MarksAuditor` throw (test double) → save fails and the mark is unchanged.
6. Tests: `php artisan test --filter=Marks`. Load test on a restored-backup copy: `php tests/Load/marks_load.php --base=http://localhost:8000 --scenario=all` → thresholds in research.md R6.
7. Isolation: `MarksBranchIsolationTest` (every route × foreign-branch user).
8. Release: changelog version + SOP entries; `ReleaseVersionAndSopTest` green; backup; deploy.
