<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Import\LegacyStudyNumber;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\AdmissionRulesService;
use App\Services\Registration\ContinuingStudentImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ContinuingStudentImportTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->gm = User::factory()->create(['role_id' => $role->id, 'branch_id' => null]);
    }

    private function service(): ContinuingStudentImportService
    {
        return app(ContinuingStudentImportService::class);
    }

    private function xlsxUpload(bool $examples = true): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cont') . '.xlsx';
        file_put_contents($path, $this->service()->templateXlsx($examples));

        return new UploadedFile($path, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** CSV with the template headers and the given rows (field key => value; missing keys stay blank). */
    private function csvUpload(array $rows, ?array $columns = null): UploadedFile
    {
        $columns ??= array_keys(ContinuingStudentImportService::COLUMNS);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_map(fn ($k) => ContinuingStudentImportService::COLUMNS[$k]['label'], $columns), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($k) => $row[$k] ?? '', $columns), ',', '"', '');
        }
        rewind($handle);
        $path = tempnam(sys_get_temp_dir(), 'cont') . '.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . stream_get_contents($handle));

        return new UploadedFile($path, 'students.csv', 'text/csv', null, true);
    }

    /** A valid second-year row on seeded data. */
    private function validRow(array $override = []): array
    {
        $examples = $this->service()->exampleRows();

        return array_merge($examples[0], $override);
    }

    public function test_only_the_general_manager_can_use_the_screen(): void
    {
        $role = Role::firstOrCreate(['name' => 'branch_manager'], ['display_name' => 'مدير فرع', 'scope_type' => 'BRANCH_SCOPE']);
        $manager = User::factory()->create(['role_id' => $role->id, 'branch_id' => Branch::query()->value('id')]);
        $this->actingAs($manager);
        $before = Student::withoutGlobalScopes()->count();

        $this->get('/api/v1/continuing-students/template')->assertStatus(403);
        $this->post('/api/v1/continuing-students/check', ['file' => $this->xlsxUpload()], ['Accept' => 'application/json'])->assertStatus(403);
        $this->post('/api/v1/continuing-students/import', ['file' => $this->xlsxUpload()], ['Accept' => 'application/json'])->assertStatus(403);
        $this->assertSame($before, Student::withoutGlobalScopes()->count());
    }

    public function test_template_has_the_system_column_names_and_the_example_has_two_students(): void
    {
        $this->actingAs($this->gm);

        $response = $this->get('/api/v1/continuing-students/template?format=xlsx&examples=1');
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        file_put_contents($path, $response->getContent());
        $xlsx = \Shuchkin\SimpleXLSX::parse($path);
        $this->assertNotFalse($xlsx);
        $this->assertSame(['الطلاب', 'التعليمات', 'القوائم'], array_values($xlsx->sheetNames()));
        $rows = $xlsx->rows(0);
        $this->assertSame(array_column(ContinuingStudentImportService::COLUMNS, 'label'), $rows[0]);
        $this->assertCount(3, $rows);

        $empty = $this->get('/api/v1/continuing-students/template?format=csv');
        $empty->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $empty->getContent());
        $this->assertStringContainsString('الرقم الوطني', $empty->getContent());
        $this->assertSame(1, substr_count(trim($empty->getContent()), "\n") + 1);
    }

    public function test_check_writes_nothing_and_accepts_the_two_examples(): void
    {
        $this->actingAs($this->gm);
        $before = Student::withoutGlobalScopes()->count();

        $response = $this->post('/api/v1/continuing-students/check', ['file' => $this->xlsxUpload()], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('total', 2)->assertJsonPath('valid', 2)->assertJsonPath('invalid', 0);
        $this->assertSame($before, Student::withoutGlobalScopes()->count());
        $this->assertSame('0', ini_get('max_execution_time'), 'an unlimited run (CLI, tests) must not get a 300 s clock');
    }

    public function test_import_enrolls_the_students_with_number_yearly_row_and_old_number(): void
    {
        $this->actingAs($this->gm);
        $year = AcademicYear::where('is_current', true)->first();
        $before = Student::withoutGlobalScopes()->count();

        $response = $this->post('/api/v1/continuing-students/import', ['file' => $this->xlsxUpload()], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonCount(2, 'imported')->assertJsonCount(0, 'rejected');
        $examples = $this->service()->exampleRows();
        foreach ([[$examples[0], 2], [$examples[1], 3]] as [$example, $level]) {
            $student = Student::withoutGlobalScopes()->where('national_id', $example['national_id'])->firstOrFail();
            $this->assertSame('ENROLLED_ACTIVE', $student->academic_status);
            $this->assertNotEmpty($student->academic_number);
            $this->assertSame($level, (int) StudyYear::whereKey($student->current_study_year_id)->value('level_order'));
            $this->assertSame((int) $year->id, (int) $student->enrolled_academic_year_id);
            $this->assertSame((int) $this->gm->id, (int) $student->approved_by);

            $enrollment = StudentEnrollment::query()->where('student_id', $student->id)->where('academic_year_id', $year->id)->first();
            $this->assertNotNull($enrollment, 'the yearly enrollment row lets the marks screens list the student');
            $this->assertSame((int) $student->current_study_year_id, (int) $enrollment->study_year_id);
            $this->assertSame((int) $student->branch_id, (int) $enrollment->branch_id);
            $this->assertSame((int) $student->department_id, (int) $enrollment->department_id);
            $this->assertSame('REGULAR', $enrollment->enrollment_type);
        }

        $first = Student::withoutGlobalScopes()->where('national_id', $examples[0]['national_id'])->first();
        $this->assertSame('MALE', $first->gender);
        $this->assertSame('0250017', LegacyStudyNumber::query()->where('student_id', $first->id)->value('number'));

        // The same file again: both rows are refused, nothing is duplicated.
        $again = $this->post('/api/v1/continuing-students/import', ['file' => $this->xlsxUpload()], ['Accept' => 'application/json']);
        $again->assertStatus(422)->assertJsonCount(0, 'imported')->assertJsonCount(2, 'rejected');
        $this->assertStringContainsString('مسجل من قبل', $again->json('rejected.0.errors.0'));
        $this->assertSame($before + 2, Student::withoutGlobalScopes()->count());
    }

    public function test_each_bad_row_is_reported_and_the_good_rows_still_go_in(): void
    {
        $this->actingAs($this->gm);
        $ref = app(AdmissionRulesService::class)->referenceDate();
        $typo = $ref->copy()->subYears(2)->format('Y-m-d');

        $rows = [
            $this->validRow(['national_id' => '120090011111']),                                  // 2: good
            $this->validRow(['national_id' => '120090022222', 'study_year' => 'السنة الأولى']),    // 3: first year
            $this->validRow(['national_id' => '12345']),                                         // 4: bad national ID
            $this->validRow(['national_id' => '120090033333', 'gender' => 'أنثى']),              // 5: gender against the ID
            $this->validRow(['national_id' => '120090044444', 'branch' => 'فرع غير موجود']),     // 6: unknown branch
            $this->validRow(['national_id' => '120090055555', 'birth_date' => $typo]),           // 7: mistyped birth date
            $this->validRow(['national_id' => '120090011111']),                                  // 8: repeated in the file
            $this->validRow(['national_id' => '120090066666', 'mother_name' => '']),             // 9: mandatory field
            $this->validRow(['national_id' => '120090077777', 'study_type' => 'مسائي']),         // 10: unknown study type
            $this->validRow(['national_id' => '120090088888', 'birth_date' => '31/02/2009']),    // 11: impossible date
            $this->validRow(['national_id' => '٢٠٠٠٠٠٠٩٩٩٩٩', 'study_year' => '3', 'study_type' => 'انتساب', 'phone' => '912223333', 'birth_date' => '15/03/2000', 'gender' => '']), // 12: good (Arabic digits, level as a number, intisab girl)
        ];

        $response = $this->post('/api/v1/continuing-students/import', ['file' => $this->csvUpload($rows)], ['Accept' => 'application/json']);

        $response->assertOk();
        $this->assertEqualsCanonicalizing([2, 12], array_column($response->json('imported'), 'line'));
        $errors = collect($response->json('rejected'))->mapWithKeys(fn ($r) => [$r['line'] => implode(' ', $r['errors'])]);
        $this->assertStringContainsString('السنة الأولى', $errors[3]);
        $this->assertStringContainsString('12 رقماً', $errors[4]);
        $this->assertStringContainsString('لا يوافق الرقم الوطني', $errors[5]);
        $this->assertStringContainsString('غير موجود', $errors[6]);
        $this->assertStringContainsString('أقل من 10 سنوات', $errors[7]);
        $this->assertStringContainsString('مكرر في الملف', $errors[8]);
        $this->assertStringContainsString('اسم الأم', $errors[9]);
        $this->assertStringContainsString('صفة القيد', $errors[10]);
        $this->assertStringContainsString('تاريخ الميلاد', $errors[11]);

        $intisab = Student::withoutGlobalScopes()->where('national_id', '200000099999')->firstOrFail();
        $this->assertSame('INTISAB', $intisab->study_type);
        $this->assertSame('FEMALE', $intisab->gender);
        $this->assertSame('0912223333', $intisab->phone);
        $this->assertSame(3, (int) StudyYear::whereKey($intisab->current_study_year_id)->value('level_order'));
        $this->assertSame('INTISAB', StudentEnrollment::query()->where('student_id', $intisab->id)->value('enrollment_type'));
    }

    public function test_a_first_year_repeater_is_enrolled_and_closed_files_are_refused(): void
    {
        $this->actingAs($this->gm);
        $rows = [
            $this->validRow(['national_id' => '120090011111', 'study_year' => 'السنة الأولى', 'entry_status' => 'معيد', 'notes' => '']), // 2: good
            $this->validRow(['national_id' => '120090022222', 'study_year' => 'السنة الأولى', 'entry_status' => 'مستجد']),                 // 3: a new first-year student
            $this->validRow(['national_id' => '120090033333', 'entry_status' => '6']),                                                     // 4: closed file
            $this->validRow(['national_id' => '120090044444', 'entry_status' => 'خريج']),                                                  // 5: graduate
            $this->validRow(['national_id' => '120090055555', 'entry_status' => '٢']),                                                     // 6: good, second-year repeater
        ];

        $response = $this->post('/api/v1/continuing-students/import', ['file' => $this->csvUpload($rows)], ['Accept' => 'application/json']);

        $response->assertOk();
        $this->assertSame([2, 6], array_column($response->json('imported'), 'line'));
        $errors = collect($response->json('rejected'))->mapWithKeys(fn ($r) => [$r['line'] => implode(' ', $r['errors'])]);
        $this->assertStringContainsString('استمارة التسجيل', $errors[3]);
        $this->assertStringContainsString('«موقوف» لا تُستورد', $errors[4]);
        $this->assertStringContainsString('لا تُستورد', $errors[5]);

        $student = Student::withoutGlobalScopes()->where('national_id', '120090011111')->firstOrFail();
        $this->assertSame('معيد.', $student->notes);
        $this->assertSame(1, (int) StudyYear::whereKey($student->current_study_year_id)->value('level_order'));
        $this->assertSame((int) $student->current_study_year_id, (int) StudentEnrollment::query()->where('student_id', $student->id)->value('study_year_id'));
    }

    public function test_previous_students_are_exempt_from_the_age_rule(): void
    {
        $this->actingAs($this->gm);
        $ref = app(AdmissionRulesService::class)->referenceDate();
        $old = $ref->copy()->subYears(30)->format('Y-m-d');
        $young = $ref->copy()->subYears(13)->format('Y-m-d');
        $rows = [
            $this->validRow(['national_id' => '120090011111', 'birth_date' => $old, 'study_year' => 'السنة الأولى', 'entry_status' => 'معيد']),
            $this->validRow(['national_id' => '120090022222', 'birth_date' => $old]),
            $this->validRow(['national_id' => '120090033333', 'birth_date' => $young, 'study_year' => 'السنة الثالثة']),
        ];

        $this->post('/api/v1/continuing-students/import', ['file' => $this->csvUpload($rows)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonCount(3, 'imported');
    }

    public function test_correcting_the_birth_date_of_a_previous_student_skips_the_age_rule(): void
    {
        $this->actingAs($this->gm);
        $this->post('/api/v1/continuing-students/import', ['file' => $this->csvUpload([$this->validRow(['legacy_number' => ''])])], ['Accept' => 'application/json'])->assertOk();
        $student = Student::withoutGlobalScopes()->where('national_id', $this->validRow()['national_id'])->firstOrFail();
        $old = app(AdmissionRulesService::class)->referenceDate()->copy()->subYears(30)->format('Y-m-d');
        $first = StudyYear::where('level_order', 1)->value('id');
        $send = fn () => $this->putJson("/api/v1/students/{$student->id}", ['birth_date' => $old, 'reason' => 'تصحيح تاريخ الميلاد من شهادة الميلاد'])->json('errors.birth_date');

        $this->assertNull($send());

        // A first-year student without an old number is still checked.
        Student::withoutGlobalScopes()->whereKey($student->id)->update(['current_study_year_id' => $first, 'birth_date' => '2010-01-01']);
        $this->assertNotNull($send());
    }

    public function test_a_missing_mandatory_column_refuses_the_file_by_name(): void
    {
        $this->actingAs($this->gm);
        $columns = array_values(array_diff(array_keys(ContinuingStudentImportService::COLUMNS), ['study_year']));

        $response = $this->post('/api/v1/continuing-students/check', ['file' => $this->csvUpload([$this->validRow()], $columns)], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString('السنة الدراسية', $response->json('message'));
    }

    public function test_a_windows_arabic_csv_is_read(): void
    {
        $this->actingAs($this->gm);
        $utf8 = file_get_contents($this->csvUpload([$this->validRow()])->getRealPath());
        $cp1256 = iconv('UTF-8', 'CP1256//TRANSLIT', preg_replace('/^\xEF\xBB\xBF/', '', $utf8));
        $path = tempnam(sys_get_temp_dir(), 'cont') . '.csv';
        file_put_contents($path, $cp1256);

        $response = $this->post('/api/v1/continuing-students/check', ['file' => new UploadedFile($path, 'win.csv', 'text/csv', null, true)], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('valid', 1);
    }
}
