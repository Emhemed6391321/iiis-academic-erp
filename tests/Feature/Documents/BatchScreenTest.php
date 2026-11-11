<?php

namespace Tests\Feature\Documents;

/** The bulk-issue screen renders for an issuer only, and its candidate list is branch-isolated. */
class BatchScreenTest extends PassFormTestCase
{
    public function test_the_bulk_card_renders_for_an_issuer_with_its_endpoints(): void
    {
        $this->openModule();
        $html = $this->actingAs($this->userWithRole('branch_exams_officer', $this->branchA))->get('/')->assertOk()->getContent();

        foreach (['data-od-batch', 'data-od-batch-round', 'إصدار بالجملة', 'الحد الأقصى 200', 'تحديد الكل', 'data-od-action="batch-refresh"', '/api/v1/documents/batch-candidates', "'/api/v1/documents/batch'"] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('data-od-batch-branch', $html);
    }

    public function test_the_bulk_card_is_absent_for_a_user_who_cannot_issue(): void
    {
        $this->openModule();
        $this->assertStringNotContainsString('data-od-batch', $this->actingAs($this->userWithRole('hq_it_office'))->get('/')->assertOk()->getContent());
    }

    public function test_candidates_list_only_the_own_branch_and_refuse_a_non_issuer(): void
    {
        $this->openModule();
        $a = $this->enrollIn($this->branchA);
        $b = $this->enrollIn($this->branchB);
        $q = '?year=' . $a->academic_year_id . '&level=' . $a->study_year_id;

        $res = $this->actingAs($this->userWithRole('branch_exams_officer', $this->branchA))->getJson('/api/v1/documents/batch-candidates' . $q)->assertOk();
        $this->assertSame([$a->student_id], array_column($res->json('data'), 'student_id'));
        $this->assertNotContains($b->student_id, array_column($res->json('data'), 'student_id'));
        $this->assertSame(1, $res->json('meta.total'));

        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/documents/batch-candidates' . $q)->assertStatus(403);
    }
}
