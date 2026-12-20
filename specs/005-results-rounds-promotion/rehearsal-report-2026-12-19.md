# Rollover rehearsal report, 2026-12-19 (T100, T101)

Run on a local copy of the live database taken 2026-12-11 (1,133 students), upgraded to the 2.24.0 migrations. Windows workstation, PHP 8.2, SQLite. No server contact.

Synthetic data: 3 branches x 500 enrollments in 2026-2027, 60% promoted, 20% repeat, 20% graduate. The 1,133 real enrollments have no results, so they were a natural "blocked" group.

| Step | Result |
|---|---|
| Start without a backup younger than 24 h | refused |
| Start after `iiis:predeploy-backup` | started; `backup_ref`, `backup_sha256` and `backup_verified_at` stored on the run, checksum equal to the snapshot manifest |
| Branch 1: process force-terminated mid-run | stopped at 125 of 500, no half-written item, no duplicate |
| Branch 1: `rollover:run` again | completed; the 125 finished items kept their time and target |
| Reconciliation of branch 1 | balanced: 635 = 300 promoted + 100 repeated + 100 graduated + 135 blocked; 400 targets expected, 400 found |
| Branches 2 and 3 while branch 1 was interrupted | untouched, still planned |
| Full run of 500 enrollments | 9 to 14 s (target under 60 s, limit 5 min) |
| Source enrollments (without the annual status, which the rollover sets), results, marks, sheets and student identities | same SHA-256 before and after |
| `rollover:revert` of branch 2 before any activity | source rows back to their earlier state; the 400 new-year rows are voided, not deleted |
| Full restore of the pre-run snapshot | 0.5 s; same SHA-256 as before the rollover; integrity ok |
| `audit:verify-chain` | intact after the runs and after the revert |

## Limits of this run

- Results were inserted as already approved. Computing results from marks was not part of it; that path is covered by the test suite only.
- The machine is not the server, so the times are indicative.
- The second-round path (send, central approval, announce, lists, public lookup) was walked in a browser on another copy on the same day with 6 synthetic students and worked.

## Finding: the 2027-2028 rules cannot be published as seeded

The draft rules of 2027-2028 fail validation: the way appeal days are counted is not set, and the Intisab marks still have a first term. A rollover needs published rules in the target year. Copying the 2026-2027 rules into 2027-2028 and publishing the copy worked.
