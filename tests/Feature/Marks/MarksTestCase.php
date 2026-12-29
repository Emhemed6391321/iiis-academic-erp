<?php

namespace Tests\Feature\Marks;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsRuleSets;

/**
 * T003: base and fixtures for the 004 (grade entry and staged approval) tests.
 * One published rule-set version (the golden y2018_plus pack: subject limits 80 exam / 20 coursework, central approval
 * for S2_EXAM / DIPLOMA_FINAL / SECOND_ROUND*), enrollments (regular, blind, intisab), a period open for branch A and
 * closed for branch B, and users that hold each marks.* permission through their real role.
 */
abstract class MarksTestCase extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsRuleSets;

    protected int $yearId;

    protected RuleSetVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        // A freshly created year carries the twelve provisioned (disabled) assessment periods; historical years have none.
        $this->actingAs($this->superAdmin());
        $this->yearId = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ])->id;
    }

    /** Publishes the golden rule pack for the fixture year (needs a signed-in actor for the audit). */
    protected function publishRules(): RuleSetVersion
    {
        $this->actingAs($this->superAdmin());
        $this->version = app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId)));

        return $this->version;
    }

    /** Opens one assessment period of the fixture year for everybody; a branch without an extension stays closed once it ends. */
    protected function openPeriod(string $periodKey, ?int $yearId = null, bool $open = true): OperationalWindow
    {
        $window = OperationalWindow::where('academic_year_id', $yearId ?? $this->yearId)->where('period_key', $periodKey)->firstOrFail();
        $window->forceFill($open
            ? ['is_active' => true, 'start_at' => now()->subDay(), 'end_at' => now()->addDay(), 'level_scope' => 'ALL']
            : ['is_active' => true, 'start_at' => now()->subDays(10), 'end_at' => now()->subDays(5), 'level_scope' => 'ALL'])->save();

        return $window->fresh();
    }

    /** Period open for branch A only: the window is over and branch A holds an extension; branch B does not. */
    protected function openPeriodForBranchAOnly(string $periodKey): OperationalWindow
    {
        $window = $this->openPeriod($periodKey, null, false);
        DB::table('operational_window_exceptions')->insert([
            'window_id' => $window->id, 'branch_id' => $this->branchA->id,
            'extended_until' => now()->addDay(), 'reason' => 'اختبار', 'granted_by' => $this->superAdmin()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $window;
    }

    /** ENROLLED enrollment of a fresh student for the fixture year. */
    protected function enrollmentFor(Branch $branch, string $type = 'REGULAR', int $level = 1, array $student = []): StudentEnrollment
    {
        $this->actingAs($this->superAdmin());
        $s = $this->enrollStudent($branch, $student + ['study_type' => $type === 'INTISAB' ? 'INTISAB' : 'REGULAR']);

        return app(EnrollmentLedger::class)->create([
            'student_id' => $s->id, 'academic_year_id' => $this->yearId, 'study_year_id' => $this->level($level)->id,
            'branch_id' => $branch->id, 'enrollment_type' => $type, 'source' => 'MANUAL', 'department_id' => $s->department_id,
        ]);
    }

    protected function branchUser(string $role, ?Branch $branch = null): User
    {
        return $this->userWithRole($role, $branch ?? $this->branchA);
    }

    /** A user whose role holds EXACTLY the given permission codes (to prove that a permission alone opens or closes a route). */
    protected function userWithPermissions(array $codes, ?Branch $branch = null, string $scope = 'BRANCH_SCOPE'): User
    {
        $role = \App\Models\Role::create(['name' => 'probe_' . bin2hex(random_bytes(4)), 'display_name' => 'probe', 'scope_type' => $scope, 'description' => 'probe']);
        $role->permissions()->sync(\App\Models\Permission::whereIn('code', $codes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    protected function hqDirector(): User
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    protected function hqExamsDirector(): User
    {
        return $this->userWithRole('hq_exams_director');
    }

    protected function academicYear(): AcademicYear
    {
        return AcademicYear::findOrFail($this->yearId);
    }
}
