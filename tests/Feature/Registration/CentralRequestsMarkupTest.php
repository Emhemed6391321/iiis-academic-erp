<?php

namespace Tests\Feature\Registration;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * T069 / US6.3: the central approval queue is hosted in the student workflow screen, gated by admin_requests.view_central,
 * loads before the dashboard script, and its pure helpers pass a Node check (escaping of the printed decision).
 */
class CentralRequestsMarkupTest extends RegistrationTestCase
{
    private function dashboard(): string
    {
        return $this->withDashboardScript($this->actingAs($this->managerA)->get('/')->assertOk()->getContent());
    }

    public function test_the_queue_script_loads_before_the_dashboard_and_is_mixed_in(): void
    {
        $html = $this->dashboard();

        $module = strpos($html, 'js/central-requests.js');
        $app = strpos($html, 'function academicApp()');
        $this->assertNotFalse($module, 'central-requests.js must be referenced');
        $this->assertLessThan($app, $module, 'the module must load before academicApp() is evaluated');
        $this->assertStringContainsString('...window.centralRequestsMixin()', $html);
        $this->assertMatchesRegularExpression('#central-requests\.js\?v=\d+#', $html, 'cache-busted with filemtime');
    }

    public function test_the_queue_is_gated_by_the_central_permission_and_offers_the_required_filters(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString("hasPermission('admin_requests.view_central')", $html);
        foreach (['centralQ.filters.type', 'centralQ.filters.status', 'centralQ.filters.branch_id', 'centralQ.filters.from', 'centralQ.filters.to', 'centralQ.filters.q'] as $binding) {
            $this->assertStringContainsString($binding, $html, "filter {$binding} is bound");
        }
    }

    public function test_the_detail_shows_the_diff_and_decides_with_notes_and_prints_the_decision(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('centralQ.detail.diff', $html, 'old/new diff of a core change (FR-040)');
        $this->assertStringContainsString("centralDecide('APPROVED')", $html);
        $this->assertStringContainsString("centralDecide('REJECTED')", $html);
        $this->assertStringContainsString('x-model="centralQ.notes"', $html, 'the decision carries notes');
        $this->assertStringContainsString('centralPrint(centralQ.detail.decision.decision_number)', $html);
    }

    public function test_the_queue_helpers_pass_under_node(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('Node is not installed on this machine.');
        }

        $process = new Process([$node, base_path('tests/js/central-requests.core.test.cjs')], base_path());
        $process->setTimeout(30);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('central-requests core: ok', $process->getOutput());
    }
}
