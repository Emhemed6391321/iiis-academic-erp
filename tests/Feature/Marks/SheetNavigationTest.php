<?php

namespace Tests\Feature\Marks;

use App\Models\SubjectYearName;

/**
 * 2.17.5: the sheet screen moves between sheets without going back to the list. Its choices follow the user's permissions
 * (branch picker for a general-administration user only, diploma periods only with marks.enter_diploma), and the list API
 * names each subject as it is named in the sheet's year.
 */
class SheetNavigationTest extends MarksTestCase
{
    use BuildsSheets;

    /** @return array<string, mixed> the navigation data the page hands to its script */
    private function navOf(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" id="sheet-nav-data">(.*?)<\/script>/s', $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_a_branch_user_gets_the_navigation_without_a_branch_picker_or_diploma_periods(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());

        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();
        foreach (['id="sheet-nav"', 'المقرر السابق', 'المقرر التالي', 'id="nav-subject"', 'id="nav-period"', 'فتح هذا الكشف'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('id="nav-branch"', $html);

        $nav = $this->navOf($html);
        $this->assertSame([], $nav['branches']);
        $this->assertArrayHasKey('S1_EXAM', $nav['periods']);
        $this->assertArrayNotHasKey('DIPLOMA_FINAL', $nav['periods']);
        $this->assertArrayNotHasKey('SECOND_ROUND_DIPLOMA', $nav['periods']);
        $this->assertNotEmpty($nav['levels']);
        $this->assertTrue($nav['can_create']);
    }

    public function test_a_general_administration_user_gets_the_branch_picker(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload());

        $html = $this->actingAs($this->hqDirector())->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();
        $this->assertStringContainsString('id="nav-branch"', $html);
        $this->assertNotEmpty($this->navOf($html)['branches']);
    }

    public function test_the_list_names_each_subject_as_it_is_named_in_the_sheet_year(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload());
        SubjectYearName::query()->updateOrCreate(['subject_id' => $sheet->subject_id, 'academic_year_id' => $sheet->academic_year_id], ['name' => 'اسم المقرر في هذا العام']);

        $rows = $this->actingAs($user)->getJson("/api/v1/marks/sheets?year={$sheet->academic_year_id}&level={$sheet->study_level_id}")->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $sheet->id);
        $this->assertSame('اسم المقرر في هذا العام', $row['subject_name']);
    }

    public function test_the_list_page_starts_on_the_current_year_not_on_the_first_year_of_the_table(): void
    {
        $this->readyMarks();
        // an older year with a smaller id, like the locked duplicate year on the live data
        $current = \App\Models\AcademicYear::current();
        $this->assertNotNull($current);
        $older = \App\Models\AcademicYear::query()->where('id', '<', $current->id)->first()
            ?? tap(\App\Models\AcademicYear::query()->orderBy('id')->first(), fn ($y) => $this->assertNotSame($y->id, $current->id, 'the fixture needs a year before the current one'));
        $this->assertNotNull($older);

        $html = $this->actingAs($this->branchUser('branch_manager'))->get('/marks/sheets')->assertOk()->getContent();
        $this->assertStringContainsString("filters: { branch_id: '', year: '{$current->id}'", $html);
    }

    public function test_the_list_page_offers_the_subject_filter_and_hides_diploma_periods_from_a_branch_user(): void
    {
        $this->readyMarks();
        $html = $this->actingAs($this->branchUser('branch_manager'))->get('/marks/sheets')->assertOk()->getContent();
        foreach (['id="filter-subject"', 'مسح الفلاتر', 'id="toggle-create"', '<optgroup label="العام الحالي">'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('<option value="DIPLOMA_FINAL">', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div'));
    }

    /** 2.19.1: both subject lists are built from the chosen level; hidden options still showed every level on phones. */
    public function test_the_subject_lists_are_built_from_the_chosen_level(): void
    {
        $this->readyMarks();
        $html = $this->actingAs($this->branchUser('branch_manager'))->get('/marks/sheets')->assertOk()->getContent();

        $this->assertStringContainsString('x-for="s in subjectsFor(filters.level)"', $html);
        $this->assertStringContainsString('x-for="s in subjectsFor(form.study_level_id)"', $html);
        $this->assertStringNotContainsString('x-show="!form.study_level_id ||', $html);
        $this->assertStringNotContainsString('x-show="!filters.level ||', $html);

        $this->assertSame(1, preg_match('/subjectList: (\[.*?\]),\n/', $html, $m));
        $list = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $subject = \App\Models\Subject::active()->first();
        $this->assertContains(['id' => $subject->id, 'name' => $subject->default_name, 'level' => $subject->study_year_id], $list);
    }
}
