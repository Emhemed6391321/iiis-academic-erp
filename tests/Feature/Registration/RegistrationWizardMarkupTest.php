<?php

namespace Tests\Feature\Registration;

use Illuminate\Support\Facades\File;

/**
 * US2 markup/initial-state checks: the rendered dashboard contains the gated stepper, the step-5-only approve
 * button, the module script before the dashboard script, and the admin editor. Behaviour of the gating rules is
 * covered in RegistrationWizardCoreTest (Node); the server gate in RegistrationServerValidationTest.
 */
class RegistrationWizardMarkupTest extends RegistrationTestCase
{
    private function dashboard(): string
    {
        return $this->withDashboardScript($this->actingAs($this->managerA)->get('/')->assertOk()->getContent());
    }

    public function test_dashboard_loads_the_wizard_module_before_the_dashboard_script(): void
    {
        $html = $this->dashboard();

        $module = strpos($html, 'js/registration-wizard.js');
        $app = strpos($html, 'function academicApp()');
        $this->assertNotFalse($module, 'registration-wizard.js must be referenced');
        $this->assertNotFalse($app);
        $this->assertLessThan($app, $module, 'the module must load before academicApp() is evaluated');
        $this->assertStringContainsString('...window.registrationWizardMixin()', $html);
        $this->assertMatchesRegularExpression('#registration-wizard\.js\?v=\d+#', $html, 'cache-busted with filemtime');
    }

    public function test_stepper_is_gated_by_data_attributes_and_disabled_states(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('data-reg-stepper', $html);
        $this->assertStringContainsString(':disabled="step.n > regMaxUnlocked()"', $html);
        $this->assertStringContainsString(':tabindex="step.n > regMaxUnlocked() ? -1 : 0"', $html);
        $this->assertStringContainsString('@keydown="regKeyGuard($event, step.n)"', $html);
        // The old ungated tab buttons are gone from the create modal.
        $this->assertStringNotContainsString("createStudentModal.activeTab = 'documents'\"", $html);
    }

    public function test_approve_button_exists_only_on_step_five_and_requires_completeness(): void
    {
        $html = $this->dashboard();

        $this->assertSame(1, substr_count($html, 'data-reg-approve'));
        // US9: the button is also hidden for users without the approval permission (regWizard.canApprove), still step 5 only.
        $this->assertMatchesRegularExpression('/<template x-if="regTabIndex\(\) === 5 && regWizard\.canApprove !== false">\s*<button type="submit" :disabled="!regCanApprove\(\)" data-reg-approve/', $html);
        $this->assertStringContainsString('data-reg-missing', $html);
    }

    /** Browser QA 2026-11-06: a disabled "next" with no explanation looked broken; the current step's gaps must be listed. */
    public function test_steps_one_to_four_explain_what_is_missing_for_the_current_step(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('data-reg-step-missing', $html);
        $this->assertStringContainsString('regTabIndex() < 5 && !regStepComplete(regTabIndex())', $html);
        $this->assertStringContainsString('regMissingList().filter(x => Number(x.step) === regTabIndex())', $html);
    }

    public function test_initial_state_has_no_default_birth_data_and_fail_closed_fallback(): void
    {
        $html = $this->dashboard();

        $this->assertStringNotContainsString('2006-01-01', $html);
        $this->assertMatchesRegularExpression("/birth_date:\\s*''/", $html);
        $this->assertStringContainsString('تعذر تحميل معالج التسجيل', $html);
        $this->assertStringContainsString('regSubmit', $html);
    }

    public function test_submit_wrapper_delegates_to_the_module_and_edit_modal_is_untouched(): void
    {
        $js = File::get(resource_path('views/dashboard/modals/scripts.blade.php'));

        $this->assertMatchesRegularExpression('/async submitCreateStudent\(\) \{[^}]*return this\.regSubmit\(\);/s', $js);
        $this->assertStringContainsString('this.regInit();', $js);
        // The edit modal keeps its own submit path.
        $this->assertStringContainsString('async submitEditStudent', $js);
        $this->assertStringContainsString('handleEditDocUpload', $js);
    }

    public function test_admin_settings_include_the_requirements_editor(): void
    {
        $html = $this->withDashboardScript($this->actingAs($this->gm)->get('/')->assertOk()->getContent());

        $this->assertStringContainsString('data-reg-requirements-editor', $html);
        $this->assertStringContainsString("adminSettings.activeTab = 'reg_requirements'", $html);
    }
}
