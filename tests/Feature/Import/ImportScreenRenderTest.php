<?php

namespace Tests\Feature\Import;

use App\Support\Modules\FeatureSwitch;
use Tests\Support\AcademicTestCase;

/** T023 / T026 / T032 / T036 (UI): the import screen renders for central IT staff only, while the module is open, and shows no raw codes. */
class ImportScreenRenderTest extends AcademicTestCase
{
    private function page($user): string
    {
        $r = $this->actingAs($user)->get('/');
        $r->assertOk();

        return $r->getContent();
    }

    /** The visible markup of the import section: scripts removed, attributes dropped with the tags. */
    private function visibleText(string $html): string
    {
        $start = strpos($html, 'data-import-screen="hub"');
        $this->assertNotFalse($start, 'the import screen is rendered');
        $section = substr($html, (int) strrpos(substr($html, 0, $start), '<div'));
        $section = preg_replace('#<script\b.*?</script>#is', '', $section);

        return html_entity_decode(strip_tags($section));
    }

    public function test_central_it_sees_the_screen_and_the_sidebar_entry_while_the_module_is_open(): void
    {
        FeatureSwitch::set('historical_import', true);
        $html = $this->page($this->userWithRole('hq_it_office'));

        $this->assertStringContainsString('data-import-screen="hub"', $html);
        $this->assertStringContainsString('data-import-sidebar-group="historical-import"', $html);
        $this->assertStringContainsString("currentSection = 'import_hub'", $html);
        $this->assertStringContainsString('window.importHub', $html);
        foreach (['data-import-panel="templates"', 'data-import-panel="upload"', 'data-import-panel="batches"', 'data-import-panel="codes"', 'data-import-report', 'data-import-resubmit', 'data-import-code-form', 'data-import-summary', 'data-import-matches', 'data-import-resolve', 'data-import-approval', 'data-import-approve', 'data-import-result-modes', 'result_modes', 'data-import-reject', 'data-import-execute', 'data-import-execute-btn', 'data-import-rollback', 'data-import-rollback-btn', 'data-import-discrepancies', 'data-import-discrepancies-report'] as $marker) {
            $this->assertStringContainsString($marker, $html, $marker);
        }
        $text = $this->visibleText($html);
        foreach (['استيراد السجلات التاريخية', 'القوالب الرسمية', 'رفع ملف', 'جداول الرموز', 'سبب التغيير', 'تنزيل تقرير الأخطاء والتحذيرات', 'رفع الملف المصحّح', 'ملخص المراجعة الفنية', 'الاعتماد أو الرفض', 'نتيجة كل عام', 'رسمية مع مقارنة', 'تنفيذ الدفعة (كتابة حية)', 'حفظ القرار', 'اعتماد الدفعة', 'رفض الدفعة', 'التراجع عن الدفعة', 'تراجع عن الدفعة', 'مقارنة النتائج الرسمية بالحساب الموازي', 'تنزيل تقرير المقارنة'] as $label) {
            $this->assertStringContainsString($label, $text, $label);
        }
    }

    public function test_no_validation_code_or_raw_status_is_printed_as_visible_text(): void
    {
        FeatureSwitch::set('historical_import', true);
        $text = $this->visibleText($this->page($this->userWithRole('hq_it_office')));
        $this->assertDoesNotMatchRegularExpression('/\b[EW]_[A-Z_]{3,}\b/', $text);
        foreach (['needs_review', 'rolled_back', 'validating', 'import_hub', 'REGULAR', 'INTISAB'] as $raw) {
            $this->assertStringNotContainsString($raw, $text, $raw);
        }
    }

    public function test_nothing_is_rendered_while_the_module_is_closed(): void
    {
        $this->assertTrue(FeatureSwitch::isClosed('historical_import'));
        $html = $this->page($this->userWithRole('hq_it_office'));
        $this->assertStringNotContainsString('data-import-screen', $html);
        $this->assertStringNotContainsString('data-import-sidebar-group', $html);
        $this->assertStringNotContainsString('window.importHub', $html);
    }

    public function test_a_branch_user_and_a_user_without_the_permission_get_nothing(): void
    {
        FeatureSwitch::set('historical_import', true);
        $this->assertStringNotContainsString('data-import-screen', $this->page($this->userWithRole('branch_manager', $this->branchA)));
        $this->assertStringNotContainsString('data-import-screen', $this->page($this->userWithRole('hq_student_affairs')));
        $this->assertStringContainsString('data-import-screen', $this->page($this->userWithRole('hq_studies_exams_office_director')), 'the director holds import.view');
    }
}
