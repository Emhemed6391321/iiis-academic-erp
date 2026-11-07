<?php

namespace Tests\Feature\Marks;

use App\Models\Department;
use App\Models\Marks\Mark;
use App\Services\Marks\DefaultSheetRosterResolver;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Facades\DB;

/** M-8: a subject that belongs to one section (subjects.department_id) is taught to that section's students only. */
class SubjectSectionRosterTest extends MarksTestCase
{
    use BuildsSheets;

    private Department $sectionA;

    private Department $sectionB;

    private function world(): void
    {
        $this->readyMarks();
        $this->sectionA = Department::create(['name' => 'قسم أ', 'code' => 'SEC-A']);
        $this->sectionB = Department::create(['name' => 'قسم ب', 'code' => 'SEC-B']);
    }

    private function inSection(Department $d)
    {
        return $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['department_id' => $d->id]);
    }

    private function key(int $code = 1101): MarkSheetKey
    {
        return new MarkSheetKey($this->branchA->id, $this->yearId, $this->level(1)->id, $this->subjectByCode($code), 'S1_EXAM', 'FIRST');
    }

    public function test_a_subject_without_a_section_keeps_the_whole_level(): void
    {
        $this->world();
        $a = $this->inSection($this->sectionA);
        $b = $this->inSection($this->sectionB);

        $ids = app(DefaultSheetRosterResolver::class)->enrollmentsFor($this->key())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
    }

    public function test_a_subject_of_one_section_lists_only_that_sections_students(): void
    {
        $this->world();
        $a = $this->inSection($this->sectionA);
        $b = $this->inSection($this->sectionB);
        DB::table('subjects')->where('id', $this->subjectByCode(1101))->update(['department_id' => $this->sectionA->id]);

        $ids = app(DefaultSheetRosterResolver::class)->enrollmentsFor($this->key())->pluck('id')->all();
        $this->assertSame([$a->id], $ids);
    }

    public function test_a_new_sheet_and_the_roster_sync_honour_the_section(): void
    {
        $this->world();
        DB::table('subjects')->where('id', $this->subjectByCode(1101))->update(['department_id' => $this->sectionA->id]);
        $a = $this->inSection($this->sectionA);
        $b = $this->inSection($this->sectionB);
        $user = $this->branchUser('branch_manager');

        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM'));
        $this->assertSame([$a->id], Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->all());

        $lateA = $this->inSection($this->sectionA);
        $lateB = $this->inSection($this->sectionB);
        $r = $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster")->assertOk();
        $this->assertSame(1, $r->json('data.added'));
        $ids = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->all();
        $this->assertEqualsCanonicalizing([$a->id, $lateA->id], $ids);
        $this->assertNotContains($lateB->id, $ids);
        $this->assertNotContains($b->id, $ids);
    }
}
