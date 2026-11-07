<?php

namespace Tests\Feature\Marks;

use App\Domain\Rules\Engine\RuleEngine;
use App\Models\Role;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\PeriodAvailabilityService;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Safety\AppendOnlyGuard;
use App\Services\Safety\DeletionGuard;
use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\AcademicTestCase;

/**
 * T002 / release gate G4 (INTEGRATION 7): features 001, 002 and 003 must be present with the signatures 004 builds on.
 * A failure here reads "gate G4 not met" so nobody works around a missing prerequisite.
 */
class PrerequisiteContractsTest extends AcademicTestCase
{
    /** @param  string[]  $params  expected parameter names, in order (extra optional trailing parameters are tolerated) */
    private function assertSignature(string $class, string $method, array $params): void
    {
        $this->assertTrue(class_exists($class), "gate G4 not met: class {$class} is missing");
        $this->assertTrue(method_exists($class, $method), "gate G4 not met: {$class}::{$method} is missing");
        $reflection = new ReflectionMethod($class, $method);
        $actual = array_map(fn ($p) => $p->getName(), $reflection->getParameters());
        $this->assertSame($params, array_slice($actual, 0, count($params)), "gate G4 not met: {$class}::{$method} signature differs from INTEGRATION");
        foreach (array_slice($reflection->getParameters(), count($params)) as $extra) {
            $this->assertTrue($extra->isOptional(), "gate G4 not met: {$class}::{$method} has an extra required parameter \${$extra->getName()}");
        }
    }

    public function test_001_audit_serial_and_safety_symbols(): void
    {
        $this->assertSignature(AuditLedger::class, 'record', ['r']);
        $this->assertSignature(AuditLedger::class, 'recordMany', ['records']);
        $this->assertSignature(SerialNumberAllocator::class, 'issue', ['table', 'column', 'prefix', 'padding', 'insert', 'attempts']);
        $this->assertSignature(SerialNumberAllocator::class, 'issueInt', ['scopedQuery', 'column', 'insert', 'attempts']);
        $this->assertSignature(SerialNumberAllocator::class, 'withRetry', ['attempt', 'attempts']);
        $this->assertSignature(AppendOnlyGuard::class, 'register', ['table', 'prefix']);
        $this->assertSignature(DeletionGuard::class, 'assertDeletable', ['entity', 'id']);
        $this->assertTrue(trait_exists(\App\Models\Concerns\AppendOnly::class), 'gate G4 not met: AppendOnly trait missing');
        $this->assertTrue(is_array(config('deletion_guard.entities')), 'gate G4 not met: deletion_guard registry missing');
    }

    public function test_002_director_role_and_request_registry(): void
    {
        $this->assertNotNull(Role::where('name', 'hq_studies_exams_office_director')->first(), 'gate G4 not met: director role (002) missing');
        $this->assertSame('marks.unlock_decide', config('admin_requests.types.GRADE_UNLOCK.decide_permission'), 'gate G4 not met: GRADE_UNLOCK not registered (002)');
        $this->assertSignature(\App\Services\AdministrativeRequestService::class, 'decide', ['request', 'decider', 'outcome', 'notes', 'input']);
        $this->assertSignature(\App\Services\AdministrativeRequestService::class, 'consume', ['request']);
    }

    public function test_003_rules_periods_and_enrollment_symbols(): void
    {
        $this->assertSignature(RuleSetResolver::class, 'effectiveFor', ['academicYearId']);
        $this->assertSignature(RuleSetResolver::class, 'limitsFor', ['snapshot', 'subjectId', 'enrollmentType', 'component']);
        $this->assertSignature(RuleSetResolver::class, 'requiresCentral', ['snapshot', 'periodKey', 'round', 'levelOrder']);
        $this->assertSignature(PeriodAvailabilityService::class, 'isOpen', ['periodKey', 'branchId', 'academicYearId', 'levelOrder', 'at']);
        $this->assertSignature(RuleEngine::class, 'evaluate', ['rules', 'marks', 'ctx']);
        $this->assertTrue(class_exists(EnrollmentLedger::class), 'gate G4 not met: EnrollmentLedger missing');

        $this->assertTrue(Schema::hasColumns('student_enrollments', ['annual_status', 'seat_number', 'branch_id', 'study_year_id', 'enrollment_type']), 'gate G4 not met: student_enrollments columns missing');
        $this->assertTrue(Schema::hasColumn('branches', 'exam_center_code'), 'gate G4 not met: branches.exam_center_code missing');
        $this->assertTrue(Schema::hasColumns('operational_windows', ['period_key', 'level_scope']), 'gate G4 not met: operational_windows.period_key missing');
    }
}
