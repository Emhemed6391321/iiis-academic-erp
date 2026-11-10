<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\File;
use Tests\Support\AcademicTestCase;

/**
 * T116 / US10: the dashboard shows the «الأعوام والقواعد» group and its write controls by permission only.
 * Controls are absent from the markup (not merely hidden) when the permission is missing; the endpoints still enforce the
 * same permissions. Nothing of this group may live under the locked study_and_exams «قريباً» block.
 */
class AcademicPermissionsUiTest extends AcademicTestCase
{
    private const GROUP = 'data-ac-sidebar-group="academic-structure-rules"';

    private const ALL_NAV = ['ac_years', 'ac_periods', 'ac_subjects', 'ac_rulesets', 'ac_editor', 'ac_simulator', 'ac_enrollments'];

    private const ALL_WRITES = [
        'year-create', 'year-relabel', 'year-activate', 'year-close', 'year-delete',
        'subject-create', 'subject-edit', 'subject-year-name', 'section-create', 'review-resolve',
        'period-save', 'periods-copy', 'extension-create', 'extension-revoke',
        'version-create', 'version-publish', 'version-withdraw',
        'rules-save', 'rule-add', 'policy-save',
        'rule-delete', 'case-save', 'case-delete', 'course-link',
    ];

    private function html(string $role, bool $branch = false): string
    {
        $user = $this->userWithRole($role, $branch ? $this->branchA : null);

        return $this->actingAs($user)->get('/')->assertOk()->getContent();
    }

    /** @param string[] $present @param string[] $absent */
    private function assertWrites(string $html, array $present, ?array $absent = null): void
    {
        $absent ??= array_values(array_diff(self::ALL_WRITES, $present));
        foreach ($present as $key) {
            $this->assertStringContainsString('data-ac-write="' . $key . '"', $html, "{$key} must be rendered");
        }
        foreach ($absent as $key) {
            $this->assertStringNotContainsString('data-ac-write="' . $key . '"', $html, "{$key} must NOT be rendered");
        }
    }

    public function test_general_manager_sees_the_whole_group_and_every_write_control(): void
    {
        $html = $this->html('super_admin');

        $this->assertStringContainsString(self::GROUP, $html);
        $this->assertStringContainsString('الأعوام والقواعد', $html);
        foreach (self::ALL_NAV as $nav) {
            $this->assertStringContainsString('data-ac-nav="' . $nav . '"', $html);
        }
        $this->assertWrites($html, self::ALL_WRITES, []);
    }

    public function test_office_director_sees_the_whole_group_and_every_write_control(): void
    {
        $html = $this->html('hq_studies_exams_office_director');

        $this->assertStringContainsString(self::GROUP, $html);
        $this->assertWrites($html, self::ALL_WRITES, []);
    }

    public function test_hq_exams_director_edits_rules_but_cannot_publish_or_manage_years_catalogue_periods(): void
    {
        $html = $this->html('hq_exams_director');

        $this->assertStringContainsString(self::GROUP, $html);
        $this->assertWrites($html, ['version-create', 'rules-save', 'rule-add', 'policy-save', 'rule-delete', 'case-save', 'case-delete']);
        $this->assertStringNotContainsString('data-ac-write="version-publish"', $html);
        $this->assertStringNotContainsString('data-ac-write="version-withdraw"', $html);
        foreach (['ac_rulesets', 'ac_editor', 'ac_subjects'] as $nav) {
            $this->assertStringContainsString('data-ac-nav="' . $nav . '"', $html);
        }
    }

