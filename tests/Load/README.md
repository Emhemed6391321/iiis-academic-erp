# Load harness for grade entry and approval (feature 004, tasks T092 to T095)

Release gate (research R6, SC-006). Not part of the default PHPUnit suite: `phpunit.xml` only scans `tests/Unit` and
`tests/Feature`, and nothing in this folder ends in `Test.php`. Only `tests/Unit/Load/LoadGuardTest.php` (the safety guard)
runs with the suite.

| File | Purpose |
|---|---|
| `LoadGuard.php` | Refuses any database that is not a dedicated load-test file |
| `seed_load_fixtures.php` | Builds branches, users, students, enrollments and sheets inside the dedicated file |
| `marks_load.php` | Scenarios S1 to S5, client-side ledger, oracle, report |
| `server_router.php` | Router for the `php -S` workers the harness starts (database binding check, busy counter, S5 fault injection) |

## Safety: the harness never touches a real database

Every entry point (seeder, harness, and each server worker) runs `LoadGuard::check()` first. A path is accepted only if:

1. it is passed explicitly with `--db=<path>` (or `LOAD_DB`); there is no default;
2. the file name contains `load` and ends in `.sqlite`, `.sqlite3` or `.db`;
3. it does not resolve (after `..`, symlinks, case folding) to `database/database.sqlite` or to the `DB_DATABASE` of the app's `.env`;
4. it is inside the system temp directory. Anywhere else (for example a restored production backup kept on another drive)
   needs the explicit `--i-know-this-is-a-copy` flag. Rules 1 to 3 still apply with the flag (the live database files are refused
   even with it). The application's own `database/` directory is refused unless the flag is given.

On top of the path check, the harness starts its workers with `DB_DATABASE` set in the process environment (environment wins
over `.env`), and each worker refuses to serve if the framework is not bound to exactly that file. The harness only reads the
database itself (read-only PDO handle) for the oracle; all writes go through the HTTP API. The seeder is the only writer
(it opens the dedicated file through the framework after the guard passed and verifies the connected file name).

## Running locally (throwaway database)

```
# 1. build fixtures (23 branches x 3 levels x 100 students here; the gate uses --per-level=500, the default)
php tests/Load/seed_load_fixtures.php --db=%TEMP%\marks_load_dev.sqlite --branches=23 --per-level=100 --fresh

# 2. dev run (reduced profile, NOT a gate result): 4 php -S workers on ports 8710..8713
php tests/Load/marks_load.php --db=%TEMP%\marks_load_dev.sqlite --servers=4 --s1-seconds=90 --s3-seconds=90 --report=%TEMP%\dev-report.md

# 3. delete the file (and its -wal / -shm) when done
```

Re-seed with `--fresh` before every run: S3 and S5 act on sheets that must still be untouched. Exit code 0 means every
executed scenario met its thresholds; the report says "DEV RUN" unless `--gate` is passed (and `--gate` refuses reduced profiles).

Seeded users: `load.bNN.a@load.test` (branch manager) and `load.bNN.b@load.test` (branch exams officer) for each branch,
`load.hq.director@load.test` (studies and exams director) and `load.hq.exams@load.test` (central exams director), all with
password `LoadTest#2026`. They exist only inside the dedicated file.

## Running the gate on a restored production backup COPY (T095)

Never run this against the live database or the live server. Steps for the operator:

1. Restore the latest production backup to a NEW file on a staging machine that has the same release code and PHP version
   as production, for example `D:\restore\marks_load_prod_copy.sqlite`. The name must contain `load`.
2. Seed the fixture on that copy (it runs pending migrations, opens the `marks_entry` switch for that file only, adds a fixture
   year `2031-2032`, branches up to 23, users `load.*@load.test`, students, enrollments and sheets):
   `php tests/Load/seed_load_fixtures.php --db=D:\restore\marks_load_prod_copy.sqlite --i-know-this-is-a-copy --branches=23 --per-level=500`
3. Serve that copy with the production stack (FrankenPHP classic mode, same worker count, same `config/database.php`), with
   `DB_DATABASE` pointing at the copy in the server's environment, on a staging port.
