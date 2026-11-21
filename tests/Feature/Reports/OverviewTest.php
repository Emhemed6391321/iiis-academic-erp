<?php

namespace Tests\Feature\Reports;

use App\Models\Department;
use App\Models\OperationalWindow;
use App\Models\Permission;
use App\Models\Results\ResultRelease;
use App\Models\Role;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/** The reports overview: role-aware counts, one request per screen load. Fixture: 2 branches, sheets in several states. */
class OverviewTest extends ReportsTestCase
{
    private const ALL = ['reports.stats.admin', 'reports.stats.comparison', 'reports.stats.periodic.submit', 'marks.approve_branch', 'marks.approve_central', 'marks.view',
        'marks.unlock_decide', 'results.view', 'results.compute', 'rollover.plan', 'appeals.review'];

    private int $subjectSeq = 0;

    private $enrollmentA;

    protected function setUp(): void
    {
        parent::setUp();
        FeatureSwitch::set('marks_entry', true);
        FeatureSwitch::set('results_rollover', true);
        DB::table('academic_years')->update(['is_current' => false]);
        DB::table('academic_years')->where('id', $this->yearId)->update(['is_current' => true]);
        OperationalWindow::updateOrCreate(['academic_year_id' => $this->yearId, 'period_key' => 'S1_EXAM'], ['window_type' => 'S1_FINAL', 'title' => 'امتحان الفصل الأول', 'level_scope' => 'ALL',
            'start_at' => now()->subDay(), 'end_at' => now()->addDays(10), 'is_active' => true]);

        $this->enrollmentA = $this->makeResult($this->branchA);
        $enrollmentB = $this->makeResult($this->branchB);
        $this->sheet($this->branchA, $this->enrollmentA->id, 'draft', ['VALUE']);
        $this->sheet($this->branchA, $this->enrollmentA->id, 'draft', ['EMPTY']);
        $central = $this->sheet($this->branchA, $this->enrollmentA->id, 'branch_approved', ['VALUE'], true);
        $this->sheet($this->branchB, $enrollmentB->id, 'draft', ['VALUE']);
        $this->sheet($this->branchB, $enrollmentB->id, 'branch_approved', ['VALUE'], true);
        $this->sheet($this->branchB, $enrollmentB->id, 'returned', ['VALUE']);
        $markId = DB::table('marks')->where('mark_sheet_id', $central)->value('id');
        DB::table('unlock_requests')->insert(['request_number' => 'UR-1', 'branch_id' => $this->branchA->id, 'mark_sheet_id' => $central, 'mark_id' => $markId,
            'enrollment_id' => $this->enrollmentA->id, 'subject_id' => 1, 'reason' => 'x', 'requested_by' => User::query()->value('id'), 'status' => 'PENDING',
            'origin_type' => 'BRANCH', 'created_at' => now(), 'updated_at' => now()]);
        $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);
    }

    private function sheet($branch, int $enrollmentId, string $status, array $entryStatuses, bool $central = false): int
    {
        $id = DB::table('mark_sheets')->insertGetId([
            'branch_id' => $branch->id, 'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => 1 + $this->subjectSeq++,
            'period_key' => 'S1_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => $status, 'requires_central' => $central, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($entryStatuses as $s) {
            DB::table('marks')->insert(['mark_sheet_id' => $id, 'enrollment_id' => $enrollmentId, 'branch_id' => $branch->id, 'raw_value' => $s === 'VALUE' ? 50 : null,
                'entry_status' => $s, 'max_value' => 100, 'is_required' => true, 'roster_state' => 'ACTIVE', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function userWith(array $codes, bool $global, $branch = null): User
    {
        $role = Role::create(['name' => 'ov_' . uniqid(), 'display_name' => 'x', 'scope_type' => $global ? 'GLOBAL_SCOPE' : 'BRANCH_SCOPE', 'description' => 'probe']);
        $role->permissions()->sync(Permission::whereIn('code', $codes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    private function overview(User $user, string $query = ''): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->getJson('/api/v1/reports/overview' . $query);
    }

    /** @return array<string, array<string, mixed>> */
    private function widgets(\Illuminate\Testing\TestResponse $r): array
    {
        $r->assertOk();

        return collect($r->json('data.widgets'))->keyBy('key')->all();
    }

    public function test_hq_sees_every_widget_with_per_branch_rows_and_correct_counts(): void
    {
        $r = $this->overview($this->userWith(self::ALL, true));
        $w = $this->widgets($r);
        $this->assertSame($this->yearId, $r->json('data.year.id'));
        $this->assertSame('all_branches', $r->json('data.scope.kind'));
        $this->assertStringContainsString('الرصد مفتوح', $r->json('data.stage.label'));

        $this->assertSame(6, $w['marks_progress']['data']['sheets']);
        $this->assertSame(6, $w['marks_progress']['data']['required_cells']);
        $this->assertSame(5, $w['marks_progress']['data']['filled_cells']);
        $this->assertSame($this->branchA->name, $w['marks_progress']['branches'][0]['name'], 'lowest progress first');
        $this->assertSame(3, $w['sheets_waiting_branch']['data']['complete']);
        $this->assertSame(1, $w['sheets_waiting_branch']['data']['returned']);
        $this->assertSame(2, $w['sheets_waiting_central']['data']['count']);
        $this->assertCount(2, $w['sheets_waiting_central']['branches']);
        $this->assertSame(1, $w['unlock_requests']['data']['pending']);
        $this->assertSame(1, $w['release_state']['data']['by_state']['BRANCH_READY']);
        $this->assertNotEmpty($w['release_state']['branches']);
        $this->assertArrayHasKey('rollover', $w);
        $this->assertSame(2, $w['results_status']['data']['enrolled']);
    }

    public function test_branch_manager_sees_only_own_branch(): void
    {
        $w = $this->widgets($this->overview($this->userWith(self::ALL, false, $this->branchA)));
        $this->assertSame(3, $w['marks_progress']['data']['sheets']);
        $this->assertSame(1, $w['sheets_waiting_branch']['data']['complete']);
        $this->assertSame(1, $w['sheets_waiting_central']['data']['count']);
        $this->assertSame('بانتظار المركز', $w['sheets_waiting_central']['title']);
        $this->assertSame(1, $w['unlock_requests']['data']['pending']);
        $this->assertSame(1, $w['results_status']['data']['enrolled']);
        $this->assertSame('not_started', $w['rollover']['data']['state']);
        foreach ($w as $widget) {
            $this->assertArrayNotHasKey('branches', $widget, $widget['key']);
        }
        $this->assertArrayHasKey('periodic_report', $w);

        $b = $this->widgets($this->overview($this->userWith(self::ALL, false, $this->branchB)));
        $this->assertSame(0, $b['unlock_requests']['data']['pending']);
        $this->assertSame(2, $b['sheets_waiting_branch']['data']['complete']);
    }

    public function test_foreign_branch_id_is_refused_like_the_reports_and_own_id_is_accepted(): void
    {
        $user = $this->userWith(self::ALL, false, $this->branchA);
        $this->overview($user, '?branch_id=' . $this->branchB->id)->assertForbidden();
        $this->overview($user, '?branch_id=' . $this->branchA->id)->assertOk();
    }

    public function test_section_restricted_user_gets_only_section_marks_progress(): void
    {
        $dept = Department::create(['name' => 'شعبة أ', 'code' => 'SA']);
        DB::table('student_enrollments')->where('id', $this->enrollmentA->id)->update(['department_id' => $dept->id]);
        $other = $this->makeResult($this->branchA);
        $this->sheet($this->branchA, $other->id, 'draft', ['EMPTY']);
        $user = $this->userWith(self::ALL, false, $this->branchA);
        DB::table('user_sections')->insert(['user_id' => $user->id, 'department_id' => $dept->id, 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->overview($user);
        $w = $this->widgets($r);
        $this->assertSame(['marks_progress'], array_keys($w));
        $this->assertSame(3, $w['marks_progress']['data']['required_cells'], 'other sections are not counted');
        $this->assertArrayNotHasKey('branches', $w['marks_progress']);
        $this->assertSame('sections', $r->json('data.scope.kind'));
    }

    public function test_a_widget_is_omitted_without_its_permission(): void
    {
        $w = $this->widgets($this->overview($this->userWith(['reports.stats.admin', 'marks.approve_branch'], false, $this->branchA)));
        $this->assertSame(['marks_progress', 'sheets_waiting_branch'], array_keys($w));
    }

    public function test_user_without_a_report_permission_gets_403(): void
    {
        $this->overview($this->userWith(['marks.view'], false, $this->branchA))->assertForbidden();
    }

    public function test_closed_module_is_423(): void
    {
        $this->closeModule();
        $this->overview($this->userWith(self::ALL, true))->assertStatus(423);
    }

    public function test_closed_marks_module_hides_the_marks_widgets(): void
    {
        FeatureSwitch::set('marks_entry', false);
        $w = $this->widgets($this->overview($this->userWith(self::ALL, true)));
        foreach (['marks_progress', 'sheets_waiting_branch', 'sheets_waiting_central', 'unlock_requests'] as $key) {
            $this->assertArrayNotHasKey($key, $w);
        }
    }
}
