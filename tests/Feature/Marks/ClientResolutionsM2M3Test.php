<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use Illuminate\Support\Facades\DB;

/** Client decisions M-2 (blocking absence = attendance DAYS) and M-3 (roster sync runs when an editable sheet opens), INTEGRATION.md section 14. */
class ClientResolutionsM2M3Test extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    private function attend(int $studentId, string $date, string $status): void
    {
        DB::table('student_attendance')->insert(['student_id' => $studentId, 'record_date' => $date, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_m2_blocking_absence_counts_unexcused_attendance_days_inside_the_academic_year_not_absent_cells(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        // two absent exam cells on different subjects: they must NOT be what blocks
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();
        $this->saveSheet($user, $two, [['mark_id' => $this->markOf($two, $e)->id, 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1]])->assertOk();

        foreach (['2031-10-01', '2031-10-02', '2031-10-03'] as $d) {
            $this->attend($e->student_id, $d, 'ABSENT');
        }
        $this->attend($e->student_id, '2031-08-15', 'ABSENT');   // before the year: ignored
        $this->attend($e->student_id, '2032-07-15', 'ABSENT');   // after the year: ignored
        $this->attend($e->student_id, '2031-10-05', 'EXCUSED');
        $this->attend($e->student_id, '2031-10-06', 'LATE');
        $this->attend($e->student_id, '2031-10-07', 'PRESENT');
        $other = $this->enrollmentFor($this->branchA);
        $this->attend($other->student_id, '2031-10-01', 'ABSENT');  // another student: ignored
        $before = DB::table('student_attendance')->count();

        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();
        $this->assertSame(3, $r->json('data.absence.unexcused'));
        $this->assertSame(3, $r->json('data.absence.blocking'));
        $this->assertSame(1, $r->json('data.absence.excused'));
        $this->assertSame(1, $r->json('data.exam_absences.unexcused'));
        $this->assertSame(1, $r->json('data.exam_absences.excused'));
        // the limit comes from the published rule set, never from a constant
        $this->assertSame($this->version->policy['second_round']['absence_limit_by_type']['REGULAR'], $r->json('data.absence.limit'));
        $this->assertSame($before, DB::table('student_attendance')->count(), 'read only');
    }

    public function test_m2_without_attendance_records_the_counter_is_zero_even_with_absent_cells(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])->assertOk();

        $r = $this->actingAs($user)->getJson("/api/v1/marks/by-student/{$e->id}")->assertOk();
        $this->assertSame(0, $r->json('data.absence.blocking'));
        $this->assertSame(1, $r->json('data.exam_absences.unexcused'));
    }

    public function test_m2_the_by_student_page_labels_days_and_exam_absences_separately(): void
    {
        [$user, [$e]] = $this->entryWorld(1);
        $this->actingAs($user)->get("/marks/by-student/{$e->id}")->assertOk()
            ->assertSee('أيام الغياب بدون عذر')->assertSee('غياب الامتحانات')->assertSee('exam_absences', false);
    }

    public function test_m3_the_sheet_page_auto_syncs_once_silently_and_keeps_the_manual_button(): void
    {
        [$user, , $one] = $this->entryWorld(1);
        $html = $this->actingAs($user)->get("/marks/sheets/{$one->id}")->assertOk()->getContent();
        foreach (['autoSyncRoster', 'طلاب جدد أُضيفوا إلى الكشف', 'sync-roster', 'تحديث قائمة الطلاب'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_m3_get_sheet_never_writes_and_a_no_change_sync_writes_and_audits_nothing(): void
    {
        [$user, , $one] = $this->entryWorld(2);
        $this->enrollmentFor($this->branchA); // late student

        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count();
        $audit = DB::table('system_audit_trails')->count();
        $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->assertOk();
        $this->assertSame($marks, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count(), 'GET stays side-effect free');
        $this->assertSame($audit + 1, DB::table('system_audit_trails')->count(), 'opening the sheet writes only its view entry');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_SHEET_VIEWED')->count());

        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$one->id}/sync-roster")->assertOk()->assertJson(['data' => ['added' => 1]]);
        $this->assertSame($marks + 1, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->count());

        $audit = DB::table('system_audit_trails')->count();
        $stamp = Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->max('updated_at');
        $sheetStamp = DB::table('mark_sheets')->where('id', $one->id)->value('updated_at');
        $r = $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$one->id}/sync-roster")->assertOk();
        $this->assertSame([0, 0, 0], [$r->json('data.added'), $r->json('data.excluded'), $r->json('data.reactivated')]);
        $this->assertSame($audit, DB::table('system_audit_trails')->count());
        $this->assertSame($stamp, Mark::withoutGlobalScopes()->where('mark_sheet_id', $one->id)->max('updated_at'));
        $this->assertSame($sheetStamp, DB::table('mark_sheets')->where('id', $one->id)->value('updated_at'));
    }
}
