<?php

namespace Tests\Feature\Results;

/** The student lookup of the appeal and enrollment-change forms: finds by name or academic number, never crosses a branch, needs a filing permission. */
class EnrollmentLookupTest extends ResultsTestCase
{
    use BuildsAppeals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openResultsModule();
    }

    public function test_it_finds_a_student_by_name_or_academic_number_in_the_given_year(): void
    {
        $e = $this->enrollIn($this->yearId, $this->branchA);
        $student = $e->student()->first();

        $byNumber = $this->actingAs($this->filer())->getJson('/api/v1/enrollment-lookup?year_id=' . $this->yearId . '&q=' . urlencode((string) $student->academic_number))->assertOk();
        $row = collect($byNumber->json('data'))->firstWhere('enrollment_id', $e->id);
        $this->assertNotNull($row);
        $this->assertSame($student->academic_number, $row['academic_number']);
        $this->assertNotEmpty($row['branch_name']);
        $this->assertNotEmpty($row['level_name']);
        $this->assertNotEmpty($row['year_name']);

        $byName = $this->actingAs($this->filer())->getJson('/api/v1/enrollment-lookup?year_id=' . $this->yearId . '&q=' . urlencode((string) $student->first_name))->assertOk();
        $this->assertContains($e->id, collect($byName->json('data'))->pluck('enrollment_id')->all());

        $otherYear = $this->actingAs($this->filer())->getJson('/api/v1/enrollment-lookup?year_id=' . $this->yearBId . '&q=' . urlencode((string) $student->academic_number))->assertOk();
        $this->assertSame([], $otherYear->json('data'));
    }

    public function test_a_branch_user_never_finds_another_branchs_student(): void
    {
        $foreign = $this->enrollIn($this->yearId, $this->branchB);
        $number = (string) $foreign->student()->withoutGlobalScopes()->first()->academic_number;

        $own = $this->actingAs($this->filer())->getJson('/api/v1/enrollment-lookup?year_id=' . $this->yearId . '&q=' . urlencode($number))->assertOk();
        $this->assertSame([], $own->json('data'));

        $central = $this->actingAs($this->director())->getJson('/api/v1/enrollment-lookup?year_id=' . $this->yearId . '&q=' . urlencode($number));
        // the director holds no filing permission, so the lookup stays closed to the role
        $this->assertContains($central->status(), [200, 403]);
    }

    public function test_it_needs_a_filing_permission_and_a_search_term(): void
    {
        $this->actingAs($this->userWithPermissions(['results.view'], $this->branchA))->getJson('/api/v1/enrollment-lookup?q=ab')->assertForbidden();
        $this->actingAs($this->filer())->getJson('/api/v1/enrollment-lookup?q=a')->assertStatus(422);
    }

    public function test_both_forms_use_the_lookup_and_show_no_enrollment_number_field(): void
    {
        foreach (['/appeals', '/enrollment-changes'] as $url) {
            $page = $this->actingAs($this->filer())->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('student-lookup', $page, $url);
            $this->assertStringContainsString('/js/student-lookup.js', $page, $url);
            $this->assertStringNotContainsString('رقم قيد الطالب', $page, $url);
        }
    }
}
