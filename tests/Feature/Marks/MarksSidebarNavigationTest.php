<?php

namespace Tests\Feature\Marks;

use App\Support\Modules\FeatureSwitch;

/** Navigation: the «رصد الدرجات والاعتماد» sidebar group shows only while marks_entry is open, and each link by permission. */
class MarksSidebarNavigationTest extends MarksTestCase
{
    private const GROUP = 'data-marks-sidebar-group="marks-entry"';

    private function openModule(): void
    {
        FeatureSwitch::set('marks_entry', true);
    }

    private function html(string $role, bool $branch = false): string
    {
        $user = $this->userWithRole($role, $branch ? $this->branchA : null);

        return $this->actingAs($user)->get('/')->assertOk()->getContent();
    }

    public function test_closed_module_renders_no_marks_links(): void
    {
        foreach (['hq_exams_director'] as $role) {
            $html = $this->html($role);
            $this->assertStringNotContainsString(self::GROUP, $html, $role);
            $this->assertStringNotContainsString('data-marks-nav=', $html, $role);
        }
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertStringContainsString(self::GROUP, $this->html('super_admin'));
    }

    public function test_open_module_shows_every_link_to_the_general_manager(): void
    {
        $this->openModule();
        $html = $this->html('super_admin');

        $this->assertStringContainsString(self::GROUP, $html);
        $this->assertStringContainsString('رصد الدرجات والاعتماد', $html);
        foreach (['sheets' => '/marks/sheets', 'central' => '/marks/central', 'unlock-requests' => '/marks/unlock-requests', 'diploma' => '/marks/diploma', 'seats' => '/marks/seats', 'confidential' => '/marks/confidential'] as $key => $href) {
            $this->assertStringContainsString('data-marks-nav="' . $key . '"', $html, $key);
            $this->assertStringContainsString('href="' . $href . '"', $html, $key);
        }
    }

    public function test_branch_exams_officer_sees_only_the_links_of_their_permissions(): void
    {
        $this->openModule();
        $html = $this->html('branch_exams_officer', true);

        $this->assertStringContainsString(self::GROUP, $html);
        foreach (['sheets', 'unlock-requests', 'seats'] as $key) {
            $this->assertStringContainsString('data-marks-nav="' . $key . '"', $html, $key);
        }
        foreach (['central', 'diploma', 'confidential'] as $key) {
            $this->assertStringNotContainsString('data-marks-nav="' . $key . '"', $html, $key);
        }
    }

    public function test_hq_exams_director_sees_central_diploma_and_sheets_but_not_branch_only_links(): void
    {
        $this->openModule();
        $html = $this->html('hq_exams_director');

        foreach (['sheets', 'central', 'diploma'] as $key) {
            $this->assertStringContainsString('data-marks-nav="' . $key . '"', $html, $key);
        }
        foreach (['confidential', 'seats'] as $key) {
            $this->assertStringNotContainsString('data-marks-nav="' . $key . '"', $html, $key);
        }
    }

    public function test_a_user_without_any_marks_permission_gets_no_group_even_when_open(): void
    {
        $this->openModule();
        $this->assertStringNotContainsString(self::GROUP, $this->html('hq_it_office'));
    }

    public function test_sheets_list_page_renders_and_is_gated(): void
    {
        $user = $this->userWithRole('branch_exams_officer', $this->branchA);
        $this->actingAs($user)->get('/marks/sheets')->assertStatus(423);

        $this->openModule();
        $html = $this->actingAs($user)->get('/marks/sheets')->assertOk()->assertSee('sheetsListPage()', false)->getContent();
        foreach (['كشوف الرصد', 'فتح كشف رصد', 'sheets-table', '/api/v1/marks/sheets', 'العودة إلى لوحة التحكم'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div'));
    }
}
