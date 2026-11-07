<?php

namespace Tests\Feature\Results;

use App\Contracts\Academic\YearCloseGuard;
use App\Contracts\Marks\SheetRosterResolver;
use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Events\CentralResultsApproved;
use App\Events\MarkChangedAfterApproval;
use App\Events\SheetBranchApproved;
use App\Events\SheetCentralApproved;
use App\Events\UnlockCycleCompleted;
use App\Listeners\FreezeRuleSetOnCentralApproval;
use App\Models\BackupLedger;
use App\Models\Role;
use App\Models\StudentEnrollment;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Marks\MarkReader;
use App\Services\Marks\UnlockRequestService;
use App\Services\Safety\AppendOnlyGuard;
use App\Services\Safety\DeletionGuard;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\Modules\FeatureSwitch;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\AcademicTestCase;

/**
 * T002 / release gate G5 (INTEGRATION 7): features 001-004 must be present with the signatures 005 builds on.
 * A failure reads "gate G5 not met" so nobody works around a missing prerequisite.
 */
class PrerequisiteContractsTest extends AcademicTestCase
{
    /** @param  string[]  $params  expected parameter names, in order (extra optional trailing parameters are tolerated) */
    private function assertSignature(string $class, string $method, array $params): void
    {
        $this->assertTrue(class_exists($class) || interface_exists($class), "gate G5 not met: {$class} is missing");
        $this->assertTrue(method_exists($class, $method), "gate G5 not met: {$class}::{$method} is missing");
        $reflection = new ReflectionMethod($class, $method);
        $actual = array_map(fn ($p) => $p->getName(), $reflection->getParameters());
        $this->assertSame($params, array_slice($actual, 0, count($params)), "gate G5 not met: {$class}::{$method} signature differs from INTEGRATION");
        foreach (array_slice($reflection->getParameters(), count($params)) as $extra) {
            $this->assertTrue($extra->isOptional(), "gate G5 not met: {$class}::{$method} has an extra required parameter \${$extra->getName()}");
        }
    }

    /** @param  string[]  $properties */
    private function assertEventProperties(string $class, array $properties): void
    {
        $this->assertTrue(class_exists($class), "gate G5 not met: event {$class} is missing");
        $actual = array_map(fn ($p) => $p->getName(), (new ReflectionClass($class))->getConstructor()->getParameters());
        $this->assertSame($properties, $actual, "gate G5 not met: {$class} payload differs from INTEGRATION 4.8");
    }

    public function test_001_audit_serial_backup_and_safety_symbols(): void
    {
        $this->assertSignature(AuditLedger::class, 'record', ['r']);
        $this->assertSignature(AuditLedger::class, 'recordMany', ['records']);
        $this->assertSignature(SerialNumberAllocator::class, 'issue', ['table', 'column', 'prefix', 'padding', 'insert', 'attempts']);
        $this->assertSignature(SerialNumberAllocator::class, 'withRetry', ['attempt', 'attempts']);
        $this->assertSignature(AppendOnlyGuard::class, 'register', ['table', 'prefix']);
        $this->assertSignature(DeletionGuard::class, 'assertDeletable', ['entity', 'id']);
        $this->assertSignature(BackupLedger::class, 'latestVerified', []);
        $this->assertTrue(trait_exists(\App\Models\Concerns\AppendOnly::class), 'gate G5 not met: AppendOnly trait missing');
        $this->assertTrue(is_array(config('deletion_guard.entities')), 'gate G5 not met: deletion_guard registry missing');
    }

    public function test_002_director_role_and_request_registry(): void
    {
        $this->assertNotNull(Role::where('name', 'hq_studies_exams_office_director')->first(), 'gate G5 not met: director role (002) missing');
        $this->assertSame('results.approve_release', config('admin_requests.types.RESULTS_APPROVAL.decide_permission'), 'gate G5 not met: RESULTS_APPROVAL not registered (002)');
        $this->assertSignature(\App\Services\AdministrativeRequestService::class, 'decide', ['request', 'decider', 'outcome', 'notes', 'input']);
        $this->assertTrue(class_exists(\App\Services\AdminRequests\DecisionIssuer::class), 'gate G5 not met: DecisionIssuer missing');
        $this->assertArrayHasKey('EXCEPTIONAL_YEAR', config('admin_requests.types'), 'gate G5 not met: EXCEPTIONAL_YEAR (002) missing');
    }

