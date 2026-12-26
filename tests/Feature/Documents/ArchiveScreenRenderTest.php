<?php

namespace Tests\Feature\Documents;

/** T051: the archive panel renders by permission (view / reprint / reissue / revoke / approve) while the module is open. */
class ArchiveScreenRenderTest extends DocumentsTestCase
{
    private function home(\App\Models\User $user): string
    {
        return $this->actingAs($user)->get('/')->assertOk()->getContent();
    }

    public function test_the_director_sees_the_archive_with_revoke_and_approve_and_issues_central_documents(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('hq_studies_exams_office_director'));
        foreach (['data-od-archive', 'data-od-nav="official_documents"', 'data-od-stale-banner', 'data-od-reason-dialog', 'askReason(d, \'revoke\')', 'approve(d)', 'أرشيف الوثائق الصادرة'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('askReason(d, \'reissue\')', $html);
        $this->assertStringContainsString('data-od-action="issue"', $html, '2.35.1: the office issues the diploma documents');
    }

    public function test_the_documents_head_sees_reissue_and_reprint_and_the_issue_form(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('hq_documents_unit_head'));
        foreach (['data-od-archive', 'askReason(d, \'reissue\')', 'data-od-action="issue"', 'إعادة طباعة'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('askReason(d, \'revoke\')', $html);
    }

    /** 2.18.3: a branch issuer opens its own archive to print; reissue and revoke stay with HQ. */
    public function test_a_branch_issuer_has_a_print_only_archive_and_a_closed_module_hides_everything(): void
    {
        $this->assertStringNotContainsString('data-od-archive-table', $this->home($this->userWithRole('hq_studies_exams_office_director')), 'A-closed');

        $this->openModule();
        $html = $this->home($this->userWithRole('branch_exams_officer', $this->branchA));
        $this->assertStringContainsString('data-od-action="issue"', $html);
        $this->assertStringContainsString('data-od-archive-table', $html, 'B-branch');
        $this->assertStringContainsString('data-od-action="reprint"', $html);
        $this->assertStringNotContainsString('askReason(d, \'reissue\')', $html);
        $this->assertStringNotContainsString('askReason(d, \'revoke\')', $html);
        $this->assertStringNotContainsString('data-od-screen', $this->home($this->userWithRole('hq_it_office')));
    }

    public function test_the_stale_list_is_paged_through_the_archive_pager(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('hq_studies_exams_office_director'));
        foreach (['/api/v1/documents/stale?per_page=50&page=', 'data-od-archive-pager', 'stale.data.meta.total'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }
}
