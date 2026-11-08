<?php

namespace Tests\Feature\Rollover;

use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\Fingerprint;

/**
 * T081 (FR-042 / K-10): with rollover_v2 = 1 the legacy progression answers 410 and mutates nothing; the code is not deleted;
 * with the flag off it is reachable (documented as unsupported).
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

    /** Coordinator decision 2026-11-08: right after deploy the new module is closed, so the office must keep the legacy screen. */
    public function test_while_the_new_rollover_module_is_closed_the_legacy_screen_keeps_working(): void
    {
        $this->clearStudents();
        $this->enrollStudent($this->branchA);
        \App\Support\Modules\FeatureSwitch::set('results_rollover', false);

        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/progression/simulate', $this->payload())->assertOk();
    }

    public function test_execute_and_simulate_answer_410_and_mutate_nothing(): void
    {
        \App\Support\Modules\FeatureSwitch::set('results_rollover', true);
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

    public function test_a_missing_row_leaves_the_legacy_untouched(): void
    {
        DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->delete();

        $this->actingAs($this->superAdmin(), 'web')->postJson('/api/v1/settings/progression/simulate', $this->payload())->assertOk();
    }
}
