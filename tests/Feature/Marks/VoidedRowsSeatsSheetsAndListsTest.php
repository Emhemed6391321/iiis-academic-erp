<?php

namespace Tests\Feature\Marks;

use App\Services\Marks\SheetReviewPrintBuilder;
use App\Services\Marks\SheetViewBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Data-safety audit of feature 007 (marks side): rows voided by an import rollback never get a seat number, never appear on a roster,
 * a printed review sheet or a student list, even where the query drops the branch scope with withoutGlobalScopes().
 */
class VoidedRowsSeatsSheetsAndListsTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    public function test_a_voided_enrollment_gets_no_seat_number(): void
    {
        $this->seatWorld();
        $keep = $this->named($this->branchA, 'سالم');
        $gone = $this->named($this->branchA, 'منصور');
        DB::table('student_enrollments')->where('id', $gone->id)->update(['import_voided_at' => now()]);

        $this->generateSeats($this->branchUser('branch_manager'))->assertOk()->assertJsonPath('data.issued', 1);
        $this->assertNotNull($this->seatOf($keep));
        $this->assertNull($this->seatOf($gone));
    }

    public function test_a_voided_mark_is_not_on_the_review_print_or_the_sheet_view_roster(): void
    {
        $this->seatWorld();
        $this->publishRules();
        $this->openPeriod('S1_EXAM');
        $a = $this->named($this->branchA, 'أحمد');
        $b = $this->named($this->branchA, 'بكر');
        $manager = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM'));
        DB::table('marks')->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $b->id)->update(['import_voided_at' => now()]);

        $names = collect(app(SheetReviewPrintBuilder::class)->build($sheet, $manager)['students'])->pluck('name')->all();
        $this->assertCount(1, $names);
        $this->assertStringContainsString('أحمد', $names[0]);

        $view = app(SheetViewBuilder::class)->build($sheet->fresh(), $manager);
        $this->assertSame(1, $view['progress']['total'], 'the entry roster shows the visible mark only');
    }

    public function test_a_voided_student_is_not_in_the_official_registry(): void
    {
        $this->seatWorld();
        $keep = $this->named($this->branchA, 'سالم');
        $gone = $this->named($this->branchA, 'منصور');
        DB::table('students')->where('id', $gone->student_id)->update(['import_voided_at' => now()]);

        $r = $this->actingAs($this->superAdmin())->getJson('/api/v1/students/registry')->assertOk();
        $ids = collect($r->json('data.data') ?? $r->json('data') ?? [])->pluck('id')->all();
        $this->assertContains($keep->student_id, $ids);
        $this->assertNotContains($gone->student_id, $ids);
    }
}