4. Run the harness against it, without starting its own workers:
   `php tests/Load/marks_load.php --db=D:\restore\marks_load_prod_copy.sqlite --i-know-this-is-a-copy --gate --no-servers --base-url=http://staging-host:PORT`
   In this mode the harness cannot see the server's busy counter, so "busy retries" is reported as 0 and must be read from
   the server's error log (`database is locked` / `retry_later`); S5 fault injection also needs the router, so run S5 on a
   dedicated worker started with `php -S ... tests/Load/server_router.php` (or accept S5 as a unit-level check, see below).
5. Attach the generated `specs/004-grade-entry-approval/load-report-<date>.md` to the release record and tick T095.

For a self-contained rehearsal that includes busy counting and S5 injection, step 3 and 4 can be replaced by the harness's
own workers (`--servers=N`) on a machine whose PHP is 8.4 or newer, but those are single-threaded PHP built-in servers and
do not equal FrankenPHP concurrency.

## Scenarios and gate thresholds (T093)

| Scenario | Load | Pass thresholds |
|---|---|---|
| S1 sustained | 46 users, each loops {GET sheet, save 40 cells} every 20 to 40 s for 10 min | p95 save <= 1.5 s, p99 <= 3 s, 0% errors, busy retries <= 2% of requests |
| S2 burst | all 46 users POST a 60-cell save at the same instant, 10 rounds | p95 <= 5 s (SC-006), max <= 10 s, 0 lost or partial writes |
| S3 mixed | S1 plus 23 branch approvals, 5 central approvals, 10 seat generations, 5 unlock decisions | 0 duplicate seats, approvals consistent, p95 <= 5 s, approve/lock <= 2 s, seat generation <= 10 s |
| S4 conflict | 2 users per branch save the same 20 cells at the same instant | exactly one winner (200) and one loser (409 carrying the current values) per pair, 0 silent overwrites |
| S5 audit failure | the auditor throws in 5% of saves (injected by the harness router) | every injected failure is a failed save and leaves 0 changed marks |

Notes on how they are driven: the two users of a branch work on disjoint sheets in S1, S2, S3 and S5 so that 409s only occur where
they are the point (S4). Preparation for S3 (filling and branch-approving the sheets that the operations later approve, and filing
the unlock requests) is not measured. Branch approvals in S3 act on sheets that were completely filled in the preparation step.

## Oracle (T094), run after every scenario

* Client-side ledger of every cell the harness changed (value, status, version) compared with 100% of the `marks` rows. Cells the
  harness never touched must still be at their initial state, so stray or partial writes are detected. A save whose outcome is
  unknown (transport error) is accepted in either state and listed in the detail.
* `php artisan audit:verify-chain --json` against the dedicated database must report `intact=true`.
* `COUNT(system_audit_trails WHERE entity_type='mark')` since the start equals the number of changed cells in the ledger.
* Seat numbers unique per (year, branch, level).
* p50/p95/p99/max per request kind, status code counts, first failing body per kind, busy back-off count (from the router) and the WAL size.

The report is written to `specs/004-grade-entry-approval/load-report-<date>.md` (override with `--report=`). Re-run the gate on any change to
`MarkWriter` or the auditor.

## What is simulated, and the limits

* Real HTTP, the real login form with CSRF token and session cookie, the real middleware stack (including the 60 requests per minute
  per user throttle), real SQLite WAL with the production `config/database.php`.
* `php -S` handles one request at a time per process. `--servers=N` runs N processes on consecutive ports and spreads users over them, so
  at most N requests are in flight; the others wait in the TCP backlog and that wait counts in the latencies. A meaningful gate therefore
  uses the production server (`--no-servers --base-url=...`, see above). The built-in worker option `PHP_CLI_SERVER_WORKERS` is not available on Windows.
* Laravel honours `transaction_mode => IMMEDIATE` only on PHP 8.4 and newer (production runs 8.5). On an older PHP the router emulates it
  so that local numbers are not distorted by instant "database is locked" errors that production would not produce; the report states when this applies.
* Busy back-offs are counted via `BusyRetry::$sleeper` inside the router only. `busy_timeout` (15 s) absorbs most contention before
  `BusyRetry` ever sees an error, so a low count does not mean low contention; look at the latencies.
* S5 injects the failure by wrapping `MarksAuditor` in the router (container `extend`); no application code is changed by the harness.
* Fixture students are fictional (`LDACN-` academic numbers, national ids starting with 9). Legacy years and other modules are not exercised.