    public function test_branch_manager_and_branch_exams_officer_see_rules_read_only(): void
    {
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $html = $this->html($role, true);

            $this->assertStringContainsString(self::GROUP, $html, $role);
            foreach (['ac_rulesets', 'ac_editor', 'ac_subjects'] as $nav) {
                $this->assertStringContainsString('data-ac-nav="' . $nav . '"', $html, "{$role} {$nav}");
            }
            $this->assertWrites($html, [], self::ALL_WRITES);
            // read-only screens still carry the views, the print link and the compare tool
            $this->assertStringContainsString('data-ac-screen="rulesets"', $html);
            $this->assertStringContainsString('data-ac-compare', $html);
            $this->assertStringContainsString('data-ac-readonly', $html, 'the editor explains why it is read-only');
        }
    }

    public function test_it_office_sees_nothing_of_the_group(): void
    {
        $html = $this->html('hq_it_office');

        $this->assertStringNotContainsString(self::GROUP, $html);
        $this->assertStringNotContainsString('data-ac-nav=', $html);
        $this->assertStringNotContainsString('data-ac-screen=', $html);
        $this->assertWrites($html, [], self::ALL_WRITES);
    }

    public function test_documents_head_and_student_affairs_see_only_the_enrollments_item(): void
    {
        foreach (['hq_documents_unit_head', 'hq_student_affairs'] as $role) {
            $html = $this->html($role);

            $this->assertStringContainsString(self::GROUP, $html, $role);
            $this->assertStringContainsString('data-ac-nav="ac_enrollments"', $html, $role);
            foreach (array_diff(self::ALL_NAV, ['ac_enrollments']) as $nav) {
                $this->assertStringNotContainsString('data-ac-nav="' . $nav . '"', $html, "{$role} {$nav}");
            }
            $this->assertStringContainsString('data-ac-screen="enrollments"', $html, $role);
            foreach (['years', 'subjects', 'periods', 'rulesets', 'editor', 'simulator'] as $screen) {
                $this->assertStringNotContainsString('data-ac-screen="' . $screen . '"', $html, "{$role} {$screen}");
            }
            $this->assertWrites($html, [], self::ALL_WRITES);
        }
    }

    public function test_simulator_and_ledger_by_role(): void
    {
        $gm = $this->html('super_admin');
        $this->assertStringContainsString('data-ac-screen="simulator"', $gm);
        $this->assertStringNotContainsString('data-ac-impact', $gm, 'the impact preview is hidden until a stored-marks provider is bound');
        $this->assertStringContainsString('data-ac-screen="enrollments"', $gm);

        // branch roles simulate and read cases (rules.view) and see the ledger, but cannot save, delete or preview the impact
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $html = $this->html($role, true);
            $this->assertStringContainsString('data-ac-screen="simulator"', $html, $role);
            $this->assertStringContainsString('data-ac-nav="ac_enrollments"', $html, $role);
            $this->assertStringNotContainsString('data-ac-write="case-save"', $html, $role);
            $this->assertStringNotContainsString('data-ac-write="case-delete"', $html, $role);
            $this->assertStringNotContainsString('data-ac-impact', $html, $role);
        }
        // the ledger is read-only: its markup carries no write control at all
        $ledger = File::get(resource_path('views/dashboard/sections/enrollments_ledger.blade.php'));
        $this->assertStringNotContainsString('data-ac-write', $ledger);
    }

    public function test_group_is_not_placed_under_the_locked_study_and_exams_block(): void
    {
        $html = $this->html('super_admin');
        $start = strpos($html, self::GROUP);
        $this->assertNotFalse($start);
        $end = strpos($html, 'الدراسة والامتحانات والكنترول', $start);
        $this->assertNotFalse($end, 'the group precedes the locked study block');

        $group = substr($html, $start, $end - $start);
        $this->assertStringNotContainsString('study_and_exams', $group);
        $this->assertStringNotContainsString('قريباً', $group);

        $locked = File::get(resource_path('views/dashboard/sections/study_and_exams.blade.php'));
        $this->assertStringNotContainsString('ac_', $locked);
        $this->assertStringNotContainsString('acOpen(', $locked);
        $this->assertStringNotContainsString('data-ac-', $locked);
    }

    public function test_every_academic_section_is_also_known_to_the_client_side_access_map(): void
    {
        $html = $this->html('super_admin');

        foreach (self::ALL_NAV as $nav) {
            $this->assertStringContainsString("'{$nav}':", $html, "canAccessSection must list {$nav}");
        }
    }
}
