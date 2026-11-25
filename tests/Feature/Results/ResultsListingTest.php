<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Services\Results\ResultComputationService;
use Illuminate\Support\Facades\DB;

/** T031 (listing half) / T038: the results list returns the consecutive-fail flag (FR-033 / SC-008) and the pages render it. */
class ResultsListingTest extends ResultsTestCase
{
    /** @return array<string, StudentEnrollment> keyed streak | single | recovered */
    private function history(): array
    {
        $this->publishBothYears();
        $out = [];
        foreach (['streak' => ['REPEAT', 'REPEAT'], 'single' => [null, 'REPEAT'], 'recovered' => ['PROMOTED', 'REPEAT']] as $key => [$previous, $own]) {
            $now = $this->enrollIn($this->yearBId, $this->branchA);
            if ($previous !== null) {
                $old = $this->enrollIn($this->yearId, $this->branchA);
                DB::table('student_enrollments')->where('id', $now->id)->update(['previous_enrollment_id' => $old->id]);
                EnrollmentResult::factory()->outcome($previous)->create(['enrollment_id' => $old->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId]);
            }
            EnrollmentResult::factory()->outcome($own)->create(['enrollment_id' => $now->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearBId]);
            $out[$key] = $now;
        }

        return $out;
    }

    public function test_the_list_flags_a_student_who_failed_two_years_in_a_row(): void
    {
        $e = $this->history();
        $this->openResultsModule();

        $r = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->getJson("/api/v1/results?year={$this->yearBId}")->assertOk();

        $rows = collect($r->json('data.rows'))->keyBy('enrollment_id');
        $this->assertSame(3, $r->json('data.total'));
        $this->assertSame(2, $rows[$e['streak']->id]['consecutive_fails']);
        $this->assertTrue($rows[$e['streak']->id]['consecutive_fails_flag']);
        $this->assertSame(1, $rows[$e['single']->id]['consecutive_fails']);
        $this->assertFalse($rows[$e['single']->id]['consecutive_fails_flag']);
        $this->assertSame(1, $rows[$e['recovered']->id]['consecutive_fails']);
        $this->assertFalse($rows[$e['recovered']->id]['consecutive_fails_flag']);
    }

    public function test_the_list_searches_the_whole_year_by_name_or_number_within_the_branch(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $a = $this->enrollIn($this->yearId, $this->branchA);
        $other = $this->enrollIn($this->yearId, $this->branchA);
        $foreign = $this->enrollIn($this->yearId, $this->branchB);
        foreach ([[$a, $this->branchA], [$other, $this->branchA], [$foreign, $this->branchB]] as [$e, $b]) {
            EnrollmentResult::factory()->outcome('PROMOTED')->create(['enrollment_id' => $e->id, 'branch_id' => $b->id, 'academic_year_id' => $this->yearId]);
        }
        $student = \App\Models\Student::withoutGlobalScopes()->find($a->student_id);
        $user = $this->resultsUser('branch_exams_officer', $this->branchA);
        $ids = fn (string $q) => collect($this->actingAs($user)->getJson("/api/v1/results?year={$this->yearId}&per_page=1&q=" . urlencode($q))->assertOk()->json('data.rows'))->pluck('enrollment_id')->all();

        $this->assertSame([$a->id], $ids((string) $student->academic_number));
        $this->assertSame([$a->id], $ids($student->first_name . ' ' . $student->family_name . ' ' . $student->academic_number));
        $this->assertSame([], $ids('zzzz-none'));
        $foreignStudent = \App\Models\Student::withoutGlobalScopes()->find($foreign->student_id);
        $this->assertSame([], $ids((string) $foreignStudent->academic_number), 'another branch never appears');
        $this->actingAs($user)->get("/results?year={$this->yearId}&q=" . urlencode((string) $student->academic_number))->assertOk()
            ->assertSee('value="' . e((string) $student->academic_number) . '"', false);
    }

