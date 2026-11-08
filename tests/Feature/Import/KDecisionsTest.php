<?php

namespace Tests\Feature\Import;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** Client decisions K-4 .. K-8 (feature 007): clear re-upload rejection, IMPORTED status, same-person approval, unknown result = blocker, blank status = ENROLLED + warning. */
class KDecisionsTest extends AcademicTestCase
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

    private function enrollRow(int $i, array $o = []): array
    {
        return $o + ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1'];
    }

    /** @return array<int, array{code:string,severity:string,message:string}> issues of a batch by file row */
    private function issuesOf(int $batch): array
    {
        $out = [];
        foreach (DB::table('import_issues as i')->join('import_rows as r', 'r.id', '=', 'i.import_row_id')->where('i.import_batch_id', $batch)->orderBy('i.id')->get(['r.file_row_no', 'i.code', 'i.severity', 'i.message_ar']) as $i) {
            $out[(int) $i->file_row_no][] = ['code' => $i->code, 'severity' => $i->severity, 'message' => (string) $i->message_ar];
        }

        return $out;
    }

    public function test_k4_reuploading_a_rolled_back_person_is_rejected_with_a_clear_arabic_message(): void
    {
        $first = $this->stageApproved('students', [$this->studentRow(1), $this->studentRow(2)]);
        $this->execute($first)->assertExitCode(0);
        $this->artisan('import:rollback', ['batch' => $first, '--reason' => 'تراجع تجريبي لاختبار الدفعة', '--chunk' => 2])->assertExitCode(0);

        $again = $this->stage('students', [$this->studentRow(1), $this->studentRow(3)]);
        $issues = $this->issuesOf($again);

        $blockers = collect($issues[2] ?? [])->where('severity', 'blocker');
        $this->assertCount(1, $blockers, json_encode($issues, JSON_UNESCAPED_UNICODE));
        $this->assertSame('E_VOIDED_PERSON', $blockers->first()['code']);
        foreach (['تراجع', 'معالجة يدوية'] as $needle) {
            $this->assertStringContainsString($needle, $blockers->first()['message']);
        }
        $this->assertSame([], $issues[3] ?? [], 'a person who was never imported is unaffected');
        $this->approveBatch($again)->assertStatus(422); // the blocker keeps the batch from being approved
    }

    public function test_k5_students_created_by_an_import_are_imported_not_graduated_and_not_current(): void
    {
        $this->assertSame('IMPORTED', config('import.new_student_status'));
        $id = $this->stageApproved('students', [$this->studentRow(1)]);
        $this->execute($id)->assertExitCode(0);

        $student = Student::withoutGlobalScopes()->where('import_batch_id', $id)->firstOrFail();
        $this->assertSame('IMPORTED', $student->academic_status);
        $this->assertSame('مستورد', $student->status_label);
        $this->assertSame('مستورد', $student->enrollment_status_label);
        $this->assertSame(0, Student::withoutGlobalScopes()->where('id', $student->id)->enrolled()->count(), 'not an active student');

        // the registry filter by the new status finds them; the "active" filter does not
        $admin = $this->superAdmin();
        $this->actingAs($admin)->getJson('/api/v1/students?academic_status=IMPORTED')->assertOk()->assertJsonFragment(['id' => $student->id]);
        $this->actingAs($admin)->getJson('/api/v1/students?academic_status=ENROLLED_ACTIVE')->assertOk()->assertJsonMissing(['id' => $student->id]);

        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('value="IMPORTED"', $html);
    }

    public function test_k6_the_uploader_may_approve_by_default(): void
    {
        $this->assertFalse((bool) config('import.require_separate_approver'));
        $uploader = $this->superAdmin();
        $id = $this->stage('students', [$this->studentRow(1)], $uploader);
        $this->makeBackup();
        $this->actingAs($uploader)->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'اعتماد من الرافع نفسه'])->assertOk();

        config(['import.require_separate_approver' => true]); // the switch still works when the client turns four-eyes back on
        $second = $this->stage('students', [$this->studentRow(2)], $uploader);
        $this->actingAs($uploader)->postJson("/api/v1/import/batches/{$second}/approve", ['ack_warnings' => true, 'note' => 'اعتماد ذاتي مرفوض'])
            ->assertStatus(422)->assertJsonPath('code', 'SEPARATE_APPROVER_REQUIRED');
    }

    public function test_k7_an_unknown_official_result_is_a_blocker_and_a_known_one_is_clean(): void
    {
        $students = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), [1, 2]));
        $this->execute($students)->assertExitCode(0);

        $id = $this->stage('enrollments', [
            $this->enrollRow(1, ['official_result' => 'ناجح', 'annual_status' => 'PROMOTED']),
            $this->enrollRow(2, ['official_result' => 'نتيجة غامضة جدا', 'annual_status' => 'PROMOTED']),
        ]);
        $issues = $this->issuesOf($id);
        $this->assertSame([], collect($issues[2] ?? [])->where('severity', 'blocker')->all());
        $this->assertSame(['E_RESULT_UNKNOWN'], collect($issues[3] ?? [])->where('severity', 'blocker')->pluck('code')->all(), json_encode($issues, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('نتيجة غامضة جدا', $issues[3][0]['message']);
        $this->assertNotContains('W_RESULT_UNMAPPED', collect($issues[3])->pluck('code')->all());
    }

    public function test_k8_a_blank_annual_status_is_stored_enrolled_with_a_review_warning(): void
    {
        $students = $this->stageApproved('students', [$this->studentRow(1)]);
        $this->execute($students)->assertExitCode(0);

        $id = $this->stage('enrollments', [$this->enrollRow(1, ['annual_status' => ''])]);
        $issues = $this->issuesOf($id);
        $this->assertSame(['W_STATUS_BLANK'], collect($issues[2] ?? [])->pluck('code')->reject(fn ($c) => $c === 'W_NO_ACADEMIC_NUMBER')->values()->all(), json_encode($issues, JSON_UNESCAPED_UNICODE));
        $this->assertSame('warning', $issues[2][0]['severity']);
        $this->approveBatch($id, ['ack_warnings' => true])->assertOk();
        $this->execute($id)->assertExitCode(0);
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('import_batch_id', $id)->value('annual_status'));
    }
}
