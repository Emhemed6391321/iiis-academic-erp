<?php

namespace Tests\Feature\Safety;

use App\Services\Rollover\LegacyRolloverGuard;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** 2.18.5: a closed module shows to the general manager alone, to prepare it; behaviour that touches everybody follows the stored state. */
class GeneralManagerSeesClosedModulesTest extends AcademicTestCase
{
    public function test_a_closed_module_is_open_for_the_general_manager_only(): void
    {
        config(['test_gate.enabled' => false]);

        $this->actingAs($this->superAdmin());
        $this->assertTrue(FeatureSwitch::isOpen('official_documents'));
        $this->assertFalse(FeatureSwitch::isOpenForEveryone('official_documents'));

        foreach (['hq_studies_exams_office_director', 'branch_manager'] as $role) {
            $this->actingAs($this->userWithRole($role, $role === 'branch_manager' ? $this->branchA : null));
            $this->assertTrue(FeatureSwitch::isClosed('official_documents'), $role);
        }

        FeatureSwitch::set('official_documents', true);
        $this->assertTrue(FeatureSwitch::isOpen('official_documents'));
        $this->assertTrue(FeatureSwitch::isOpenForEveryone('official_documents'));
    }

    public function test_the_sidebar_shows_a_closed_module_to_the_general_manager_and_hides_it_from_a_branch(): void
    {
        config(['test_gate.enabled' => false]);

        $this->actingAs($this->superAdmin(), 'web')->get('/')->assertOk()->assertSee('data-module-switch-gm-note', false)->assertSee('data-od-sidebar-group', false);
        $branch = $this->actingAs($this->userWithRole('branch_manager', $this->branchA), 'web')->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-od-sidebar-group', $branch);
    }

    public function test_the_legacy_rollover_keeps_working_for_the_general_manager_while_the_module_is_closed(): void
    {
        config(['test_gate.enabled' => false]);
        DB::table('system_central_settings')->updateOrInsert(['setting_key' => LegacyRolloverGuard::SETTING], ['setting_value' => '1']);

        $this->actingAs($this->superAdmin());
        $this->assertTrue(FeatureSwitch::isOpen('results_rollover'), 'the general manager sees the new screens');
        $this->assertFalse(LegacyRolloverGuard::active(), 'the old yearly progression is not retired while the module is closed');

        FeatureSwitch::set('results_rollover', true);
        $this->assertTrue(LegacyRolloverGuard::active());
    }
}
