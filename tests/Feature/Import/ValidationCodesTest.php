<?php

namespace Tests\Feature\Import;

use App\Models\Student;
use App\Services\Academic\RuleSetResolver;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsImportFixtures;

/**
 * T028: every code of contracts/validation-codes.md is detected on a fixture built for it, the Arabic message names the row,
 * column, value and reason (FR-008), and the clean rows of the same file raise nothing (SC-002: no false positives).
 */
class ValidationCodesTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsImportFixtures;

    private Student $s1;

    private Student $s2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareImport();
        $this->clearStudents();
        $this->importBranchCode('201', $this->branchA);
        $this->importBranchCode('202', $this->branchB);
        $this->importBranchCode('203', $this->branchB, false);
        $this->importSubjectCodes();
        foreach (['2018-2019', '2019-2020', '2020-2021', '2026-2027'] as $y) {
            $this->importYear($y);
        }
        $this->s1 = $this->person('219800000001', '300000001');
        $this->s2 = $this->person('219800000002', '300000002');
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function person(string $national, string $legacy, array $over = []): Student
    {
        $s = $this->enrollStudent($this->branchA, ['national_id' => $national] + $over);
        DB::table('legacy_study_numbers')->insert(['student_id' => $s->id, 'number' => $legacy, 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);

        return $s;
    }

    private function liveEnrollment(Student $s, string $yearCode, int $level = 1, string $type = 'REGULAR'): int
    {
        return (int) DB::table('student_enrollments')->insertGetId([
            'student_id' => $s->id, 'academic_year_id' => $this->yearId($yearCode), 'study_year_id' => $this->level($level)->id, 'branch_id' => $this->branchA->id,
            'enrollment_type' => $type, 'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<int, array<int, string>> file row no => codes raised on it */
    private function codesByRow(int $batchId): array
    {
        $out = [];
        foreach (DB::table('import_issues as i')->join('import_rows as r', 'r.id', '=', 'i.import_row_id')->where('i.import_batch_id', $batchId)->orderBy('i.id')->get(['r.file_row_no', 'i.code']) as $r) {
            $out[(int) $r->file_row_no][] = $r->code;
        }

        return $out;
    }

    private function student(array $over): array
    {
        return $over + ['first_name' => 'خالد', 'father_name' => 'سالم', 'family_name' => 'الورفلي', 'gender_code' => '1', 'birth_date' => '1999-01-15'];
    }

    public function test_every_student_file_code_is_detected_and_clean_rows_raise_nothing(): void
    {
        $other = $this->person('219800000003', '300000003', ['first_name' => 'محمد', 'father_name' => 'سالم', 'grandfather_name' => 'عمر', 'family_name' => 'الفيتوري', 'birth_date' => '1990-05-05']);
        $rows = [
            2 => $this->student(['identity_national_id' => '219811110001', 'legacy_study_number' => '307470001']),                    // clean
            3 => $this->student(['identity_national_id' => '219811110002', 'legacy_study_number' => '012345678', 'full_name_ar' => 'x']), // clean, leading zero kept
            4 => $this->student(['identity_national_id' => '219811110001']),                                                          // E_DUP_IN_FILE (of row 2)
            5 => $this->student(['identity_national_id' => '12345']),                                                                 // E_NATIONAL_ID_FORMAT
            6 => $this->student(['identity_national_id' => ['n' => '2.19811110006E+11']]),                                            // E_SCI_NOTATION
            7 => $this->student(['identity_national_id' => '219811110007', 'birth_date' => 'not-a-date']),                            // E_TYPE
            8 => $this->student(['identity_national_id' => '219811110008', 'legacy_study_number' => '12345']),                        // W_LEGACY_FORMAT
            9 => $this->student(['identity_national_id' => '219800000001', 'legacy_study_number' => '300000002']),                    // E_IDENTITY_CONFLICT
            10 => $this->student(['identity_national_id' => '219811110010', 'first_name' => 'محمد', 'father_name' => 'سالم', 'grandfather_name' => 'عمر', 'family_name' => 'الفيتوري', 'birth_date' => '1990-05-05']), // W_NAME_DATE_MATCH
            11 => $this->student(['identity_national_id' => '219811110011', 'gender_code' => '9']),                                    // E_CODE_UNKNOWN (gender)
            12 => $this->student(['identity_national_id' => '٢١٩٨٠٠٠٠٠٠٠٢']),                                                         // clean: Arabic-Indic digits of student 2 -> exact match
            13 => $this->student(['legacy_study_number' => '', 'identity_national_id' => '']),                                         // E_TYPE: no identity at all
        ];
        $id = $this->uploadRows('students', array_values($rows))->assertStatus(201)->json('data.id');
        $this->validateBatch($id);

        $by = $this->codesByRow($id);
        $this->assertSame([], $by[2] ?? [], 'clean row 2');
        $this->assertSame([], $by[3] ?? [], 'clean row 3');
        $this->assertSame(['E_DUP_IN_FILE'], $by[4]);
        $this->assertSame(['E_NATIONAL_ID_FORMAT'], $by[5]);
        $this->assertSame(['E_SCI_NOTATION'], $by[6]);
        $this->assertSame(['E_TYPE'], $by[7]);
        $this->assertSame(['W_LEGACY_FORMAT'], $by[8]);
        $this->assertSame(['E_IDENTITY_CONFLICT'], $by[9]);
        $this->assertSame(['W_NAME_DATE_MATCH'], $by[10]);
        $this->assertSame(['E_CODE_UNKNOWN'], $by[11]);
        $this->assertSame([], $by[12] ?? [], 'Arabic-Indic digits normalise to the live student');
        $this->assertSame(['E_TYPE'], $by[13]);

        $row = fn (int $no) => DB::table('import_rows')->where('import_batch_id', $id)->where('file_row_no', $no)->first();
        $this->assertSame('valid', $row(2)->status);
        $this->assertSame('invalid', $row(4)->status);
        $this->assertSame('valid', $row(8)->status, 'a warning does not invalidate the row');
        $this->assertStringContainsString('"012345678"', $row(3)->raw_json, 'leading zeros stay text');
        $this->assertSame(['exact', $this->s2->id], [$row(12)->match_status, (int) $row(12)->matched_student_id]);
        $this->assertSame(['needs_review', $other->id], [$row(10)->match_status, (int) $row(10)->matched_student_id]);
        $this->assertSame('conflict', $row(9)->match_status);
    }

    public function test_messages_name_the_row_column_value_and_reason(): void
    {
        $id = $this->uploadRows('students', [$this->student(['identity_national_id' => '12345'])])->json('data.id');
        $this->validateBatch($id);
        $issue = DB::table('import_issues')->where('import_batch_id', $id)->where('code', 'E_NATIONAL_ID_FORMAT')->first();
        $this->assertSame('blocker', $issue->severity);
        $this->assertSame('identity_national_id', $issue->column_name);
        $this->assertStringContainsString('الصف 2', $issue->message_ar);
        $this->assertStringContainsString('identity_national_id', $issue->message_ar);
        $this->assertStringContainsString('12345', $issue->message_ar);
        $this->assertStringContainsString('12', $issue->message_ar, 'the reason names the expected length');
    }

    /** A person (or an enrollment) that exists only in ANOTHER batch counts while that batch may still be executed, and stops counting once it is rejected. */
    public function test_people_and_enrollments_staged_in_another_batch(): void
    {
        $key = '219800000077';
        $codes = function (string $type, array $row): array {
            $id = $this->uploadRows($type, [$row])->assertStatus(201)->json('data.id');
            $this->validateBatch($id);

            return [$id, $this->codesByRow($id)[2] ?? []];
        };
        $enrollment = ['student_key' => $key, 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1', 'annual_status' => 'ENROLLED'];
        $mark = ['student_key' => $key, 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => '9999', 'term' => 'S1', 'round' => '1', 'coursework_mark' => '1', 'exam_mark' => '1', 'absence_flag' => '0'];

        $this->assertContains('E_ENROLLMENT_MISSING', $codes('enrollments', ['academic_year' => '2019-2020'] + $enrollment)[1]);
        [$students] = $codes('students', $this->student(['identity_national_id' => $key]));
        [$enrollments, $found] = $codes('enrollments', $enrollment);
        $this->assertNotContains('E_ENROLLMENT_MISSING', $found);
        $this->assertNotContains('E_ENROLLMENT_MISSING', $codes('marks', $mark)[1]);

        DB::table('import_batches')->where('id', $enrollments)->update(['status' => 'rejected']);
        $this->assertContains('E_ENROLLMENT_MISSING', $codes('marks', ['exam_mark' => '2'] + $mark)[1]);
        DB::table('import_batches')->where('id', $students)->update(['status' => 'rejected']);
        $this->assertContains('E_ENROLLMENT_MISSING', $codes('enrollments', ['study_level' => '2'] + $enrollment)[1]);
    }

    public function test_enrollment_file_codes(): void
    {
        foreach (['219800000009' => '300000009', '219800000010' => '300000010'] as $national => $legacy) {
            $p = $this->person($national, $legacy);
            DB::table('students')->where('id', $p->id)->update(['academic_number' => null]);
        }
        $this->liveEnrollment($this->s2, '2018-2019');
        DB::table('import_code_maps')->where('map_type', 'year')->where('external_code', '2017')->update(['is_active' => false]); // 2017-2018 has no usable code line

        $e = fn (array $o) => $o + ['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1', 'annual_status' => 'ENROLLED']; // K-8: a blank status now raises W_STATUS_BLANK (KDecisionsTest)
        $rows = [
            2 => $e([]),                                                          // clean
            3 => $e(['student_key' => '555555555555']),                           // E_ENROLLMENT_MISSING (no such student)
            4 => $e(['student_key' => '219800000010', 'academic_year' => '2031-2032']), // E_FUTURE_YEAR
            5 => $e(['student_key' => '219800000010', 'branch_code' => '299']),   // E_CODE_UNKNOWN branch
            6 => $e(['student_key' => '219800000010', 'branch_code' => '203']),   // E_CODE_UNKNOWN (deactivated)
            7 => $e([]),                                                          // E_DUP_IN_FILE (row 2)
            8 => $e(['student_key' => '219800000002']),                           // E_DUP_LIVE
            9 => $e(['student_key' => '219800000010', 'study_level' => '7']),     // E_YEAR_ORDER (level)
            10 => $e(['student_key' => '219800000010', 'academic_year' => '2018/2020']), // E_TYPE
            11 => $e(['student_key' => '219800000010', 'academic_year' => '2017-2018']), // E_CODE_UNKNOWN (year without a code line)
            12 => $e(['academic_year' => '2019-2020', 'study_level' => '2']),     // clean
            13 => $e(['academic_year' => '2020-2021', 'study_level' => '1']),     // E_YEAR_ORDER (completeness: level goes down)
            14 => $e(['student_key' => '219800000009', 'academic_year' => '2018-2019']), // W_NO_ACADEMIC_NUMBER (nothing in 2026-2027, no number yet)
            15 => $e(['student_key' => '300000010', 'academic_year' => '2026-2027']),    // clean: legacy key, current-year enrollment
            16 => $e(['student_key' => '219800000001', 'academic_year' => '2018-2019', 'enrollment_type_code' => '5']), // E_CODE_UNKNOWN type (also a dup of row 2 by key)
            17 => $e(['student_key' => '219800000010', 'annual_status' => 'WEIRD']),   // E_TYPE (status)
        ];
        $id = $this->uploadRows('enrollments', array_values($rows))->assertStatus(201)->json('data.id');
        $this->validateBatch($id);
        $by = $this->codesByRow($id);

        $this->assertSame([], $by[2] ?? []);
        $this->assertSame(['E_ENROLLMENT_MISSING'], $by[3]);
        $this->assertSame(['E_FUTURE_YEAR'], $by[4]);
        $this->assertSame(['E_CODE_UNKNOWN'], $by[5]);
        $this->assertSame(['E_CODE_UNKNOWN'], $by[6]);
        $this->assertSame(['E_DUP_IN_FILE'], $by[7]);
        $this->assertSame(['E_DUP_LIVE'], $by[8]);
        $this->assertSame(['E_YEAR_ORDER'], $by[9]);
        $this->assertSame(['E_TYPE'], $by[10]);
        $this->assertSame(['E_CODE_UNKNOWN'], $by[11]);
        $this->assertSame([], $by[12] ?? []);
        $this->assertSame(['E_YEAR_ORDER'], $by[13]);
        $this->assertSame(['W_NO_ACADEMIC_NUMBER'], $by[14]);
        $this->assertSame([], $by[15] ?? []);
        $this->assertContains('E_CODE_UNKNOWN', $by[16]);
        $this->assertSame(['E_TYPE'], $by[17]);
        $this->assertStringContainsString('معهد', DB::table('import_issues')->where('import_batch_id', $id)->where('column_name', 'branch_code')->value('message_ar'), 'the kind of code is named in Arabic');
    }

    public function test_mark_file_codes_and_the_year_rules(): void
    {
        $y2018 = $this->importYearId('2018-2019');
        $this->actingAs($this->superAdmin());
        $this->publishRulesFor($y2018);
        $snap = app(RuleSetResolver::class)->effectiveFor($y2018);
        $rules = $snap->subjectRules(1, 'REGULAR');
        $this->assertGreaterThan(3, count($rules));
        $big = array_values(array_filter($rules, fn ($r) => $r->maxExam >= 1000 && $r->maxCoursework >= 1000));
        $this->assertGreaterThan(1, count($big));
        $subjA = $big[0];
        $subjB = $big[1];
        $codeA = (string) $subjA->officialCode;
        $codeB = (string) $subjB->officialCode;
        $maxExam = intdiv($subjA->maxExam, 100);
        $maxCw = intdiv($subjA->maxCoursework, 100);

        $enrollment18 = $this->liveEnrollment($this->s1, '2018-2019');
        $this->liveEnrollment($this->s1, '2019-2020');
        // a live mark that the file must not duplicate
        $sheet = DB::table('mark_sheets')->insertGetId(['branch_id' => $this->branchA->id, 'academic_year_id' => $y2018, 'study_level_id' => $this->level(1)->id, 'subject_id' => $subjB->subjectId,
            'period_key' => 'S1_EXAM', 'round' => 'FIRST', 'component' => 'EXAM', 'status' => 'branch_approved', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('marks')->insert(['mark_sheet_id' => $sheet, 'enrollment_id' => $enrollment18, 'branch_id' => $this->branchA->id, 'raw_value' => 50, 'entry_status' => 'ENTERED', 'created_at' => now(), 'updated_at' => now()]);

        $m = fn (array $o) => $o + ['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => $codeA, 'term' => 'S1', 'round' => '1',
            'coursework_mark' => '1', 'exam_mark' => '1', 'absence_flag' => '0'];
        $rows = [
            2 => $m(['coursework_mark' => (string) $maxCw, 'exam_mark' => (string) $maxExam]), // clean: exactly the maximum is allowed
            3 => $m(['term' => 'S2', 'exam_mark' => (string) ($maxExam + 5)]),  // E_MARK_GT_MAX
            4 => $m(['subject_code' => '', 'subject_name_historical' => 'مقرر قديم محذوف']),  // E_SUBJECT_UNMAPPED
            5 => $m(['subject_code' => '9999']),                               // E_CODE_UNKNOWN subject
            6 => $m(['coursework_mark' => (string) $maxCw, 'exam_mark' => (string) $maxExam]), // E_DUP_IN_FILE
            7 => $m(['student_key' => '219800000002']),                        // E_ENROLLMENT_MISSING (no 2018 enrollment)
            8 => $m(['subject_code' => $codeB, 'term' => 'S2', 'coursework_mark' => 'abc']), // E_TYPE
            9 => $m(['academic_year' => '2019-2020', 'subject_code' => $codeB]), // W_NO_RULESET (year has no pack), nothing else
            10 => $m(['academic_year' => '2019-2020', 'subject_code' => $codeA, 'exam_mark' => '999']), // no second W_NO_RULESET; 999 is not judged without a pack
            11 => $m(['subject_code' => $codeB, 'term' => 'S1']),               // E_DUP_LIVE (S1_EXAM mark exists for subject B)
        ];
        $id = $this->uploadRows('marks', array_values($rows))->assertStatus(201)->json('data.id');
        $this->validateBatch($id);
        $by = $this->codesByRow($id);

        $this->assertSame([], array_diff($by[2] ?? [], ['W_MISSING_SUBJECTS']), 'row 2 raises nothing but the group completeness notice');
        $this->assertSame(['E_MARK_GT_MAX'], array_values(array_diff($by[3], ['W_MISSING_SUBJECTS'])));
        $this->assertSame(['E_SUBJECT_UNMAPPED'], $by[4]);
        $this->assertSame(['E_CODE_UNKNOWN'], $by[5]);
        $this->assertSame(['E_DUP_IN_FILE'], $by[6]);
        $this->assertSame(['E_ENROLLMENT_MISSING'], $by[7]);
        $this->assertSame(['E_TYPE'], $by[8]);
        $this->assertSame(['W_NO_RULESET'], $by[9]);
        $this->assertSame([], $by[10] ?? []);
        $this->assertSame(['E_DUP_LIVE'], $by[11]);

        $codes = $this->issueCodes($id);
        $this->assertSame(1, $codes['W_NO_RULESET'], 'one notice per year, not per row');
        $this->assertSame(1, $codes['W_MISSING_SUBJECTS'], 'one notice for the person/year/level group');

        $gt = DB::table('import_issues')->where('import_batch_id', $id)->where('code', 'E_MARK_GT_MAX')->first();
        $this->assertStringContainsString((string) ($maxExam + 5), $gt->message_ar);
        $this->assertStringContainsString((string) $maxExam, $gt->message_ar);
        $this->assertStringContainsString("رقم {$snap->versionNo}", $gt->message_ar, 'the message names the rule version');
        $missing = DB::table('import_issues')->where('import_batch_id', $id)->where('code', 'W_MISSING_SUBJECTS')->value('message_ar');
        $expected = [];
        foreach (['REGULAR', 'INTISAB'] as $t) {
            foreach ($snap->subjectRules(1, $t) as $rule) {
                $expected[$rule->subjectId] = true;
            }
        }
        $this->assertStringContainsString('من ' . count($expected), $missing, 'the expected subject count comes from the year pack, not from code');
    }

    public function test_a_mark_for_a_subject_outside_the_level_pack_raises_one_notice(): void
    {
        $y2018 = $this->importYearId('2018-2019');
        $this->actingAs($this->superAdmin());
        $this->publishRulesFor($y2018);
        $snap = app(RuleSetResolver::class)->effectiveFor($y2018);
        $own = array_column($snap->subjectRules(1, 'REGULAR'), 'officialCode', 'subjectId') + array_column($snap->subjectRules(1, 'INTISAB'), 'officialCode', 'subjectId');
        $foreign = array_values(array_diff_key(array_column($snap->subjectRules(2, 'REGULAR'), 'officialCode', 'subjectId'), $own));
        $this->assertNotEmpty($foreign, 'level 2 has a subject that level 1 does not');
        $this->liveEnrollment($this->s1, '2018-2019');

        $m = fn (string $code) => ['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => $code, 'term' => 'S1', 'round' => '1',
            'coursework_mark' => '1', 'exam_mark' => '1', 'absence_flag' => '0'];
        $id = $this->uploadRows('marks', [$m((string) reset($own)), $m((string) $foreign[0])])->assertStatus(201)->json('data.id');
        $this->validateBatch($id);

        $this->assertSame(1, $this->issueCodes($id)['W_EXTRA_SUBJECTS'] ?? 0, 'FR-007: one notice for the person/year/level group');
        $this->assertStringContainsString((string) $foreign[0], DB::table('import_issues')->where('import_batch_id', $id)->where('code', 'W_EXTRA_SUBJECTS')->value('message_ar'));
    }

    public function test_a_mark_above_the_maximum_is_not_judged_when_the_year_has_no_published_pack(): void
    {
        $this->liveEnrollment($this->s1, '2019-2020');
        $id = $this->uploadRows('marks', [['student_key' => '219800000001', 'academic_year' => '2019-2020', 'study_level' => '1', 'subject_code' => '1101', 'term' => 'S1', 'round' => '1', 'coursework_mark' => '85', 'exam_mark' => '85', 'absence_flag' => '0']])->json('data.id');
        $this->validateBatch($id);
        $this->assertSame(['W_NO_RULESET' => 1], $this->issueCodes($id));
    }

    public function test_a_historical_name_mapped_for_its_year_validates_and_the_unmapped_one_does_not(): void
    {
        $this->liveEnrollment($this->s1, '2018-2019');
        $subject = \App\Models\Subject::query()->where('kind', 'CURRENT')->firstOrFail();
        \App\Models\Import\ImportCodeMap::create(['map_type' => 'subject', 'historical_name' => 'التفسير القديم', 'academic_year_id' => null, 'target_type' => 'subject', 'target_id' => $subject->id, 'is_active' => true]);
        $base = ['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'term' => 'S1', 'round' => '1', 'coursework_mark' => '10', 'exam_mark' => '10', 'absence_flag' => '0'];
        $id = $this->uploadRows('marks', [$base + ['subject_name_historical' => 'التفسير القديم'], $base + ['subject_name_historical' => 'اسم آخر', 'term' => 'S2']])->json('data.id');
        $this->validateBatch($id);
        $by = $this->codesByRow($id);
        $this->assertSame([], array_diff($by[2] ?? [], ['W_NO_RULESET']));
        $this->assertContains('E_SUBJECT_UNMAPPED', $by[3]);
    }

    private function importYearId(string $code): int
    {
        return (int) $this->importYear($code)->id;
    }
}
