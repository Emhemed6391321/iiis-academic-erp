<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T057 / contracts/api.md "الفترات العشر": permissions, validation, copy with shift, extensions and their audit. */
class AssessmentPeriodEndpointsTest extends AcademicTestCase
{
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);
    }

    private function director()
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    private function windowId(string $key, ?int $yearId = null): int
    {
        return (int) OperationalWindow::where('academic_year_id', $yearId ?? $this->year->id)->where('period_key', $key)->value('id');
    }

    private function auditCount(string $event): int
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->count();
    }

    public function test_period_routes_are_forbidden_without_periods_manage(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'));
        $this->getJson("/api/v1/academic/years/{$this->year->id}/periods")->assertForbidden();

        $this->actingAs($this->userWithRole('hq_exams_director'));
        $this->putJson("/api/v1/academic/years/{$this->year->id}/periods/S1_EXAM", ['is_active' => false])->assertForbidden();
        $this->postJson("/api/v1/academic/years/{$this->year->id}/periods/copy", ['source_year_id' => 1, 'shift_years' => 1])->assertForbidden();
        $this->postJson('/api/v1/academic/periods/' . $this->windowId('S1_EXAM') . '/extensions', [])->assertForbidden();
        $this->deleteJson('/api/v1/academic/periods/extensions/1')->assertForbidden();
    }

    public function test_listing_shows_the_ten_periods_in_order(): void
    {
        $this->actingAs($this->director());
        $rows = $this->getJson("/api/v1/academic/years/{$this->year->id}/periods")->assertOk()->assertJsonPath('status', 'success')->json('data');

        $this->assertSame(OperationalWindow::PERIOD_KEYS, array_column($rows, 'period_key'));
        $this->assertSame(['id', 'period_key', 'title', 'start_at', 'end_at', 'is_active', 'level_scope', 'sort_order', 'extensions'], array_keys($rows[0]));
    }

    public function test_dates_are_set_and_audited_but_close_before_open_is_rejected(): void
    {
        $this->actingAs($this->director());
        $url = "/api/v1/academic/years/{$this->year->id}/periods/S1_EXAM";

        $this->putJson($url, ['start_at' => '2031-12-20 08:00:00', 'end_at' => '2031-12-10 08:00:00'])
            ->assertStatus(422)->assertJsonPath('status', 'error');

        $before = $this->auditCount('PERIOD_DATES_CHANGED');
        $this->putJson($url, ['start_at' => '2031-12-10 08:00:00', 'end_at' => '2031-12-20 08:00:00', 'level_scope' => 'L12'])
            ->assertOk()->assertJsonPath('data.level_scope', 'L12');
        $this->assertSame($before + 1, $this->auditCount('PERIOD_DATES_CHANGED'));

        $this->putJson($url, ['level_scope' => 'XYZ'])->assertStatus(422);
        $this->putJson("/api/v1/academic/years/{$this->year->id}/periods/NOT_A_KEY", ['is_active' => false])->assertNotFound();
    }

    public function test_copy_from_another_year_shifts_the_dates(): void
    {
        $this->actingAs($this->director());
        $source = app(AcademicYearLifecycleService::class)->create(['code' => '2030-2031', 'name' => 'عام 2030-2031', 'start_date' => '2030-09-01', 'end_date' => '2031-06-30']);
        $this->putJson("/api/v1/academic/years/{$source->id}/periods/REGISTRATION", ['start_at' => '2030-09-01 08:00:00', 'end_at' => '2030-09-30 14:00:00'])->assertOk();

        $this->postJson("/api/v1/academic/years/{$this->year->id}/periods/copy", ['source_year_id' => $source->id, 'shift_years' => 1])
            ->assertOk()->assertJsonPath('status', 'success');

        $copied = OperationalWindow::find($this->windowId('REGISTRATION'));
        $this->assertSame('2031-09-01 08:00:00', $copied->start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2031-09-30 14:00:00', $copied->end_at->format('Y-m-d H:i:s'));
        $this->assertFalse($copied->is_active, 'copying dates never opens a period');

        $this->postJson("/api/v1/academic/years/{$this->year->id}/periods/copy", ['source_year_id' => $this->year->id, 'shift_years' => 0])->assertStatus(422);
    }

    public function test_extension_requires_a_reason_a_later_date_and_is_audited(): void
    {
        $this->actingAs($this->director());
        $windowId = $this->windowId('S2_EXAM');
        $this->putJson("/api/v1/academic/years/{$this->year->id}/periods/S2_EXAM", ['start_at' => '2032-05-01 08:00:00', 'end_at' => '2032-05-20 08:00:00'])->assertOk();
        $url = "/api/v1/academic/periods/{$windowId}/extensions";

        $this->postJson($url, ['branch_id' => $this->branchA->id, 'extended_until' => '2032-05-25 08:00:00'])->assertStatus(422);
        $this->postJson($url, ['branch_id' => $this->branchA->id, 'extended_until' => '2032-05-10 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع'])->assertStatus(422);

        $this->postJson($url, ['branch_id' => $this->branchA->id, 'extended_until' => '2000-01-01 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع'])
            ->assertStatus(422);

        $before = $this->auditCount('PERIOD_EXTENDED_FOR_BRANCH');
        $this->postJson($url, ['branch_id' => $this->branchA->id, 'extended_until' => '2032-05-25 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع'])
            ->assertCreated()->assertJsonPath('data.branch_id', $this->branchA->id);
        $this->assertSame($before + 1, $this->auditCount('PERIOD_EXTENDED_FOR_BRANCH'));
        $this->assertSame(1, OperationalWindowException::where('window_id', $windowId)->count());
    }

    public function test_revoking_an_extension_needs_a_reason_and_is_audited(): void
    {
        $this->actingAs($this->director());
        $w = OperationalWindow::find($this->windowId('S2_EXAM'));
        $w->forceFill(['start_at' => '2032-05-01 08:00:00', 'end_at' => '2032-05-20 08:00:00'])->save();
        $ext = OperationalWindowException::create(['window_id' => $w->id, 'branch_id' => $this->branchA->id, 'granted_by' => auth()->id(), 'extended_until' => '2032-05-25 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع']);

        $this->deleteJson("/api/v1/academic/periods/extensions/{$ext->id}", [])->assertStatus(422);
        $this->assertSame(1, OperationalWindowException::count());

        $before = $this->auditCount('PERIOD_EXTENSION_REVOKED');
        $this->deleteJson("/api/v1/academic/periods/extensions/{$ext->id}", ['reason' => 'انتهت الحاجة للتمديد'])->assertOk();
        $this->assertSame($before + 1, $this->auditCount('PERIOD_EXTENSION_REVOKED'));
        $this->assertSame(0, OperationalWindowException::count());
        $this->deleteJson('/api/v1/academic/periods/extensions/999999', ['reason' => 'انتهت الحاجة للتمديد'])->assertNotFound();
    }

    public function test_a_branch_user_sees_only_their_branch_extensions_and_gets_404_on_a_foreign_one(): void
    {
        $role = Role::where('name', 'branch_manager')->firstOrFail();
        $permissionId = Permission::where('code', 'windows.grant_exception')->value('id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => Permission::where('code', 'windows.view')->value('id')]);

        $w = OperationalWindow::find($this->windowId('S2_EXAM'));
        $w->forceFill(['start_at' => '2032-05-01 08:00:00', 'end_at' => '2032-05-20 08:00:00'])->save();
        $a = OperationalWindowException::create(['window_id' => $w->id, 'branch_id' => $this->branchA->id, 'granted_by' => auth()->id(), 'extended_until' => '2032-05-25 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع']);
        $b = OperationalWindowException::create(['window_id' => $w->id, 'branch_id' => $this->branchB->id, 'granted_by' => auth()->id(), 'extended_until' => '2032-05-26 08:00:00', 'reason' => 'تمديد لظرف طارئ بالفرع']);

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->deleteJson("/api/v1/academic/periods/extensions/{$b->id}", ['reason' => 'محاولة سحب تمديد فرع آخر'])->assertNotFound();
        $this->assertNotNull(OperationalWindowException::withoutGlobalScopes()->find($b->id));

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $listing = $this->getJson("/api/v1/academic/years/{$this->year->id}/periods")->assertOk()->json('data');
        $row = collect($listing)->firstWhere('period_key', 'S2_EXAM');
        $this->assertSame([$this->branchA->id], array_column($row['extensions'], 'branch_id'));
        $this->assertNotNull($a->id);
    }

    public function test_availability_endpoint_answers_open_closed_with_reason(): void
    {
        $this->actingAs($this->director());
        $query = http_build_query(['period_key' => 'S1_EXAM', 'academic_year_id' => $this->year->id, 'branch_id' => $this->branchA->id, 'level' => 1]);

        $this->getJson("/api/v1/academic/periods/availability?{$query}")->assertOk()
            ->assertJsonPath('data.open', false)->assertJsonPath('data.reason_code', 'DISABLED');

        $w = OperationalWindow::find($this->windowId('S1_EXAM'));
        $w->forceFill(['is_active' => true, 'start_at' => now()->subDay(), 'end_at' => now()->addDay()])->save();
        $this->getJson("/api/v1/academic/periods/availability?{$query}")->assertOk()
            ->assertJsonPath('data.open', true)->assertJsonPath('data.reason_code', 'OPEN');

        $this->getJson('/api/v1/academic/periods/availability')->assertStatus(422);
    }
}
