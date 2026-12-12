<?php

namespace Tests\Feature\Results;

use App\Support\Modules\FeatureSwitch;
use Tests\Feature\Marks\MarksTestCase;

/** T097a: the «النتائج والترفيع» sidebar group shows only while results_rollover is open, each link by its page's permission. */
class ResultsSidebarNavigationTest extends MarksTestCase
{
    private const GROUP = 'data-results-sidebar-group="results-rollover"';

    private const ALL = ['results', 'recompute', 'rounds', 'releases', 'central-board', 'appeals', 'rollover', 'enrollment-changes', 'enrollment-status'];

    private function html(string $role, bool $branch = false): string
    {
        return $this->actingAs($this->userWithRole($role, $branch ? $this->branchA : null))->get('/')->assertOk()->getContent();
    }

    /** @param string[] $expected */
    private function assertLinks(string $html, array $expected, string $who): void
    {
        $this->assertStringContainsString(self::GROUP, $html, $who);
        foreach (self::ALL as $key) {
            $needle = 'data-results-nav="' . $key . '"';
            in_array($key, $expected, true)
                ? $this->assertStringContainsString($needle, $html, "{$who}: {$key}")
                : $this->assertStringNotContainsString($needle, $html, "{$who}: {$key}");
        }
    }

    public function test_closed_module_renders_nothing(): void
    {
        foreach (['hq_studies_exams_office_director', 'hq_exams_director'] as $role) {
            $html = $this->html($role);
            $this->assertStringNotContainsString(self::GROUP, $html, $role);
            $this->assertStringNotContainsString('data-results-nav=', $html, $role);
        }
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertStringContainsString(self::GROUP, $this->html('super_admin'));
    }

    public function test_general_manager_sees_every_link_with_its_href(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $html = $this->html('super_admin');
        $this->assertLinks($html, self::ALL, 'super_admin');
        $this->assertStringContainsString('النتائج والترفيع', $html);
        foreach (['/results', '/rounds', '/releases', '/releases/central-board', '/appeals', '/rollover', '/enrollment-changes'] as $href) {
            $this->assertStringContainsString('href="' . $href . '"', $html, $href);
        }
    }

    public function test_branch_manager_links(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $this->assertLinks($this->html('branch_manager', true), ['results', 'releases', 'appeals', 'rollover', 'enrollment-changes'], 'branch_manager');
    }

    public function test_branch_exams_officer_links(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $this->assertLinks($this->html('branch_exams_officer', true), ['results', 'rounds', 'releases', 'appeals', 'rollover', 'enrollment-changes'], 'branch_exams_officer');
    }

    public function test_office_director_links(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $this->assertLinks($this->html('hq_studies_exams_office_director'), self::ALL, 'hq_studies_exams_office_director');
    }

    public function test_exams_director_links(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $this->assertLinks($this->html('hq_exams_director'), ['results', 'releases', 'central-board', 'appeals'], 'hq_exams_director');
    }

    public function test_a_user_without_any_results_permission_gets_no_group(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $this->assertStringNotContainsString(self::GROUP, $this->html('hq_it_office'));
    }
}
