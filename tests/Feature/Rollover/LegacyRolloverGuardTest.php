<?php

namespace Tests\Feature\Rollover;

use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\Fingerprint;

/**
 * T081 (FR-042 / K-10): the legacy progression answers 410 and mutates nothing, whether the new module is open or closed;
 * the code is not deleted, and only an explicit rollover_v2 = 0 reaches it (documented as unsupported).
 */
class LegacyRolloverGuardTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private function payload(): array
    {
        return [
            'from_academic_year_id' => $this->currentYear()->id, 'to_academic_year_id' => $this->otherYear()->id,
            'confirm_rollover' => true, 'copy_courses' => false,
        ];
    }

    public function test_the_migration_seeds_the_flag_on(): void
    {
        $this->assertSame('1', (string) DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->value('setting_value'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_execute_and_simulate_answer_410_and_mutate_nothing(bool $newModuleOpen): void
    {
        \App\Support\Modules\FeatureSwitch::set('results_rollover', $newModuleOpen);
        $this->clearStudents();
        $student = $this->enrollStudent($this->branchA);
        $before = Fingerprint::take();
        $user = $this->superAdmin();
        $rows = DB::table('system_audit_trails')->count();

        $this->actingAs($user, 'web')->postJson('/api/v1/settings/progression/execute', $this->payload())
            ->assertStatus(410)->assertJsonPath('code', 'LEGACY_ROLLOVER_DISABLED');
        $this->actingAs($user, 'web')->postJson('/api/v1/settings/progression/simulate', $this->payload())->assertStatus(410);

        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take()));
        $this->assertSame($rows, DB::table('system_audit_trails')->count());
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $this->otherYear()->id)->count());
        $this->assertSame($this->currentYear()->id, (int) Student::withoutGlobalScopes()->find($student->id)->enrolled_academic_year_id);
    }

    public function test_the_logs_endpoint_is_still_reachable(): void
    {
        $this->actingAs($this->superAdmin(), 'web')->getJson('/api/v1/settings/progression/logs')->assertOk();
    }

    public function test_with_the_flag_off_the_legacy_code_is_still_there_and_runs(): void
    {
        $this->clearStudents();
        $this->enrollStudent($this->branchA);
        $this->setCentralSetting('rollover_v2', '0');

        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/progression/execute', $this->payload())->assertOk();
    }

    public function test_a_missing_row_keeps_the_legacy_stopped(): void
    {
        DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->delete();

        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/progression/execute', $this->payload())->assertStatus(410);
    }

    public function test_the_old_tab_and_its_buttons_are_gone_from_the_dashboard(): void
    {
        \App\Support\Modules\FeatureSwitch::set('results_rollover', false);
        $html = $this->actingAs($this->superAdmin(), 'web')->get('/')->assertOk()->getContent();

        $this->assertStringContainsString("settingsTab = 'calendar'", $html);
        $this->assertStringNotContainsString("settingsTab = 'progression'", $html);
        $this->assertStringNotContainsString('executeProgressionRollover', $html);
    }
}
