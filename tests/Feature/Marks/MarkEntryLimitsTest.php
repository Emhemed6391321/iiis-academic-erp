<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Exceptions\AuditWriteFailedException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;

/** T026: limits, shapes, derived keys, level-3 visibility, blind/intisab cells, status rules and the in-transaction audit. */
class MarkEntryLimitsTest extends MarksTestCase
{
    use BuildsSheets;

    private function setup1(string $period = 'S1_EXAM', string $type = 'REGULAR', int $subject = 1101): array
    {
        $this->readyMarks();
        $e = $this->enrollmentFor($this->branchA, $type);
        $user = $this->branchUser('branch_manager');
        $sheet = $this->sheetFor($user, $this->sheetPayload($period, 1, $subject));
        $mark = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->firstOrFail();

        return [$user, $sheet, $mark, $e];
    }

    private function save($user, MarkSheet $sheet, array $cells, array $extra = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", $extra + ['batch_uuid' => (string) \Illuminate\Support\Str::uuid(), 'cells' => $cells]);
    }

    public function test_a_valid_save_stores_the_raw_value_bumps_the_version_and_audits_the_seven_fields(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        $r = $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 27, 'status' => 'VALUE', 'expected_version' => 1]]);
        $r->assertOk()->assertJson(['success' => true, 'data' => ['saved' => 1, 'cells' => [['mark_id' => $mark->id, 'version' => 2]]]]);

        $fresh = Mark::withoutGlobalScopes()->find($mark->id);
        $this->assertSame('27.00', $fresh->raw_value);
        $this->assertSame('VALUE', $fresh->entry_status);
        $this->assertSame($user->id, (int) $fresh->entered_by);

        $row = DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->first();
        $this->assertNotNull($row);
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertStringContainsString("sheet:{$sheet->id}", (string) $row->entity_id);
        $this->assertStringContainsString("subject:{$sheet->subject_id}", (string) $row->entity_id);

        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 20, 'expected_version' => 2]])->assertOk();
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_CHANGED')->count());
    }

    public function test_a_value_above_the_maximum_is_422_limit_exceeded_naming_the_maximum_and_saves_nothing(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        $r = $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 29, 'expected_version' => 1]]);
        $r->assertStatus(422)->assertJson(['success' => false, 'code' => 'limit_exceeded']);
        $this->assertStringContainsString('28', $r->json('message') . json_encode($r->json('errors'), JSON_UNESCAPED_UNICODE));
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($mark->id)->entry_status);
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());

        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 28, 'expected_version' => 1]])->assertOk();
    }

    public function test_negative_non_numeric_and_fractional_marks_are_rejected(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        foreach ([-1, 'abc', 10.5, '10.25', '7.5', [], true] as $bad) {
            $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => $bad, 'expected_version' => 1]])
                ->assertStatus(422)->assertJson(['success' => false, 'code' => 'validation']);
        }
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($mark->id)->entry_status);
        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => '10.00', 'expected_version' => 1]])->assertOk();
    }

    public function test_derived_fields_are_rejected_wherever_they_appear(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        foreach (['total', 'percentage', 'grade', 'result'] as $key) {
            $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1, $key => 50]])
                ->assertStatus(422)->assertJson(['code' => 'derived_field_rejected']);
            $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1]], [$key => 50])
                ->assertStatus(422)->assertJson(['code' => 'derived_field_rejected']);
        }
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($mark->id)->entry_status);
    }

    public function test_status_rules_cheating_and_absence_keep_no_value(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 12, 'status' => 'ABSENT_UNEXCUSED', 'expected_version' => 1]])
            ->assertStatus(422)->assertJson(['code' => 'validation']);
        $this->save($user, $sheet, [['mark_id' => $mark->id, 'status' => 'BOGUS', 'expected_version' => 1]])->assertStatus(422);

        $this->save($user, $sheet, [['mark_id' => $mark->id, 'status' => 'CHEATING', 'expected_version' => 1]])->assertOk();
        $m = Mark::withoutGlobalScopes()->find($mark->id);
        $this->assertSame('CHEATING', $m->entry_status);
        $this->assertNull($m->raw_value);
    }

    public function test_level_three_branch_user_gets_period_cells_and_never_the_diploma_exam(): void
    {
        $this->readyMarks();
        $this->enrollmentFor($this->branchA, 'REGULAR', 3);
        $manager = $this->branchUser('branch_manager');
        $hq = $this->hqExamsDirector();

        $period = $this->createSheet($manager, $this->sheetPayload('P1_COURSEWORK', 3, 3101));
        $period->assertStatus(201)->assertJson(['data' => ['component' => 'PERIOD']]);

        $this->createSheet($manager, $this->sheetPayload('DIPLOMA_FINAL', 3, 3101))->assertStatus(403);
        $diploma = $this->sheetFor($hq, $this->sheetPayload('DIPLOMA_FINAL', 3, 3101, ['branch_id' => $this->branchA->id]));

        $ids = array_column($this->actingAs($manager)->getJson('/api/v1/marks/sheets')->assertOk()->json('data'), 'id');
        $this->assertSame([$period->json('data.id')], $ids, 'the branch user never lists the diploma sheet');
        $this->actingAs($manager)->getJson("/api/v1/marks/sheets/{$diploma->id}")->assertStatus(404);

        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $diploma->id)->firstOrFail();
        $this->save($manager, $diploma, [['mark_id' => $cell->id, 'value' => 10, 'expected_version' => 1]])->assertStatus(404);
        $this->save($hq, $diploma, [['mark_id' => $cell->id, 'value' => 10, 'expected_version' => 1]])->assertOk();
    }

    public function test_a_blind_exempt_student_is_not_required_in_the_exemptible_subject_only(): void
    {
        $this->readyMarks();
        $blind = $this->enrollmentFor($this->branchA);
        $sighted = $this->enrollmentFor($this->branchA);
        DB::table('students')->where('id', $blind->student_id)->update(['computer_exempt' => true]);
        $manager = $this->branchUser('branch_manager');

        $computer = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM', 1, 1111));
        $required = Mark::withoutGlobalScopes()->where('mark_sheet_id', $computer->id)->pluck('is_required', 'enrollment_id')->all();
        $this->assertFalse((bool) $required[$blind->id]);
        $this->assertTrue((bool) $required[$sighted->id]);

        $other = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM', 1, 1101));
        $this->assertTrue((bool) Mark::withoutGlobalScopes()->where('mark_sheet_id', $other->id)->where('enrollment_id', $blind->id)->value('is_required'));
    }

    public function test_intisab_limits_come_from_the_rule_set(): void
    {
        $this->readyMarks();
        $reg = $this->enrollmentFor($this->branchA);
        $int = $this->enrollmentFor($this->branchA, 'INTISAB');
        $manager = $this->branchUser('branch_manager');

        $cw = $this->sheetFor($manager, $this->sheetPayload('S1_COURSEWORK', 1, 1101));
        $byEnrollment = Mark::withoutGlobalScopes()->where('mark_sheet_id', $cw->id)->get()->keyBy('enrollment_id');
        $this->assertSame('12.00', $byEnrollment[$reg->id]->max_value);
        $this->assertTrue($byEnrollment[$reg->id]->is_required);
        $this->assertFalse($byEnrollment->has($int->id), 'intisab has no coursework, so he is not in a coursework sheet');

        // one exam at the end of the year, out of the whole maximum (studies office, 2026-12-09): none in the first semester
        $s1 = $this->sheetFor($manager, $this->sheetPayload('S1_EXAM', 1, 1101));
        $s1Marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $s1->id)->get()->keyBy('enrollment_id');
        $this->assertSame('28.00', $s1Marks[$reg->id]->max_value);
        $this->assertFalse($s1Marks->has($int->id), 'no first-semester exam for intisab');

        $s2 = $this->sheetFor($manager, $this->sheetPayload('S2_EXAM', 1, 1101));
        $s2Marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $s2->id)->get()->keyBy('enrollment_id');
        $this->assertSame('28.00', $s2Marks[$reg->id]->max_value);
        $this->assertSame('80.00', $s2Marks[$int->id]->max_value);
        $this->assertTrue($s2Marks[$int->id]->is_required);
    }

    public function test_a_closed_period_blocks_the_save_and_an_approved_sheet_is_locked(): void
    {
        [$user, $sheet, $mark] = $this->setup1();

        $this->openPeriod('S1_EXAM', null, false);
        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1]])
            ->assertStatus(422)->assertJson(['code' => 'period_closed']);

        $this->openPeriod('S1_EXAM');
        DB::table('mark_sheets')->where('id', $sheet->id)->update(['status' => 'branch_approved']);
        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1]])
            ->assertStatus(423)->assertJson(['code' => 'locked']);
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($mark->id)->entry_status);
    }

    public function test_a_super_admin_override_of_a_closed_period_is_audited_in_the_same_save(): void
    {
        [, $sheet, $mark] = $this->setup1();
        $this->openPeriod('S1_EXAM', null, false);

        $this->save($this->superAdmin(), $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1]])->assertOk();
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->count());
    }

    public function test_an_audit_failure_rolls_the_save_back(): void
    {
        [$user, $sheet, $mark] = $this->setup1();
        $this->app->bind(MarksAuditor::class, fn () => new class implements MarksAuditor {
            public function record(AuditRecord $record): int
            {
                throw new AuditWriteFailedException;
            }

            public function recordMany(array $records): array
            {
                throw new AuditWriteFailedException;
            }
        });

        $this->save($user, $sheet, [['mark_id' => $mark->id, 'value' => 10, 'expected_version' => 1]])->assertStatus(500);
        $fresh = Mark::withoutGlobalScopes()->find($mark->id);
        $this->assertSame('EMPTY', $fresh->entry_status);
        $this->assertSame(1, (int) $fresh->version);
    }

    public function test_more_than_two_hundred_cells_in_one_request_is_rejected(): void
    {
        [$user, $sheet, $mark] = $this->setup1();
        $cells = array_fill(0, 201, ['mark_id' => $mark->id, 'value' => 1, 'expected_version' => 1]);

        $this->save($user, $sheet, $cells)->assertStatus(422)->assertJson(['code' => 'validation']);
    }
}
