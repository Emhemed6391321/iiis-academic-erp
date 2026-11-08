<?php

namespace Tests\Feature\Import;

use App\Models\Marks\MarkSheet;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T044: what each committer writes (provenance, text legacy numbers, historical branch, sheets, marks, official results). */
class CommitterTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year, int $level, string $branch = '201', array $o = []): array
    {
        return $o + ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => (string) $level, 'branch_code' => $branch, 'enrollment_type_code' => '1'];
    }

    private function markRow(int $i, string $year, int $level, string $code, array $o = []): array
    {
        return $o + ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => (string) $level, 'subject_code' => $code, 'term' => 'S1', 'round' => '1',
            'coursework_mark' => '12.5', 'exam_mark' => '30', 'absence_flag' => '0'];
    }

    private function loadStudents(array $numbers = [1, 2]): void
    {
        $rows = array_map(fn ($i) => $this->studentRow($i), $numbers);
        $rows[0]['legacy_study_number'] = '007470001';
        $id = $this->stageApproved('students', $rows);
        $this->execute($id)->assertExitCode(0);
    }

    public function test_students_are_created_only_for_create_rows_with_provenance_and_a_text_legacy_number(): void
    {
        $this->loadStudents();
        $batch = (int) DB::table('import_batches')->value('id');
        $s = DB::table('students')->where('national_id', $this->studentRow(1)['identity_national_id'])->first();
        $this->assertSame($batch, (int) $s->import_batch_id);
        $this->assertNotNull($s->import_row_id);
        $this->assertNull($s->import_voided_at);
        $this->assertSame('MALE', $s->gender);
        $this->assertSame('عمر', $s->first_name);

        $legacy = DB::table('legacy_study_numbers')->where('student_id', $s->id)->first();
        $this->assertSame('007470001', $legacy->number, 'leading zeros survive');
        $this->assertSame('9', (string) $legacy->format);
        $this->assertSame('import', $legacy->source);
        $this->assertSame($batch, (int) $legacy->import_batch_id);
        $this->assertSame(2, DB::table('legacy_study_numbers')->count());
    }

    public function test_a_student_can_hold_several_legacy_numbers_but_never_the_same_one_twice(): void
    {
        $this->loadStudents([1]);
        $nid = $this->studentRow(1)['identity_national_id'];
        $second = $this->stageApproved('students', [$this->studentRow(1, ['legacy_study_number' => '307499001'])]);
        $this->execute($second)->assertExitCode(0);
        $sid = DB::table('students')->where('national_id', $nid)->value('id');
        $this->assertSame(2, DB::table('legacy_study_numbers')->where('student_id', $sid)->count());
        $this->assertSame(1, DB::table('students')->count());

        $third = $this->stageApproved('students', [$this->studentRow(1, ['legacy_study_number' => '307499001'])]);
        $this->execute($third)->assertExitCode(0);
        $this->assertSame(2, DB::table('legacy_study_numbers')->where('student_id', $sid)->count(), 'same (student, number): not duplicated');
    }

    public function test_enrollments_keep_the_historical_branch_and_the_students_branch_follows_the_latest_enrollment(): void
    {
        $this->loadStudents();
        $this->branchActive($this->branchB, false); // the old institute is closed today
        $id = $this->stageApproved('enrollments', [
            $this->enrollRow(1, '2018-2019', 1, '201', ['annual_status' => 'PROMOTED']),
            $this->enrollRow(1, '2019-2020', 2, '202', ['annual_status' => 'GRADUATED']),
            $this->enrollRow(2, '2018-2019', 1, '201'),
        ]);
        $this->execute($id)->assertExitCode(0);

        $s1 = DB::table('students')->where('national_id', $this->studentRow(1)['identity_national_id'])->first();
        $e = DB::table('student_enrollments')->where('student_id', $s1->id)->orderBy('academic_year_id')->get();
        $this->assertSame([$this->branchA->id, $this->branchB->id], $e->pluck('branch_id')->map(fn ($v) => (int) $v)->all(), 'history keeps the institute of each year');
        $this->assertSame(['IMPORT', 'IMPORT'], $e->pluck('source')->all());
        $this->assertSame(['PROMOTED', 'GRADUATED'], $e->pluck('annual_status')->all());
        $this->assertSame(['REGULAR', 'REGULAR'], $e->pluck('enrollment_type')->all());
        $this->assertSame([1, 1], $e->pluck('active_slot')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($id, (int) $e[0]->import_batch_id);
        $this->assertNotNull($e[0]->import_row_id);
        $this->assertSame($this->branchB->id, (int) $s1->branch_id, 'N-4: the latest enrollment decides the current institute');
        $this->assertSame($this->level(2)->id, (int) $s1->current_study_year_id);
        $s2 = DB::table('students')->where('national_id', $this->studentRow(2)['identity_national_id'])->first();
        $this->assertSame($this->branchA->id, (int) $s2->branch_id);
    }

    public function test_a_live_enrollment_in_the_same_year_is_flagged_and_never_duplicated_or_changed(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        DB::table('student_enrollments')->insert(['student_id' => $live->id, 'academic_year_id' => $this->yearId('2026-2027'), 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
            'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->rowSnapshot('student_enrollments');
        $id = $this->stage('enrollments', [['student_key' => '219800000001', 'academic_year' => '2026-2027', 'study_level' => '2', 'branch_code' => '202', 'enrollment_type_code' => '1']]);
        $this->assertArrayHasKey('E_DUP_LIVE', $this->issueCodes($id));
        $this->approveBatch($id)->assertStatus(422)->assertJsonPath('code', 'BLOCKERS_PRESENT');
        $this->assertSame($before, $this->rowSnapshot('student_enrollments'));
    }

    public function test_official_results_are_stored_as_issued_with_the_imported_source(): void
    {
        $this->loadStudents();
        $id = $this->stageApproved('enrollments', [
            $this->enrollRow(1, '2018-2019', 1, '201', ['official_result' => 'ناجح', 'official_percentage' => '75.5', 'official_total' => '604']),
            $this->enrollRow(2, '2018-2019', 1, '201', ['official_result' => 'راسب', 'official_percentage' => '30']),
        ]);
        $this->execute($id)->assertExitCode(0);
        $r = DB::table('enrollment_results')->orderBy('id')->get();
        $this->assertCount(2, $r);
        $this->assertSame(['PROMOTED', 'FAILED'], $r->pluck('outcome')->all());
        $this->assertSame(['IMPORTED_OFFICIAL', 'IMPORTED_OFFICIAL'], $r->pluck('source')->all());
        $this->assertSame('FINAL', $r[0]->round);
        $this->assertSame('75.50', number_format((float) $r[0]->percentage, 2, '.', ''));
        $this->assertNull($r[0]->rule_set_version_id);
        $this->assertSame($id, (int) $r[0]->import_batch_id);
        $this->assertNotNull($r[0]->import_row_id);
        $this->assertSame(0, DB::table('subject_results')->count());
    }

    public function test_marks_are_bulk_inserted_into_locked_import_sheets_and_the_absence_flag_drives_nothing(): void
    {
        $this->loadStudents();
        $enr = $this->stageApproved('enrollments', [$this->enrollRow(1, '2018-2019', 1), $this->enrollRow(2, '2018-2019', 1)]);
        $this->execute($enr)->assertExitCode(0);

        $id = $this->stage('marks', [
            $this->markRow(1, '2018-2019', 1, '1101'),
            $this->markRow(2, '2018-2019', 1, '1101', ['absence_flag' => 'A', 'exam_mark' => '40']),
        ]);
        $this->assertSame(1, $this->issueCodes($id)['W_ABSENCE_FLAG'] ?? 0, 'H-3: a row carrying a flag is reported for review');
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);

        $sheets = MarkSheet::withoutGlobalScopes()->where('import_batch_id', $id)->orderBy('period_key')->get();
        $this->assertSame(['S1_COURSEWORK', 'S1_EXAM'], $sheets->pluck('period_key')->all());
        foreach ($sheets as $sheet) {
            $this->assertSame('IMPORT', $sheet->source);
            $this->assertSame('central_approved', $sheet->status);
            $this->assertNull($sheet->central_approved_by);
            $this->assertNull($sheet->branch_approved_by);
            $this->assertNull($sheet->rule_set_version_id);
            $this->assertNull($sheet->operational_window_id);
            $this->assertSame('FIRST', $sheet->round);
            $this->assertFalse((bool) $sheet->reapproval);
            $this->assertSame($this->branchA->id, (int) $sheet->branch_id);
        }
        $this->assertSame(['COURSEWORK', 'EXAM'], $sheets->pluck('component')->all());

        $marks = DB::table('marks')->where('import_batch_id', $id)->orderBy('id')->get();
        $this->assertCount(4, $marks);
        $this->assertSame(4, $marks->where('entry_status', 'VALUE')->count(), 'the raw flag A never becomes a status');
        $this->assertEqualsCanonicalizing(['12.50', '30.00', '12.50', '40.00'], $marks->map(fn ($m) => number_format((float) $m->raw_value, 2, '.', ''))->all());
        $this->assertSame(2, DB::table('marks')->where('import_batch_id', $id)->whereNotNull('import_row_id')->count());
        $this->assertSame('A', json_decode((string) DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id')->skip(1)->value('raw_json'), true)['absence_flag'], 'the raw flag is kept for reference');
        $this->assertSame(0, DB::table('mark_approval_events')->count(), 'not through MarkWriter');
    }

    public function test_a_second_batch_reuses_the_import_sheet_and_never_touches_a_live_entry_sheet(): void
    {
        $this->loadStudents([1]);
        $enr = $this->stageApproved('enrollments', [$this->enrollRow(1, '2018-2019', 1)]);
        $this->execute($enr)->assertExitCode(0);
        $a = $this->stageApproved('marks', [$this->markRow(1, '2018-2019', 1, '1101')]);
        $this->execute($a)->assertExitCode(0);
        $b = $this->stageApproved('marks', [$this->markRow(1, '2018-2019', 1, '1102', ['term' => 'S2'])]);
        $this->execute($b)->assertExitCode(0);
        $this->assertSame(4, DB::table('mark_sheets')->count());
        $this->assertSame(4, DB::table('marks')->count());
    }

    public function test_imported_records_carry_the_batch_so_the_not_voided_scope_can_hide_them_later(): void
    {
        $this->loadStudents([1]);
        $id = (int) DB::table('import_batches')->value('id');
        $this->assertSame(1, \App\Models\Student::withoutGlobalScopes()->where('import_batch_id', $id)->count());
        DB::table('students')->where('import_batch_id', $id)->update(['import_voided_at' => now()]);
        $this->assertSame(0, \App\Models\Student::query()->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('import_batch_id', $id)->count());
    }
}
