<?php

namespace Tests\Feature\Documents;

use DOMDocument;
use DOMElement;

/** T037: the issue screen renders for an issuer while the module is open, is absent otherwise, and sits in no hidden container. */
class IssueScreenRenderTest extends PassFormTestCase
{
    private function home(\App\Models\User $user): string
    {
        return $this->actingAs($user)->get('/')->assertOk()->getContent();
    }

    public function test_the_screen_and_sidebar_entry_render_for_an_issuer_when_open(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('branch_exams_officer', $this->branchA));

        foreach (['data-od-screen="issue"', 'data-od-search', 'data-od-type', 'data-od-action="issue"', 'data-od-nav="official_documents"', 'window.officialDocumentsScreen'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }

        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xp = new \DOMXPath($dom);
        $node = $xp->query('//*[@data-od-screen="issue"]')->item(0);
        $this->assertNotNull($node);
        for ($p = $node->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            $this->assertFalse($p->hasAttribute('hidden'), '<' . $p->tagName . '> above the screen is hidden');
            $this->assertFalse($p->hasAttribute('x-show'), '<' . $p->tagName . '> above the screen has x-show');
        }
    }

    public function test_the_screen_is_absent_when_the_module_is_closed_or_the_user_cannot_issue(): void
    {
        $this->assertStringNotContainsString('data-od-screen', $this->home($this->userWithRole('branch_exams_officer', $this->branchA)));

        $this->openModule();
        $this->assertStringNotContainsString('data-od-screen', $this->home($this->userWithRole('hq_it_office')));
    }

    public function test_the_screen_offers_an_enrollment_choice_and_every_round(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('branch_exams_officer', $this->branchA));

        foreach (['data-od-enrollment', 'data-od-round', 'الامتحان الخاص', 'امتحان الملحق', "/enrollments'", 'enrollment_id'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function test_the_enrollment_list_of_another_branch_student_is_not_found_for_a_branch_user(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment($this->branchB);

        $this->actingAs($this->userWithRole('branch_exams_officer', $this->branchA))->getJson("/api/v1/academic/students/{$e->student_id}/enrollments")->assertStatus(404);
    }

    public function test_a_branch_user_lists_the_enrollments_of_an_own_branch_student(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment($this->branchA);

        $this->actingAs($this->userWithRole('branch_exams_officer', $this->branchA))->getJson("/api/v1/academic/students/{$e->student_id}/enrollments")->assertOk()->assertJsonPath('data.0.id', $e->id);
    }
}
