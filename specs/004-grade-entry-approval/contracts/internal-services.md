# Contract - cross-feature service interfaces used/offered by 004

> **Aligned with INTEGRATION.md** (2026-11-06) - rewritten with the final names; `docs/studies-exams/INTEGRATION.md` wins on conflict.

## Consumed from 003
```php
RuleSetResolver::effectiveFor(int $academicYearId): RuleSetSnapshot            // published version at sheet creation; NoEffectiveRuleSet if none
RuleSetResolver::limitsFor(RuleSetSnapshot $s, int $subjectId, string $enrollmentType, string $component): ?MarkLimits // max, min, required
RuleSetResolver::requiresCentral(RuleSetSnapshot $s, string $periodKey, string $round, int $levelOrder): bool          // policy.central_approval.required_period_keys
RuleSetVersionService::markUsed(int $versionId): void                          // first_used_at on first sheet
RuleEngine::evaluate(RuleSetSnapshot $s, StudentMarks $m, EvaluationContext $c): LevelResult   // pure; preview only in 004
PeriodAvailabilityService::isOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?CarbonInterface $at = null): bool // includes branch extensions
StudentEnrollment (table student_enrollments): id, student_id, branch_id, academic_year_id, study_year_id (=level), enrollment_type, annual_status ('ENROLLED' = active roster), department_id (section), seat_number (mirror of seat_numbers)
branches.exam_center_code (201..320)
```
Periods are rows of `operational_windows` identified by `(academic_year_id, period_key)`; there is no `AssessmentPeriod` class.

## Consumed from 001
```php
AuditLedger::record(AuditRecord $r): int          // throws AuditWriteFailedException
AuditLedger::recordMany(array $records): array    // 1..500, one chain-head read, all-or-nothing, inside the caller's transaction
SerialNumberAllocator::issue(...) / issueInt(...) // UR-YYYY-NNNNNN request numbers, seat sequence
```
`MarksAuditor` may exist as an interface for test doubles only; its production binding is `AuditLedger` (no own implementation). `AuditRecord` = eventType, entityType/entityId, old, new, reason, requestNo, approverId, actorId, branchId (+ description/payload). Command name: `audit:verify-chain`.

## Consumed from existing code
`AdministrativeRequestService::decide()` and `::consume()`. Add `AdministrativeRequest::TYPE_GRADE_UNLOCK = 'GRADE_UNLOCK'` registered in 002's `config/admin_requests.php` with `decide_permission = marks.unlock_decide` (not the generic `hasGlobalAccessScope()`); numbering through 001 `SerialNumberAllocator`.

## Offered by 004
```php
interface SheetRosterResolver {      // default: FIRST round = StudentEnrollment::active() of branch/level(/section)
  public function enrollmentsFor(MarkSheetKey $key): Collection;  // 005 binds the round-specific implementation
}
MarkReader::approvedMarksFor(int $enrollmentId, ?string $round): array  // approved-state marks only (what 005 may compute from)
MarkSheet::isApproved(): bool        // branch_approved when !requires_central, central_approved otherwise
FeatureSwitch (App\Support\Modules)  // module keys marks_entry, results_rollover, official_documents, historical_import, reports_statistics - default CLOSED
```
Events (sync, `App\Events`): `SheetBranchApproved`, `SheetCentralApproved`, `SheetReturned` (payload `sheetId, branchId, academicYearId, studyLevelId, subjectId, periodKey, round`), `MarkChangedAfterApproval(enrollmentId, subjectId, academicYearId, branchId, round)` (005 flags results stale), `UnlockCycleCompleted(unlockRequestId, markId, enrollmentId)`.
Appeal hook: `UnlockRequestService::createFromAppeal(appealId, markId, requestedValue, reason)` -> `origin_type=APPEAL`.
Imported sheets (007): `mark_sheets.source='IMPORT'` rows are read-only and are changed only through the unlock path.
