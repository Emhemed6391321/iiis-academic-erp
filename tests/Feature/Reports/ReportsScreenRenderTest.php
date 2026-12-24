<?php

namespace Tests\Feature\Reports;

/** T022: the reports screen renders only while the module is open, in Arabic, with no raw codes and no external library or CDN. */
class ReportsScreenRenderTest extends ReportsTestCase
{
    private const GROUP = 'data-reports-sidebar-group="reports"';

    private function page(string $role, bool $branch = false): string
    {
        return $this->actingAs($this->userWithRole($role, $branch ? $this->branchA : null))->get('/')->assertOk()->getContent();
    }

    private function text(string $html): string
    {
        return strip_tags(preg_replace('#<script.*?</script>|<style.*?</style>#s', '', $html));
    }

    public function test_a_closed_module_renders_nothing_for_everybody_but_the_general_manager(): void
    {
        $this->closeModule();
        foreach (['hq_studies_exams_office_director', 'branch_manager'] as $role) {
            $html = $this->page($role, $role === 'branch_manager');
            $this->assertStringNotContainsString(self::GROUP, $html, $role);
            $this->assertStringNotContainsString('data-reports-screen', $html, $role);
            $this->assertStringNotContainsString('reportsScreen', $html, $role);
        }
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertStringContainsString(self::GROUP, $this->page('super_admin'));
    }

    public function test_an_open_module_renders_the_screen_and_the_sidebar_link_for_report_holders(): void
    {
        foreach (['super_admin', 'hq_studies_exams_office_director', 'branch_manager', 'branch_exams_officer', 'hq_documents_unit_head'] as $role) {
            $html = $this->page($role, str_starts_with($role, 'branch'));
            $this->assertStringContainsString(self::GROUP, $html, $role);
            $this->assertStringContainsString('data-reports-screen="reports"', $html, $role);
            $this->assertStringContainsString('التقارير والإحصائيات', $html, $role);
        }
    }

    public function test_the_screen_has_the_subject_and_enrollment_type_inputs_and_the_class_counts(): void
    {
        $html = $this->page('super_admin');
        $body = $this->text($html);

        foreach (['المقرر', 'صفة القيد', 'نظامي', 'منتسب'] as $label) {
            $this->assertStringContainsString($label, $body, $label);
        }
        $this->assertStringContainsString('x-model="f.subject_id"', $html);
        $this->assertStringContainsString('x-model="f.enrollment_type"', $html);
        $this->assertStringContainsString('عدد فصول', $html);
        $this->assertStringContainsString('classes_per_stage', $html);
        $this->assertStringContainsString("'gender': ['year', 'branch', 'level', 'round', 'gender', 'type', 'prelim']", $html);
    }

    public function test_the_branch_marks_sheet_is_wired_into_the_screen(): void
    {
        $html = $this->page('super_admin');

        $this->assertStringContainsString("'lists.branch-marks': ['year', 'branch', 'level', 'round', 'prelim']", $html);
        $this->assertStringContainsString("'lists.branch-marks': 'lists/branch-marks'", $html);
        $titles = collect($this->getJson('/api/v1/reports/catalog')->assertOk()->json('data.reports'))->pluck('title')->all();
        $this->assertContains('كشف درجات الفرع', $titles);
    }

    public function test_users_without_a_report_permission_get_nothing(): void
    {
        $html = $this->page('hq_it_office');

        $this->assertStringNotContainsString(self::GROUP, $html);
        $this->assertStringNotContainsString('data-reports-screen', $html);
    }

    public function test_the_visible_text_is_arabic_with_no_raw_codes(): void
    {
        $html = $this->page('hq_studies_exams_office_director');
        $body = $this->text($html);

        $this->assertStringContainsString("'آخر تحديث: ' + fmtDate(result.meta.data_as_of", $html);
        foreach (['عرض التقرير', 'العام الدراسي', 'إظهار الأرقام الأولية', 'نسبة النجاح'] as $label) {
            $this->assertStringContainsString($label, $body, $label);
        }
        foreach (['PRELIMINARY', 'APPROVED', 'NOT_CENTRALLY_APPROVED', 'MODULE_CLOSED', 'pass_pct', 'comparison.branches'] as $raw) {
            $this->assertStringNotContainsString($raw, $body, "raw code {$raw} leaked into the page text");
        }
    }

    public function test_a_branch_user_gets_no_branch_chooser_data_and_no_preliminary_switch(): void
    {
        $html = $this->page('branch_manager', true);

        $this->assertStringContainsString('"central":false', str_replace(['\u0022', ' '], ['"', ''], $html));
        $this->assertStringContainsString('"canPreliminary":false', str_replace(['\u0022', ' '], ['"', ''], $html));
        $this->assertStringContainsString('"branches":[]', str_replace([chr(92) . 'u0022', ' '], ['"', ''], $html), 'no branch list is sent to a branch user');
    }

    public function test_export_settings_and_periodic_controls_follow_the_permissions(): void
    {
        $flat = fn (string $html) => str_replace([chr(92) . 'u0022', ' '], ['"', ''], $html);

        $branch = $flat($this->page('branch_manager', true));
        $this->assertStringContainsString('"canSubmit":true', $branch);
        $this->assertStringContainsString('"canSettings":false', $branch);

        $hq = $flat($this->page('hq_studies_exams_office_director'));
        $this->assertStringContainsString('"canSubmit":false', $hq);
        $this->assertStringContainsString('"canSettings":true', $hq);

        $text = $this->text($this->page('hq_studies_exams_office_director'));
        foreach (['تصدير Excel', 'نسخة للطباعة', 'إعدادات التقارير', 'حفظ الإعدادات'] as $label) {
            $this->assertStringContainsString($label, $text, $label);
        }
    }

    public function test_the_script_uses_no_external_library(): void
    {
        $script = (string) file_get_contents(resource_path('views/dashboard/sections/reports_script.blade.php'));
        $view = (string) file_get_contents(resource_path('views/dashboard/sections/reports.blade.php'));

        foreach ([$script, $view] as $source) {
            $this->assertDoesNotMatchRegularExpression('#https?://#i', $source);
            $this->assertStringNotContainsString('cdn', strtolower($source));
            $this->assertStringNotContainsString('<script src', $source);
        }
    }
}
