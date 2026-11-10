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

    private function setting(string $key): ?string
    {
        return DB::table('system_central_settings')->where('setting_key', $key)->value('setting_value');
    }

    public function test_gateways_save_what_the_screen_sends(): void
    {
        $this->actingAs($this->admin())->postJson('/api/v1/settings/results-gateways', [
            'transport_first_round' => 'open',
            'second_round_all' => 'closed',
            'diploma_manual' => 'open',
            'diploma_auto' => true,
        ])->assertOk();

        $this->assertSame('open', $this->setting('gate_transport_first_round'));
        $this->assertSame('closed', $this->setting('gate_second_round_all'));
        $this->assertSame('open', $this->setting('gate_diploma_first_round_manual'));
        $this->assertSame('1', $this->setting('gate_diploma_first_round_auto'));
    }

    public function test_gateways_do_not_blank_values_that_were_not_sent(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/api/v1/settings/results-gateways', [
            'transport_first_round' => 'open',
            'diploma_open_at' => '2026-09-20T09:00',
            'diploma_close_at' => '2026-09-30T18:00',
        ])->assertOk();

        $this->actingAs($admin)->postJson('/api/v1/settings/results-gateways', [
            'second_round_all' => 'open',
        ])->assertOk();

        $this->assertSame('open', $this->setting('gate_transport_first_round'));
        $this->assertSame('2026-09-20T09:00', $this->setting('gate_diploma_open_at'));
        $this->assertSame('2026-09-30T18:00', $this->setting('gate_diploma_close_at'));
    }

    public function test_gateways_reject_bad_values(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/api/v1/settings/results-gateways', ['transport_first_round' => 'maybe'])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/v1/settings/results-gateways', [
            'diploma_open_at' => '2026-09-30T18:00',
            'diploma_close_at' => '2026-09-20T09:00',
        ])->assertStatus(422);
        $this->assertNull($this->setting('gate_transport_first_round'));
    }

    public function test_calendar_and_schedule_endpoints_refuse_a_locked_year(): void
    {
        $admin = $this->admin();
        $locked = AcademicYear::create(['code' => '2024/2025', 'name' => 'عام مقفل', 'start_date' => '2024-09-01', 'end_date' => '2025-06-30', 'is_locked' => true]);
        $open = AcademicYear::create(['code' => '2025/2026', 'name' => 'عام مفتوح', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);

        $this->actingAs($admin)->postJson('/api/v1/settings/calendar-event', [
            'year_id' => $locked->id, 'title' => 'عطلة', 'event_date' => '2025-01-01', 'event_type' => 'عطلة رسمية',
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/v1/settings/schedule-event', [
            'year_id' => $locked->id, 'title' => 'امتحان', 'schedule_type' => 'single', 'round_type' => 'first', 'start_date' => '2025-01-01',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('academic_calendar_events')->count());
        $this->assertSame(0, DB::table('academic_schedules')->count());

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
