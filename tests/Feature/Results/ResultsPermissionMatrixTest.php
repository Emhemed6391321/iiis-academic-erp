<?php

namespace Tests\Feature\Results;

use App\Models\Permission;
use App\Models\Role;
use Tests\Support\AcademicTestCase;

/** T007 / INTEGRATION 3.2: the 17 codes of feature 005 and their default roles. */
class ResultsPermissionMatrixTest extends AcademicTestCase
{
    public const CODES = [
        'results.view', 'results.compute', 'results.request_release', 'results.approve_release', 'results.announce',
        'appeals.file', 'appeals.review', 'appeals.decide',
        'enrollment_changes.request', 'enrollment_changes.apply_suspension', 'enrollment_changes.decide',
        'rollover.plan', 'rollover.run', 'rollover.override', 'year.close',
        'results.recompute_request', 'results.recompute_approve',
    ];

    /** @return string[] sorted codes of feature 005 held by the role */
    private function held(string $role): array
    {
        return Role::where('name', $role)->firstOrFail()->permissions()->whereIn('code', self::CODES)->pluck('code')->sort()->values()->all();
    }

    private function sorted(array $codes): array
    {
        sort($codes);

        return $codes;
    }

    public function test_exactly_seventeen_codes_exist_with_a_display_name(): void
    {
        $this->assertCount(17, array_unique(self::CODES));
        foreach (self::CODES as $code) {
            $permission = Permission::where('code', $code)->first();
            $this->assertNotNull($permission, $code);
            $this->assertNotSame('', trim((string) $permission->display_name), $code);
        }
    }

    public function test_typo_codes_do_not_exist(): void
    {
        foreach (['results.rollover_override', 'results.close_year', 'admin_requests.decide.results_approval', 'admin_requests.decide.grade_unlock'] as $code) {
            $this->assertNull(Permission::where('code', $code)->first(), $code);
        }
    }

    public function test_super_admin_holds_every_code(): void
    {
        $this->assertSame($this->sorted(self::CODES), $this->held('super_admin'));
    }

    public function test_branch_manager_defaults(): void
    {
        $this->assertSame($this->sorted([
            'results.view', 'results.request_release', 'results.announce', 'appeals.file', 'enrollment_changes.request', 'rollover.plan', 'rollover.run',
        ]), $this->held('branch_manager'));
    }

    public function test_branch_exams_officer_defaults(): void
    {
        $this->assertSame($this->sorted([
            'results.view', 'results.compute', 'appeals.file', 'appeals.review', 'enrollment_changes.request', 'enrollment_changes.apply_suspension',
        ]), $this->held('branch_exams_officer'));
    }

    public function test_office_director_holds_the_central_permissions(): void
    {
        $this->assertSame($this->sorted([
            'results.view', 'results.compute', 'results.request_release', 'results.announce', 'results.approve_release',
            'appeals.review', 'appeals.decide', 'enrollment_changes.decide',
            'rollover.plan', 'rollover.run', 'rollover.override', 'year.close', 'results.recompute_request', 'results.recompute_approve',
        ]), $this->held('hq_studies_exams_office_director'));
    }

    public function test_exams_director_defaults(): void
    {
        $this->assertSame($this->sorted(['results.view', 'results.approve_release', 'appeals.decide']), $this->held('hq_exams_director'));
    }

    public function test_it_office_and_student_affairs_hold_none(): void
    {
        $this->assertSame([], $this->held('hq_it_office'));
        $this->assertSame([], $this->held('hq_student_affairs'));
    }

    public function test_separation_of_duties_request_and_approve_never_meet_in_a_branch_role(): void
    {
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $held = $this->held($role);
            foreach (['results.approve_release', 'results.recompute_approve', 'rollover.override', 'year.close', 'appeals.decide', 'enrollment_changes.decide'] as $central) {
                $this->assertNotContains($central, $held, "{$role} must not hold {$central}");
            }
        }
    }
}
