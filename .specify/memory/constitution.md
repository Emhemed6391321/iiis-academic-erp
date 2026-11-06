<!--
Sync Impact Report
- Version change: template (unversioned) → 1.0.0
- Principles defined (all new): I. Zero Data Loss; II. Per-Academic-Year Configurable Rules;
  III. Branch Isolation & Least Privilege; IV. Protected Audit Trail;
  V. System Computes, Humans Enter Raw Marks; VI. Staged Approval Workflows;
  VII. Test & Release Discipline; VIII. Simplicity & Database Portability
- Added sections: Technology & Security Constraints; Development Workflow & Quality Gates; Governance
- Removed sections: none
- Templates: ✅ plan-template.md (Constitution Check derives gates from this file — no edit needed)
             ✅ spec-template.md (no mandatory section change)
             ✅ tasks-template.md (test/release tasks covered by Principle VII; no structural change)
- Deferred TODOs: none
-->

# منظومة المعهد التخصصي للدراسات الإسلامية — Constitution

Scope: the Laravel application serving الإدارة العامة للمعاهد الدينية (central administration)
and its branch institutes (المعهد التخصصي للدراسات الإسلامية - [الفرع]).

## Core Principles

### I. Zero Data Loss (NON-NEGOTIABLE)

- Academic records (students, enrollments, grades, results, decisions, issued documents, audit
  entries) MUST NOT be hard-deleted by application code. Use status changes, archiving, or
  reversal records instead.
- New foreign keys to academic records MUST use `restrictOnDelete`; existing cascading paths
  MUST be guarded at the application level before any delete action is exposed.
- Migrations MUST be additive (new tables/columns), guarded with `hasTable`/`hasColumn`, and
  idempotent. No migration may drop, truncate, or rewrite existing data without an explicit,
  reviewed data-migration plan and a verified backup.
- Every production deploy MUST take a database backup before `migrate --force`.
- Reference data a module needs MUST be seeded idempotently inside migrations (deploy seeds only
  whitelisted seeders).

Rationale: the system holds official, legally binding student records for many years; dev and
prod schemas have drifted before.

### II. Per-Academic-Year Configurable Rules

- Academic rules (max/min marks, coursework/exam split, pass conditions, semester merge,
  rounding/raising, rounds, second-round eligibility, absence thresholds, excuse handling,
  repeat/exceptional-year limits, grade bands) MUST be stored as data in a versioned rule set
  per academic year, per grade level, per course, and where needed per enrollment type.
- Rule sets are edited by authorized users (رئيس قسم/مكتب الدراسة والامتحانات) through the UI,
  and MUST be frozen once results for that year are centrally approved; later changes create a
  new version with an audit trail.
- Application code MUST NOT hard-code academic rule values. Defaults may be seeded as data.
- Historical years keep their own rules; recalculating a past year uses that year's rule set.

Rationale: rules changed across 2015–2027 and the client requires user-editable rules.

### III. Branch Isolation & Least Privilege

- Every new branch-owned model MUST apply the `BranchScope` global scope; manual `branch_id`
  filtering alone is not acceptable.
- Authorization is permission-based (DB-driven matrix). Every new endpoint MUST check a specific
  permission and MUST have a feature test proving another branch cannot read or write its data.
- New permissions MUST be created and attached to `super_admin` in the same migration.
- Existing role `name` values MUST NOT be renamed; new roles are added, display names may change.

### IV. Protected Audit Trail

- Every grade entry, edit, approval, unlock, result publication, rule-set change and document
  issuance MUST write an append-only, hash-chained audit entry containing: actor, timestamp to
  the second, entity, old value, new value, reason, request number (if any), approver (if any).
- Audit entries MUST NOT be updatable or deletable through the application, and MUST NOT be
  removed by cascades. A chain-verification command MUST exist.
- Audit write failures on grade/approval actions MUST fail the action (no silent swallowing).

### V. System Computes, Humans Enter Raw Marks

- Users enter only raw marks (coursework totals, exam marks, absence/cheating flags). Totals,
  percentages, grade bands, pass/fail, round eligibility, and final results MUST be computed by
  the rules engine from the applicable rule set.
- Official documents MUST render computed values only; derived values are never typed by hand.

### VI. Staged Approval Workflows

- Grade lifecycle: entry → branch final approval (locks) → central approval where the rule set
  requires it (e.g. semester 2, diploma, second round).
- After lock, a change is possible only via a central unlock request scoped to one student and
  one course, approved by مدير مكتب الدراسة والامتحانات; re-entry then re-locks.
- Actions requiring central approval (per the signed requirements form) MUST NOT take effect
  before approval, and MUST produce a serial-numbered administrative decision.
- Documents and promotion MUST be blocked until results are centrally approved.

### VII. Test & Release Discipline

- Every rule-engine behaviour, workflow transition, and permission MUST have PHPUnit feature
  tests; new code ships with its tests.
- Grade entry and import paths MUST pass a documented load test before release.
- Every release MUST add a version to `SystemChangelogSeeder` and SOP entries in
  `procedures.blade.php`; `ReleaseVersionAndSopTest` MUST pass.

### VIII. Simplicity & Database Portability

- New code MUST NOT use SQLite-specific SQL so a move to PostgreSQL remains possible.
- Prefer string status columns validated in PHP over DB enums/CHECK constraints.
- Reuse existing services, tables, and UI patterns before creating new ones; justify additions.

## Technology & Security Constraints

- Stack: Laravel 12, Blade + Alpine.js, SQLite (WAL, IMMEDIATE transactions) in production on
  FrankenPHP; Arabic RTL UI.
- Sequential numbers (decisions, documents, seat numbers) MUST be guaranteed by unique indexes
  and retry logic, not by row locks.
- QR codes and PDFs MUST be generated locally; no student data is sent to third-party services.
- Uploaded files MUST be validated by content, and sensitive files stored on a non-public disk.
- Offline operation is out of scope until explicitly re-approved.

## Development Workflow & Quality Gates

- Business source of truth: the signed and stamped requirements form (2026-11-03) prevails over
  the Word minutes; unresolved conflicts become configurable rules or explicit clarifications.
- Work proceeds through Spec Kit: specify → clarify → plan → tasks → analyze → implement.
- Each plan MUST include a Constitution Check against Principles I–VIII.
- Features ship behind module switches; closed modules stay closed until acceptance.

## Governance

This constitution supersedes conflicting practices. Amendments require a documented change,
a version bump (MAJOR: principle removal/redefinition; MINOR: new principle or material
expansion; PATCH: clarification), and an updated Sync Impact Report. Every plan and review
MUST verify compliance; deviations MUST be justified in the plan's Complexity Tracking table.

**Version**: 1.0.0 | **Ratified**: 2026-11-06 | **Last Amended**: 2026-11-06
