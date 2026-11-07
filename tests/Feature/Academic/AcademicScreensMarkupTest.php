<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\AcademicTestCase;

/**
 * T045 / T055 / T064 / T081 / T089 / T093 / T093a: markup of the academic screens rendered as the general manager, the module
 * wiring, and the pure-JS behaviour (Node). Permission-dependent rendering is in AcademicPermissionsUiTest.
 */
class AcademicScreensMarkupTest extends AcademicTestCase
{
    private function html(): string
    {
        return $this->actingAs($this->superAdmin())->get('/')->assertOk()->getContent();
    }

    public function test_module_loads_before_the_dashboard_script_and_is_mixed_in(): void
    {
        $html = $this->html();

        $module = strpos($html, 'js/academic-structure.js');
        $app = strpos($html, 'function academicApp()');
        $this->assertNotFalse($module);
        $this->assertNotFalse($app);
        $this->assertLessThan($app, $module, 'the module must load before academicApp() is evaluated');
        $this->assertStringContainsString('...window.academicStructureMixin()', $html);
        $this->assertMatchesRegularExpression('#academic-structure\.js\?v=\d+#', $html, 'cache-busted with filemtime');
    }

    public function test_all_five_screens_and_the_compare_tool_are_rendered_for_the_general_manager(): void
    {
        $html = $this->html();

        foreach (['years', 'subjects', 'periods', 'rulesets', 'editor'] as $screen) {
            $this->assertStringContainsString('data-ac-screen="' . $screen . '"', $html, $screen);
        }
        foreach (["currentSection === 'ac_years'", "currentSection === 'ac_subjects'", "currentSection === 'ac_periods'", "currentSection === 'ac_rulesets'", "currentSection === 'ac_editor'"] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('data-ac-compare', $html);
        $this->assertStringContainsString('data-ac-grid', $html);
        $this->assertStringContainsString('data-ac-policy', $html);
        $this->assertStringContainsString('data-ac-bands', $html);
        $this->assertStringContainsString('data-ac-band-to', $html, 'the band "to" is computed, not typed');
    }

    public function test_every_screen_has_an_error_banner_so_no_write_fails_silently(): void
    {
        $html = $this->html();

        foreach (['years', 'subjects', 'sections', 'review', 'periods', 'rulesets', 'editor', 'policy'] as $screen) {
            $this->assertStringContainsString('data-ac-notice="' . $screen . '"', $html, $screen);
        }
    }

    public function test_years_screen_shows_the_proposed_marker_and_the_confirm_and_reason_forms(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('data-ac-proposed', $html);
        $this->assertStringContainsString('مقترح', $html);
        $this->assertStringContainsString('data-ac-form="year-activate"', $html);
        $this->assertStringContainsString('data-ac-form="year-close"', $html);
        $this->assertStringContainsString('data-ac-form="year-relabel"', $html);
        $this->assertStringContainsString('ac.relabel.label_hijri_is_proposed', $html);
    }

    public function test_appeals_day_counting_offers_exactly_the_three_values_and_no_default(): void
    {
        $html = $this->html();

        $this->assertMatchesRegularExpression('/<select data-ac-day-counting[^>]*>(.*?)<\/select>/s', $html);
        preg_match('/<select data-ac-day-counting[^>]*>(.*?)<\/select>/s', $html, $m);
        preg_match_all('/<option value="([A-Z_0-9]*)"/', $m[1], $values);
        $this->assertSame(['', 'ANNOUNCEMENT_IS_DAY_1', 'NEXT_DAY', 'WORKING_DAYS'], $values[1], 'blank (not chosen yet) plus the three C-3 methods');

        $js = File::get(public_path('js/academic-structure.js'));
        foreach (['ANNOUNCEMENT_IS_DAY_1', 'NEXT_DAY', 'WORKING_DAYS'] as $method) {
            $this->assertStringNotContainsString("day_counting = '{$method}'", $js);
            $this->assertStringNotContainsString("day_counting: '{$method}'", $js, 'no default is enforced by the client either');
        }
    }

    public function test_the_rule_grid_marks_cells_and_the_editor_is_read_only_unless_a_draft_and_permitted(): void
    {
        $html = $this->html();

        $this->assertStringContainsString(':disabled="!acEditable()"', $html);
        $this->assertStringContainsString('data-ac-cell-error', $html);
        $this->assertStringContainsString('data-ac-general-errors', $html);
        $this->assertStringContainsString("aria-invalid", $html);
        $js = File::get(public_path('js/academic-structure.js'));
        $this->assertStringContainsString("status === 'DRAFT' && this.hasPermission('rules.edit')", $js);
    }

    public function test_stale_row_version_is_handled_for_the_draft_forms(): void
    {
        $js = File::get(public_path('js/academic-structure.js'));

        $this->assertStringContainsString('STALE_ROW_VERSION', $js);
        $this->assertGreaterThanOrEqual(2, substr_count($js, 'res.status === 409'), 'rules batch and policy both handle 409');
        $this->assertStringContainsString('row_version: ed.summary.row_version', $js);
        $this->assertMatchesRegularExpression('/res\.status === 409[^}]*acLoadEditor/s', $js);
    }

    public function test_script_is_es2019_only(): void
    {
        $js = File::get(public_path('js/academic-structure.js'));
        $this->assertDoesNotMatchRegularExpression('/\?\.\w|\?\?\s/', $js, 'no optional chaining / nullish coalescing');
    }

    public function test_pure_logic_passes_under_node(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('Node is not installed on this machine.');
        }

        $process = new Process([$node, base_path('tests/js/academic-structure.core.test.cjs')], base_path());
        $process->setTimeout(30);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('academic-structure core: OK', $process->getOutput());
    }
}
