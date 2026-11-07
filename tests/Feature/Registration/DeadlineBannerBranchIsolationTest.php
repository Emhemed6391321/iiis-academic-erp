<?php

namespace Tests\Feature\Registration;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;

/**
 * T072 / US5 / Constitution III: banners and the alert settings are branch-scoped; PUT needs windows.manage.
 */
class DeadlineBannerBranchIsolationTest extends RegistrationTestCase
{
    private Carbon $t0;
    private OperationalWindow $window;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = Carbon::parse('2027-03-01 08:00:00');
        Carbon::setTestNow($this->t0->copy()->addDays(5));   // 3 days before the end

        $year = AcademicYear::where('is_current', true)->firstOrFail();
        $this->window = OperationalWindow::create([
            'academic_year_id' => $year->id, 'window_type' => 'REGISTRATION', 'title' => 'نافذة التسجيل',
            'start_at' => $this->t0->copy()->subDay(), 'end_at' => $this->t0->copy()->addDays(8),
            'is_active' => true, 'created_by' => $this->gm->id,
        ]);
        // Only this window is active: the seeded windows of the year would otherwise appear too.
        OperationalWindow::where('id', '!=', $this->window->id)->update(['is_active' => false]);
        // Only the two branches of the fixture are active (the seeded institute has more branches).
        \App\Models\Branch::whereNotIn('id', [$this->branchA->id, $this->branchB->id])->update(['is_active' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function branchIdsIn(array $banners): array
    {
        return collect($banners)->pluck('branch_id')->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
    }

    #[Test]
    public function a_branch_user_sees_only_the_banners_of_its_own_branch(): void
    {
        OperationalWindowException::create([
            'window_id' => $this->window->id, 'branch_id' => $this->branchB->id,
            'granted_by' => $this->gm->id, 'extended_until' => $this->t0->copy()->addDays(12), 'reason' => 'تمديد الفرع الثاني',
        ]);

        $mine = $this->actingAs($this->managerA)->getJson('/api/v1/deadline-banners')->assertOk()->json('banners');
        $this->assertSame([(int) $this->branchA->id], $this->branchIdsIn($mine));
        $this->assertSame('warning', $mine[0]['severity']);
        $this->assertSame(3, $mine[0]['days_left']);

        $other = $this->actingAs($this->managerB)->getJson('/api/v1/deadline-banners')->assertOk()->json('banners');
        $this->assertSame([(int) $this->branchB->id], $this->branchIdsIn($other));
    }

    #[Test]
    public function the_branch_query_parameter_is_honoured_for_central_users_only(): void
    {
        $this->actingAs($this->managerA)->getJson('/api/v1/deadline-banners?branch_id=' . $this->branchB->id)
            ->assertOk()->assertJsonCount(1, 'banners')
            ->assertJsonPath('banners.0.branch_id', $this->branchA->id);

        $this->actingAs($this->gm)->getJson('/api/v1/deadline-banners?branch_id=' . $this->branchB->id)
            ->assertOk()->assertJsonPath('banners.0.branch_id', $this->branchB->id);
    }

    #[Test]
    public function reading_the_settings_needs_windows_view_and_writing_them_needs_windows_manage(): void
    {
        $this->actingAs($this->managerA)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [7]])
            ->assertForbidden();

        $this->actingAs($this->gm)->getJson('/api/v1/settings/deadline-alerts')
            ->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('days', [7, 3, 1]);
    }

    #[Test]
    public function the_settings_are_validated(): void
    {
        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [0]])->assertStatus(422);
        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [11]])->assertStatus(422);
        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [1, 2, 3, 4, 5, 6, 7]])->assertStatus(422);
        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [2, 5]])->assertOk();
    }

    #[Test]
    public function a_closed_window_is_listed_as_closed_with_the_responsibility_text(): void
    {
        Carbon::setTestNow($this->t0->copy()->addDays(8)->addHour());
        $res = $this->actingAs($this->managerA)->getJson('/api/v1/deadline-banners')->assertOk();

        $this->assertSame([], $res->json('banners'));
        $this->assertSame((int) $this->window->id, (int) $res->json('closed.0.window_id'));
        $this->assertStringContainsString('مدير المعهد يتحمل المسؤولية', (string) $res->json('closed.0.message'));
    }
}
