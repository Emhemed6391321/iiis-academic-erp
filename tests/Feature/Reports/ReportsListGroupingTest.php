<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportRegistry;
use Tests\TestCase;

/**
 * 2.25.0: the reports screen lists the catalog in groups, and «الوثائق والكشوف» lists every printable output in its index.
 * A report added to the registry must be placed in a group and given its one-line description, or it lands under «أخرى» with no text.
 */
class ReportsListGroupingTest extends TestCase
{
    private function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($text, $to, $start);
        $this->assertNotFalse($end, $to);

        return substr($text, $start, $end - $start);
    }

    public function test_every_report_of_the_registry_has_a_group_and_a_description(): void
    {
        $script = file_get_contents(resource_path('views/dashboard/sections/reports_script.blade.php'));
        $groups = $this->between($script, 'var GROUPS = [', '];');
        $about = $this->between($script, 'var ABOUT = {', '};');

        foreach (array_keys(app(ReportRegistry::class)->all()) as $code) {
            $this->assertSame(1, substr_count($groups, "'{$code}'"), "{$code} must sit in exactly one group");
            $this->assertStringContainsString("'{$code}': '", $about, "{$code} has no description");
        }
    }

    public function test_the_documents_page_is_named_and_opens_with_an_index_of_every_output(): void
    {
        $view = file_get_contents(resource_path('views/dashboard/sections/official_documents.blade.php'));
        foreach (['<h2>الوثائق والكشوف</h2>', "'index' => \$odCanIssue ? 'الفهرس' : null", 'data-od-index', 'data-od-index-type', 'data-od-index-elsewhere', 'data-od-index-reports',
            'issueFor(t.code)', 'batchFor(t.code)', 'openReport(r.code)'] as $needle) {
            $this->assertStringContainsString($needle, $view, $needle);
        }
        // the index is the first tab an issuer gets
        $this->assertLessThan(strpos($view, "'issue' => \$odCanIssue"), strpos($view, "'index' => \$odCanIssue"));

        $sidebar = file_get_contents(resource_path('views/dashboard/partials/sidebar.blade.php'));
        $this->assertStringContainsString('<span>الوثائق والكشوف</span>', $sidebar);
        $this->assertStringNotContainsString('إصدار وثيقة رسمية', $sidebar);

        // the reports screen answers the index: it opens the report it is asked for
        $script = file_get_contents(resource_path('views/dashboard/sections/reports_script.blade.php'));
        $this->assertStringContainsString("window.addEventListener('reports-open'", $script);
        $this->assertStringContainsString('window.reportsScreen.LISTS = ', $script);
    }
}
