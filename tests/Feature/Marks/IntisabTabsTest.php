<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Str;

/** Regular and انتساب students of one sheet are shown apart: separate tabs on the page and separate sections in the review print. */
class IntisabTabsTest extends MarksTestCase
{
    use BuildsSheets;

    public function test_the_sheet_reports_progress_per_enrollment_type_and_the_print_has_one_section_per_type(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'سالم']);
        $this->enrollmentFor($this->branchA, 'INTISAB', 1, ['first_name' => 'عمر']);
        $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => 'خالد']);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S2_EXAM', 1, 1101));

        $data = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data');
        $types = array_column($data['cells'], 'enrollment_type');
        $this->assertSame(2, count(array_keys($types, 'REGULAR')));
        $this->assertSame(1, count(array_keys($types, 'INTISAB')));

        $intisab = collect($data['cells'])->firstWhere('enrollment_type', 'INTISAB');
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $intisab['mark_id'], 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1],
        ]])->assertOk();

        $progress = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}")->assertOk()->json('data.progress');
        $this->assertSame(['required' => 2, 'filled_required' => 0], $progress['by_type']['REGULAR']);
        $this->assertSame(['required' => 1, 'filled_required' => 1], $progress['by_type']['INTISAB']);
        $this->assertSame(3, $progress['required']);

        $print = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$sheet->id}/review-print")->assertOk()->json('data');
        $this->assertSame(['REGULAR', 'REGULAR', 'INTISAB'], array_column($print['students'], 'enrollment_type'), 'regular students first');
        $this->assertSame([1, 2, 1], array_column($print['students'], 'index'), 'each section is numbered from 1');
        $this->assertSame(['REGULAR', 'INTISAB'], array_column($print['sections'], 'type'));
        $this->assertCount(1, $print['sections'][1]['students']);

        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}/review-print")->assertOk()->getContent();
        $this->assertStringContainsString('طلاب النظام (2)', $html);
        $this->assertStringContainsString('طلاب الانتساب (1)', $html);
    }

    public function test_a_sheet_with_one_type_prints_without_section_headings(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 1);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S2_EXAM', 1, 1101));

        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}/review-print")->assertOk()->getContent();
        $this->assertStringNotContainsString('طلاب النظام (', $html);
        $this->assertStringNotContainsString('class="section"', $html);
    }

    public function test_the_page_offers_the_two_tabs(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 1);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload('S2_EXAM', 1, 1101));

        $html = $this->actingAs($user)->get("/marks/sheets/{$sheet->id}")->assertOk()->getContent();
        foreach (['id="type-tabs"', "طلاب النظام (", "طلاب الانتساب (", 'hasBothTypes()', 'tabCells()', 'by_type'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
