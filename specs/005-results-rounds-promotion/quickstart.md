# Quickstart — 005 (developer verification)

Prereqs: 001, 003, 004 available; work on a **copy** of the DB.

1. `php artisan migrate --pretend`, then `migrate` twice. Open module `results_rollover` via the GM module setting.
2. Fixture (artisan seeder in tests): two years with different `YearPolicy` (absence limit 4 vs 3; excused-absence route SPECIAL vs SECOND); branch A with 6 enrollments covering: all pass, one fail, 4 unexcused absences, excused absence, fail in round 2, level-3 pass.
3. Compute: `POST /api/v1/results/compute {branch, year, round}`; verify subject/enrollment results, `rule_set_version_id` stored; an enrollment with an unapproved sheet → listed as incomplete, no result row.
4. Change the policy value in the fixture and recompute (via a recompute run with preview + approval): decisions change without code changes (SC-002).
5. Rounds: confirm assignments; 004 round-2 sheet roster = failed subjects only.
6. Release: branch-ready → branch pulls general sheet OK, lists 403 → HQ approves → lists OK → announce → appeal window starts; file appeal day 1 OK, after the deadline 422, passed-subject 422, 4th subject 422.
7. Appeal correction → 004 unlock request created (no direct update) → after the cycle the enrollment result is recomputed and audited.
8. Change requests: exceptional year / suspension / type change → HQ decision `AD-…` → applied; no effect before approval.
9. Rollover: `POST /api/v1/rollover/runs` (plan) → inspect dry run (blocked list with reasons, two-consecutive-fail rows) → verify backup record → `rollover:run {run}`; kill it mid-run and run again: no duplicates, resumes; reconciliation balances; source fingerprints unchanged; second branch unaffected.
10. Overdue: set `deadline_at` in the past → `rollover:warn-overdue` creates one `BranchNotice` per day.
11. Close year → rule-set frozen, new compute/recompute blocked; reopen requires decision.
12. Run `php artisan test --filter=Results|Rollover`; performance test `tests/Feature/Rollover/RolloverPerformanceTest` (500 enrollments, < 5 min SC-005, target < 60 s).
13. Release: changelog + SOP entries; migration rehearsal on restored backup (plan.md); backup before deploy.
