<?php

namespace Tests\Feature\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\AcademicYear;
use App\Models\Marks\MarkSheet;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Marks\SheetFactory;

/**
 * Feature 005 US7 / T094: a CLOSED academic year opens no new mark sheet (the existing ones are only edited through an unlock);
 * the same call on an open year still works.
 */
class ClosedYearSheetCreationTest extends MarksTestCase
{
    use BuildsSheets;

    private function open(): array
    {
        return app(SheetFactory::class)->open($this->hqDirector(), $this->branchA->id, [
            'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $this->subjectByCode(1101), 'period_key' => 'S1_COURSEWORK', 'round' => 'FIRST',
        ]);
    }

    public function test_an_open_year_still_opens_its_sheets_and_a_closed_one_refuses_new_ones(): void
    {
        $this->publishRules();
        $this->openPeriod('S1_COURSEWORK');
        $this->enrollmentFor($this->branchA);

        [$sheet, $created] = $this->open();
        $this->assertTrue($created);

        app(AcademicYearLifecycleService::class)->close(AcademicYear::findOrFail($this->yearId), 'إغلاق العام لاختبار منع الكشوف الجديدة');
        $this->assertSame(1, MarkSheet::withoutGlobalScopes()->count());

        $this->expectException(InvalidMarkInput::class);
        $this->expectExceptionMessage('العام الدراسي مغلق');
        app(SheetFactory::class)->open($this->hqDirector(), $this->branchA->id, [
            'academic_year_id' => $this->yearId, 'study_level_id' => $this->level(1)->id, 'subject_id' => $this->subjectByCode(1102), 'period_key' => 'S1_COURSEWORK', 'round' => 'FIRST',
        ]);
    }
}