    public function test_the_list_filters_by_level_and_outcome(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $l1 = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 1);
        $l2 = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 2);
        $l3 = $this->enrollIn($this->yearId, $this->branchA, 'REGULAR', 3);
        foreach ([[$l1, 'PROMOTED'], [$l2, 'REPEAT'], [$l3, 'GRADUATED']] as [$e, $outcome]) {
            EnrollmentResult::factory()->outcome($outcome)->create(['enrollment_id' => $e->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId]);
        }
        $user = $this->resultsUser('branch_exams_officer', $this->branchA);
        $ids = fn (string $query) => collect($this->actingAs($user)->getJson("/api/v1/results?year={$this->yearId}{$query}")->assertOk()->json('data.rows'))->pluck('enrollment_id')->all();

        $this->assertEqualsCanonicalizing([$l1->id, $l2->id, $l3->id], $ids(''));
        $this->assertSame([$l2->id], $ids('&level=2'));
        $this->assertSame([$l3->id], $ids('&outcome=GRADUATED'));
        $this->assertSame([], $ids('&level=1&outcome=REPEAT'));
        $this->actingAs($user)->getJson("/api/v1/results?year={$this->yearId}&outcome=BOGUS")->assertStatus(422);
        $this->actingAs($user)->getJson('/api/v1/results')->assertStatus(422); // the year is required
    }

    public function test_the_list_page_renders_arabic_with_the_flagged_row_coloured_and_no_raw_codes(): void
    {
        $e = $this->history();
        $this->openResultsModule();

        $html = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/results?year={$this->yearBId}")->assertOk()->getContent();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        foreach (['النتائج', 'العام الدراسي', 'القرار', 'سنوات الرسوب المتتالية', 'إعادة السنة'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $dom = $this->dom($html);
        $xp = new \DOMXPath($dom);
        foreach (['results-filters', 'results-table', 'results-legend'] as $id) {
            $this->assertNotHidden($dom, $id);
        }
        $flagged = $xp->query('//tr[contains(@class,"fail-streak")]');
        $this->assertSame(1, $flagged->length, 'exactly the two-years-in-a-row student is coloured');
        $this->assertSame((string) $e['streak']->id, $flagged->item(0)->getAttribute('data-enrollment'));
        $this->assertSame(3, $xp->query('//tbody/tr')->length);
        $this->assertStringContainsString('2 سنوات متتالية', $html);
        foreach (['REPEAT', 'PROMOTED', 'COMPUTED', 'STALE'] as $raw) {
            $this->assertStringNotContainsString('>' . $raw . '<', $html, "raw code {$raw} must not be visible");
        }
    }

    public function test_the_list_page_says_so_when_there_is_nothing_to_show(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();

        $html = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/results?year={$this->yearId}")->assertOk()->getContent();

        $this->assertStringContainsString('لا توجد نتائج محتسبة', $html);
    }

    public function test_the_detail_page_shows_the_subjects_the_decision_and_the_streak(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $old = $this->enrollIn($this->yearId, $this->branchA);
        $now = $this->enrollIn($this->yearBId, $this->branchA);
        DB::table('student_enrollments')->where('id', $now->id)->update(['previous_enrollment_id' => $old->id]);
        EnrollmentResult::factory()->outcome('REPEAT')->create(['enrollment_id' => $old->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId]);
        $this->approveLevelMarks($this->branchA, 1, [$now->id => 'fail3'], 'REGULAR', $this->yearBId);
        for ($d = 1; $d <= 4; $d++) { // year B tolerates 3 absence days: 4 unexcused days make the second round unavailable
            DB::table('student_attendance')->insert(['student_id' => $now->student_id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearBId, 'record_date' => '2032-10-0' . $d, 'status' => 'ABSENT', 'created_at' => now(), 'updated_at' => now()]);
        }
        app(ResultComputationService::class)->computeForEnrollment($now->id, 'FIRST');

        $html = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/results/enrollments/{$now->id}")->assertOk()->getContent();

        $dom = $this->dom($html);
        foreach (['student-header', 'fail-streak-badge'] as $id) {
            $this->assertNotHidden($dom, $id);
        }
        $xp = new \DOMXPath($dom);
        $this->assertGreaterThanOrEqual(12, $xp->query('//div[contains(@class,"result-round")]//tbody/tr')->length);
        $this->assertGreaterThanOrEqual(3, $xp->query('//tr[contains(@class,"fail")]')->length, 'failed subjects are coloured');
        foreach (['إعادة السنة', 'الدور الأول', 'راسب', 'سنوات متتالية'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['REPEAT', 'FIRST', 'COMPUTED', 'FAIL'] as $raw) {
            $this->assertStringNotContainsString('>' . $raw . '<', $html, "raw code {$raw} must not be visible");
        }
    }

    public function test_an_enrollment_without_a_final_row_shows_what_is_missing(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $e = $this->enrollIn($this->yearId, $this->branchA); // no approved marks at all

        $html = $this->actingAs($this->resultsUser('branch_exams_officer', $this->branchA))->get("/results/enrollments/{$e->id}")->assertOk()->getContent();

        $this->assertStringContainsString('النتيجة غير مكتملة', $html);
        $this->assertStringContainsString('لم تُحتسب نتيجة لهذا القيد بعد', $html);
    }

    public function test_the_sidebar_links_to_results_only_while_the_module_is_open_and_for_holders_of_the_permission(): void
    {
        $group = 'data-results-sidebar-group="results-rollover"';
        $user = $this->resultsUser('branch_exams_officer', $this->branchA);

        $this->assertStringNotContainsString($group, $this->actingAs($user)->get('/')->assertOk()->getContent(), 'closed module: nothing at all');

        $this->openResultsModule();
        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString($group, $html);
        $this->assertStringContainsString('data-results-nav="results"', $html);
        $this->assertStringContainsString('href="/results"', $html);

        $nobody = $this->userWithPermissions(['marks.view'], $this->branchA);
        $this->assertStringNotContainsString($group, $this->actingAs($nobody)->get('/')->assertOk()->getContent());
    }

    private function dom(string $html): \DOMDocument
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return $dom;
    }

    private function assertNotHidden(\DOMDocument $dom, string $id): void
    {
        $node = $dom->getElementById($id);
        $this->assertNotNull($node, "#{$id} exists");
        for ($p = $node; $p instanceof \DOMElement; $p = $p->parentNode) {
            $tag = $p->tagName;
            $this->assertFalse($p->hasAttribute('hidden'), "<{$tag}> above #{$id} is hidden");
            $this->assertFalse($p->hasAttribute('x-show'), "<{$tag}> above #{$id} has x-show");
            $this->assertFalse($p->hasAttribute('x-if'), "<{$tag}> above #{$id} has x-if");
            $this->assertFalse($p->hasAttribute('x-cloak'), "<{$tag}> above #{$id} has x-cloak");
            $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/i', $p->getAttribute('style'));
            $this->assertDoesNotMatchRegularExpression('/\b(hidden|invisible)\b/', $p->getAttribute('class'));
        }
    }
}
