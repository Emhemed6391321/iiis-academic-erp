<?php

namespace Tests\Feature\Import;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Events\QueryExecuted;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsImportFixtures;
use Tests\Support\Fingerprint;

/**
 * T027 / SC-001: upload + parse + validate write ONLY the import_* staging tables (and the audit chain). The row counts and key
 * hashes of every live table are identical before and after, and no write statement ever names a live table.
 */
class StagingIsolationTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsImportFixtures;

    private const LIVE = ['students', 'student_enrollments', 'marks', 'mark_sheets', 'enrollment_results', 'subject_results', 'legacy_study_numbers'];

    private const ALLOWED_WRITES = ['import_batches', 'import_rows', 'import_issues', 'import_row_keys', 'import_runtime_locks', 'system_audit_trails', 'serial_counters', 'audit_chain_state'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareImport();
        $this->clearStudents();
        $this->importBranchCode('201', $this->branchA);
        $this->importSubjectCodes();
        $this->importYear('2018-2019');
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    public function test_upload_parse_and_validate_leave_every_live_table_untouched_and_write_only_staging_tables(): void
    {
        $live = $this->enrollStudent($this->branchA, ['national_id' => '219800000001']);
        DB::table('legacy_study_numbers')->insert(['student_id' => $live->id, 'number' => '300000001', 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('student_enrollments')->insert(['student_id' => $live->id, 'academic_year_id' => $this->yearId('2018-2019'), 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
            'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->itUser();

        $before = Fingerprint::take(self::LIVE);
        $tables = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$tables) {
            if (preg_match('/^\s*(?:insert\s+(?:or\s+\w+\s+)?into|update|delete\s+from)\s+["`]?(\w+)["`]?/i', $q->sql, $m) === 1) {
                $tables[strtolower($m[1])] = ($tables[strtolower($m[1])] ?? 0) + 1;
            }
        });

        $student = fn (int $i, array $o = []) => $o + ['identity_national_id' => '2198111' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'legacy_study_number' => '3074' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'first_name' => 'علي', 'father_name' => 'محمد', 'family_name' => 'الشريف', 'gender_code' => '1', 'birth_date' => '1999-03-03'];
        $batches = [];
        $batches[] = $this->uploadRows('students', [$student(1), $student(2), $student(3, ['identity_national_id' => '219800000001']), $student(4, ['identity_national_id' => '12'])], null, $user)->assertStatus(201)->json('data.id');
        $batches[] = $this->uploadRows('enrollments', [['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1'], ['student_key' => '999', 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1']], null, $user)->assertStatus(201)->json('data.id');
        $batches[] = $this->uploadRows('marks', [['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => '1101', 'term' => 'S1', 'round' => '1', 'coursework_mark' => '10', 'exam_mark' => '20', 'absence_flag' => '0']], null, $user)->assertStatus(201)->json('data.id');
        foreach ($batches as $id) {
            $final = $this->validateBatch($id, $user);
            $this->assertContains($final['status'], ['validated', 'needs_review']);
        }

        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(self::LIVE)), 'no live table changed');
        $this->assertSame([], array_diff(array_keys($tables), self::ALLOWED_WRITES), 'only staging/audit tables were written: ' . json_encode($tables));
        foreach (self::LIVE as $table) {
            $this->assertArrayNotHasKey($table, $tables);
        }
        $this->assertGreaterThan(0, $tables['import_rows'] ?? 0);
        $this->assertGreaterThan(0, $tables['import_issues'] ?? 0);
        $this->assertSame(0, DB::table('legacy_study_numbers')->where('number', 'like', '3074%')->count());
    }

    public function test_the_same_file_uploaded_again_warns_about_the_duplicate(): void
    {
        $file = $this->templateFile('students', [['identity_national_id' => '219811110001', 'legacy_study_number' => '307470001', 'first_name' => 'علي', 'father_name' => 'محمد', 'family_name' => 'الشريف', 'gender_code' => '1']]);
        $copy = $this->importTmp . '/copy.xlsx';
        copy($file->getRealPath(), $copy);
        $user = $this->itUser();

        $first = $this->actingAs($user)->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => $file], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame([], $this->issueCodes($first->json('data.id')));
        $second = $this->actingAs($user)->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => new \Illuminate\Http\UploadedFile($copy, 'copy.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame(['W_DUP_FILE' => 1], $this->issueCodes($second->json('data.id')));
        $this->assertSame(1, $second->json('data.warning_count'));
        $this->assertStringContainsString($first->json('data.public_no'), DB::table('import_issues')->where('import_batch_id', $second->json('data.id'))->value('message_ar'));
    }

    public function test_a_rejected_earlier_file_does_not_make_a_new_upload_a_duplicate(): void
    {
        $headers = array_values(array_diff(\App\Services\Import\TemplateSpec::headers('students'), ['gender_code']));
        $row = ['identity_national_id' => '219811110001', 'legacy_study_number' => '307470001', 'first_name' => 'علي', 'father_name' => 'محمد', 'family_name' => 'الشريف'];
        $this->uploadRows('students', [$row], $headers)->assertStatus(422);
        $ok = $this->uploadRows('students', [$row + ['gender_code' => '1']])->assertStatus(201);
        $this->assertSame([], $this->issueCodes($ok->json('data.id')));
    }

    public function test_the_module_switch_closes_the_upload_too(): void
    {
        \App\Support\Modules\FeatureSwitch::set('historical_import', false);
        $this->uploadRows('students', [])->assertStatus(423);
        $this->assertSame(0, DB::table('import_batches')->count());
    }
}
