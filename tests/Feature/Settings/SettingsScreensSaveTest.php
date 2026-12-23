<?php

namespace Tests\Feature\Settings;

use App\Models\AcademicYear;
use App\Models\EmployeePlacement;
use App\Models\JobPosition;
use App\Models\Role;
use App\Models\SystemChangelog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsScreensSaveTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير النظام الرئيسي', 'is_global' => true]);
        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_the_tabs_and_buttons_without_effect_are_gone(): void
    {
        $this->actingAs($this->admin());
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString("settingsTab = 'calendar'", $html);
        foreach (['schedules', 'services', 'admin_periods', 'results_gateways', 'positions'] as $tab) {
            $this->assertStringNotContainsString("settingsTab = '{$tab}'", $html);
            $this->assertStringNotContainsString("settingsTab === '{$tab}'", $html);
        }
        foreach (['openDuplicateCoursesModal', 'openLockModal', 'openExceptionModal'] as $button) {
            $this->assertStringNotContainsString($button, $html);
        }
        // the job positions tab of the administrative settings is the one in use and stays
        $this->assertStringContainsString("adminSettings.activeTab = 'positions'", $html);
        $this->getJson('/api/v1/settings/calendar-data')->assertOk()->assertJsonStructure(['data' => ['academic_years', 'kpis', 'calendar_events']])->assertJsonMissingPath('data.users');
    }

    public function test_calendar_endpoints_refuse_a_locked_year(): void
    {
        $admin = $this->admin();
        $locked = AcademicYear::create(['code' => '2024/2025', 'name' => 'عام مقفل', 'start_date' => '2024-09-01', 'end_date' => '2025-06-30', 'is_locked' => true]);
        $open = AcademicYear::create(['code' => '2025/2026', 'name' => 'عام مفتوح', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);

        $this->actingAs($admin)->postJson('/api/v1/settings/calendar-event', [
            'year_id' => $locked->id, 'title' => 'عطلة', 'event_date' => '2025-01-01', 'event_type' => 'عطلة رسمية',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('academic_calendar_events')->count());

        $this->actingAs($admin)->postJson('/api/v1/settings/calendar-event', [
            'year_id' => $open->id, 'title' => 'عطلة', 'event_date' => '2026-01-01', 'event_type' => 'عطلة رسمية',
        ])->assertOk();
        $eventId = DB::table('academic_calendar_events')->value('id');
        $open->update(['is_locked' => true]);
        $this->actingAs($admin)->deleteJson('/api/v1/settings/calendar-event/' . $eventId)->assertStatus(422);
        $this->assertSame(1, DB::table('academic_calendar_events')->count());
    }

    public function test_placement_edit_keeps_end_date_and_is_current_when_not_sent(): void
    {
        $admin = $this->admin();
        $employee = User::factory()->create();
        $position = JobPosition::create(['code' => 'P1', 'title' => 'منصب']);
        $placement = EmployeePlacement::create([
            'user_id' => $employee->id, 'job_position_id' => $position->id,
            'start_date' => '2025-09-01', 'end_date' => '2026-01-31', 'is_current' => false, 'status' => 'historic',
        ]);

        $this->actingAs($admin)->postJson('/api/v1/admin/settings/placement/save', [
            'id' => $placement->id, 'user_id' => $employee->id, 'job_position_id' => $position->id,
            'start_date' => '2025-09-01', 'status' => 'historic', 'decision_number' => '12',
        ])->assertOk();

        $fresh = $placement->fresh();
        $this->assertSame('2026-01-31', $fresh->end_date->format('Y-m-d'));
        $this->assertFalse((bool) $fresh->is_current);
        $this->assertSame('12', $fresh->decision_number);
    }

    public function test_changelog_page_size_is_capped(): void
    {
        $admin = $this->admin();
        for ($i = 1; $i <= 3; $i++) {
            SystemChangelog::create([
                'version' => "1.0.$i", 'title' => "t$i", 'description' => 'd', 'type' => 'fix',
                'is_published' => true, 'deployed_at' => now(),
            ]);
        }
        $res = $this->actingAs($admin)->getJson('/api/v1/changelog?per_page=2&page=2')->assertOk();
        $this->assertSame(2, $res->json('meta.last_page'));
        $this->assertCount(1, $res->json('data'));
    }
}
