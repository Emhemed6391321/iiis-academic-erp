> **Aligned with INTEGRATION.md** (2026-11-06) - names aligned: `RuleEngine::evaluate`, `EnrollmentLedger::createFollowUp`, `CentralResultsApproved`, `EnrollmentProgressionEvaluator`; `ResultsReadModel` offered to 006/008. See `docs/studies-exams/INTEGRATION.md`; that file wins on conflict.

# Contract — 005 internal services and cross-feature interfaces

## Pure evaluator (no DB)
```php
final class EnrollmentProgressionEvaluator {
  public function evaluate(array $subjectResults, AbsenceFacts $absence, EnrollmentFacts $facts, YearPolicy $policy, string $round): YearOutcome;
}
// YearOutcome: outcome, reasons[], round_assignments[{round, reason, subjects[]}], absence_blocks_round2:bool
```

## Computation
```php
ResultComputationService::computeForEnrollment(int $enrollmentId, string $round): EnrollmentResult|Incomplete
  // reads MarkReader::approvedMarksFor (004), builds rawMarks DTO, calls RuleEngine::evaluate(snapshot, marks, context) (003), then EnrollmentProgressionEvaluator, upserts results, audits old->new
ResultComputationService::computeBranch(int $branchId, int $yearId, string $round): ComputeReport  // chunks of 50 per tx
```
Listens: `MarkChangedAfterApproval` → set `STALE`; `SheetCentralApproved` → try compute.

## Gate
```php
ResultGate::allows(string $capability, int $branchId, int $yearId, string $round): bool
ResultGate::assert(...): void   // throws GateDenied(capability, state, required)
// route middleware: result.gate:<capability>; also called by 006 (documents) and 008 (reports)
```

## Rollover
```php
RolloverPlanner::plan(RolloverRun $run): PlanSummary                 // read-only dry run, writes rollover_items
RolloverExecutor::advance(RolloverRun $run, int $maxMillis = 4000): Progress   // chunked, idempotent, resumable
ReconciliationReporter::build(RolloverRun $run): Reconciliation       // balance identity + fingerprint check
RolloverGate::assertStudentMovable(Student $s): void                 // FR-036; called by student update/transfer/type-change endpoints
```
Required from 003: `EnrollmentLedger::createFollowUp(StudentEnrollment $source, int $levelId, string $type, int $toYearId, array $opts): StudentEnrollment` (insert-only, sets `previous_enrollment_id`, unique per student-year, syncs legacy student pointers), `freezeVersion(int)`, `freezeYear(int)`, `YearPolicy` snapshot keys listed in research R10.

## Enrollment changes
`EnrollmentChangeService::submit/decide/apply` wraps `AdministrativeRequestService` (new constants `TYPE_EXCEPTIONAL_YEAR`, `TYPE_ENROLLMENT_SUSPENSION`, `TYPE_ENROLLMENT_RESUME`, `TYPE_FILE_WITHDRAWAL`, `TYPE_NEXT_YEAR_TYPE_CHANGE`; `canDecide` keyed on `enrollment_changes.decide`; decision number insertion with unique-violation retry; `consume()` on apply).

## Consumed from 004
`MarkReader`, `SheetRosterResolver` (005 binds `RoundSheetRosterResolver`), `UnlockRequestService::createFromAppeal`, events `MarkChangedAfterApproval`, `SheetCentralApproved`, `UnlockCycleCompleted`.

## Consumed from 001
`AuditLedger::record/recordMany` (throws), backup record accessor (`path, sha256, taken_at`), chain-verify command.

## Events offered
`ResultsComputed`, `BranchResultsFinalized(academicYearId, branchId, round, releaseId, studyLevelIds[])`, `CentralResultsApproved` (class defined by 003; payload extended with branchId/round/releaseId), `ResultsChanged(academicYearId, branchId, ?studyLevelId, round, enrollmentIds[], cause)`, `ReleaseAnnounced`, `RolloverCompleted(run)`, `YearClosed(year)` (consumed by 006/008). Also offered: `App\Contracts\Results\ResultsReadModel` (INTEGRATION section 2) - 006 and 008 read results only through it.
