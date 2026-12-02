<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use Illuminate\Support\Facades\DB;

/** By-student entry lists every course of the student and adds the missing cells of open periods on request. */
class ByStudentAllSubjectsTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    public function test_the_screen_lists_every_course_and_prepare_adds_the_missing_cells(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1, ['S1_EXAM']);

        $data = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->json('data');
        $subjects = collect($data['subjects']);
        $this->assertGreaterThan(2, $subjects->count(), 'all the courses of the level, not only the two open sheets');
        $this->assertTrue($subjects->firstWhere('subject_id', $one->subject_id)['has_cells']);
        $this->assertSame($subjects->count() - 2, $subjects->where('has_cells', false)->count());
        $this->assertSame($subjects->count() - 2, $data['missing'], 'only S1_EXAM is open');

        $r = $this->actingAs($user)->postJson("/api/v1/marks/by-student/{$e->id}/prepare")->assertOk();
        $this->assertSame($subjects->count() - 2, $r->json('data.added'));
        $this->assertSame([], $r->json('data.refused'));

        $after = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk()->json('data');
        $this->assertSame(0, $after['missing']);
        $this->assertCount($subjects->count(), $after['cells']);
        $this->assertTrue(collect($after['subjects'])->every(fn ($s) => $s['has_cells']));
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->where('period_key', '!=', 'S1_EXAM')->count(), 'closed periods open nothing');
    }

    public function test_prepare_adds_a_late_student_to_an_open_sheet_and_is_idempotent(): void
    {
        [$user, , $one] = $this->entryWorld(1, ['S1_EXAM']);
        $late = $this->enrollmentFor($this->branchA);
        $this->assertFalse(Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->where('enrollment_id', $late->id)->exists());

        $this->actingAs($user)->postJson("/api/v1/marks/by-student/{$late->id}/prepare")->assertOk();
        $this->assertTrue(Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->where('enrollment_id', $late->id)->exists());

        $sheets = MarkSheet::withoutGlobalScopes()->count();
        $marks = DB::table('marks')->count();
        $this->actingAs($user)->postJson("/api/v1/marks/by-student/{$late->id}/prepare")->assertOk()->assertJsonPath('data.added', 0);
        $this->assertSame($sheets, MarkSheet::withoutGlobalScopes()->count());
        $this->assertSame($marks, DB::table('marks')->count());
    }

    /** @isolates POST api/v1/marks/by-student/{enrollment}/prepare */
    public function test_an_approved_sheet_is_reported_not_changed_and_another_branch_is_refused(): void
    {
        [$user, , $one] = $this->entryWorld(1, ['S1_EXAM']);
        DB::table('mark_sheets')->where('id', $one->id)->update(['status' => 'branch_approved']);
        $late = $this->enrollmentFor($this->branchA);

        $refused = collect($this->actingAs($user)->postJson("/api/v1/marks/by-student/{$late->id}/prepare")->assertOk()->json('data.refused'));
        $this->assertSame(1, $refused->where('period_key', 'S1_EXAM')->count());
        $this->assertFalse(Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->where('enrollment_id', $late->id)->exists());

        $this->actingAs($this->otherBranchManager())->postJson("/api/v1/marks/by-student/{$late->id}/prepare")->assertNotFound();
    }
}
