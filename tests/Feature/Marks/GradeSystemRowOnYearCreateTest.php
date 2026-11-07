<?php

namespace Tests\Feature\Marks;

use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;

/** legacy-ownership-plan O-1: a year created after the 004 migration backfill gets its MARKS row at creation. */
class GradeSystemRowOnYearCreateTest extends MarksTestCase
{
    public function test_creating_a_year_records_a_marks_system_row_once(): void
    {
        $this->actingAs($this->superAdmin());
        $year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2040-2041', 'name' => 'عام 2040-2041', 'start_date' => '2040-09-01', 'end_date' => '2041-06-30',
        ]);

        $rows = DB::table('academic_year_grade_systems')->where('academic_year_id', $year->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('MARKS', $rows[0]->system);
    }
}