    public function test_003_engine_resolver_ledger_lifecycle_and_events(): void
    {
        $this->assertSignature(RuleEngine::class, 'evaluate', ['rules', 'marks', 'ctx']);
        $this->assertTrue(property_exists(RuleSetSnapshot::class, 'policy'), 'gate G5 not met: RuleSetSnapshot->policy missing');
        $this->assertSignature(RuleSetResolver::class, 'effectiveFor', ['academicYearId']);
        $this->assertSignature(EnrollmentLedger::class, 'createFollowUp', ['source', 'studyYearId', 'enrollmentType', 'toAcademicYearId', 'opts']);
        $params = (new ReflectionMethod(EnrollmentLedger::class, 'createFollowUp'))->getParameters();
        $this->assertSame(StudentEnrollment::class, $params[0]->getType()->getName(), 'gate G5 not met: createFollowUp(StudentEnrollment, int, string, int, array)');
        $this->assertSame(['int', 'string', 'int', 'array'], array_map(fn ($p) => $p->getType()->getName(), array_slice($params, 1)));
        $this->assertSignature(EnrollmentLedger::class, 'changeStatus', ['enrollment', 'to', 'reason']);
        $this->assertSignature(EnrollmentLedger::class, 'void', ['enrollment', 'reason']);
        $this->assertTrue(interface_exists(YearCloseGuard::class), 'gate G5 not met: YearCloseGuard missing');
        $this->assertSignature(YearCloseGuard::class, 'assertCanClose', ['year']);
        $this->assertSignature(AcademicYearLifecycleService::class, 'close', ['year', 'reason']);
        $this->assertSignature(FreezeRuleSetOnCentralApproval::class, 'handle', ['event']);
        $this->assertEventProperties(CentralResultsApproved::class, ['academicYearId', 'approvalRef', 'approvedBy', 'approvedAt', 'studyYearId', 'branchId', 'round', 'releaseId']);
        $paramTypes = (new ReflectionClass(CentralResultsApproved::class))->getConstructor()->getParameters();
        foreach (array_slice($paramTypes, 4) as $optional) {
            $this->assertTrue($optional->isOptional() && $optional->allowsNull(), "gate G5 not met: CentralResultsApproved::\${$optional->getName()} must be an optional nullable");
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('student_enrollments', ['annual_status', 'is_exceptional_year', 'created_by_decision_id', 'previous_enrollment_id', 'voided_at']), 'gate G5 not met: student_enrollments columns missing');
    }

    public function test_004_marks_events_switch_and_roster_seam(): void
    {
        $this->assertSignature(MarkReader::class, 'approvedMarksFor', ['enrollmentId', 'round']);
        $this->assertTrue(method_exists(\App\Models\Marks\MarkSheet::class, 'isApproved'), 'gate G5 not met: MarkSheet::isApproved missing');
        $this->assertSignature(UnlockRequestService::class, 'createFromAppeal', ['appealId', 'markId', 'requestedValue', 'reason']);
        $this->assertTrue(interface_exists(SheetRosterResolver::class), 'gate G5 not met: SheetRosterResolver missing');
        $this->assertSignature(SheetRosterResolver::class, 'enrollmentsFor', ['key']);
        $this->assertSignature(FeatureSwitch::class, 'isClosed', ['module']);
        $this->assertArrayHasKey('results_rollover', config('feature_modules.keys'), 'gate G5 not met: results_rollover module key missing');
        $this->assertEventProperties(SheetBranchApproved::class, ['sheetId', 'branchId', 'academicYearId', 'studyLevelId', 'subjectId', 'periodKey', 'round']);
        $this->assertEventProperties(SheetCentralApproved::class, ['sheetId', 'branchId', 'academicYearId', 'studyLevelId', 'subjectId', 'periodKey', 'round']);
        $this->assertEventProperties(MarkChangedAfterApproval::class, ['enrollmentId', 'subjectId', 'academicYearId', 'branchId', 'round']);
        $this->assertEventProperties(UnlockCycleCompleted::class, ['unlockRequestId', 'markId', 'enrollmentId']);
        $this->assertTrue(trait_exists(\App\Models\Traits\BelongsToBranch::class));
    }
}
