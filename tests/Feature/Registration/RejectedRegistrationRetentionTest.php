<?php

namespace Tests\Feature\Registration;

use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * Client decision C-6 (INTEGRATION.md section 11): a rejected exceptional / non-Libyan file is NEVER deleted and never hidden.
 * It stays a student row with its documents and vault files, visible permanently with the status "مرفوض".
 */
class RejectedRegistrationRetentionTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function rejectedStudent(): Student
    {
        $res = $this->postExceptional($this->exceptionalPayload())->assertCreated();
        $this->decideRequest($res->json('request.id'), 'REJECTED', 'الشهادة غير مصدقة')->assertOk();

        return Student::withoutGlobalScopes()->findOrFail($res->json('student.id'));
    }

    public function test_a_rejected_student_keeps_its_row_documents_and_vault_files(): void
    {
        $student = $this->rejectedStudent();

        $this->assertSame('REJECTED_REVISION', $student->academic_status);
        $documents = StudentDocument::where('student_id', $student->id)->get();
        $this->assertGreaterThan(0, $documents->count());
        foreach ($documents as $document) {
            Storage::disk('local')->assertExists($document->file_path);
        }
    }

    public function test_a_rejected_student_stays_visible_with_the_rejected_status(): void
    {
        $student = $this->rejectedStudent();

        $list = $this->actingAs($this->managerA)->getJson('/api/v1/students')->assertOk();
        $row = collect($list->json('data.data'))->firstWhere('id', $student->id);
        $this->assertNotNull($row, 'a rejected file must stay in the default student list');
        $this->assertSame('مرفوض', $row['status_label']);

        $this->assertSame('مرفوض (غير مقيد)', Student::ENROLLMENT_STATUS_LABELS['REJECTED_REVISION']);
    }

    public function test_the_direct_hq_rejection_of_a_non_libyan_file_also_keeps_everything(): void
    {
        $res = $this->postExceptional($this->exceptionalPayload())->assertCreated();
        $student = Student::withoutGlobalScopes()->findOrFail($res->json('student.id'));
        // A file that sits in PENDING_HQ without a request (pre-002 data) is still rejected without any purge.
        \Illuminate\Support\Facades\DB::table('administrative_request_files')->delete();
        \App\Models\AdministrativeRequest::withoutGlobalScopes()->where('student_id', $student->id)->delete();
        $paths = StudentDocument::where('student_id', $student->id)->pluck('file_path')->all();

        $this->actingAs($this->gm)->postJson("/api/v1/students/{$student->id}/reject-hq", ['rejection_reason' => 'جواز منتهي الصلاحية'])->assertOk();

        $this->assertSame('REJECTED_REVISION', Student::withoutGlobalScopes()->find($student->id)->academic_status);
        $this->assertSame(count($paths), StudentDocument::where('student_id', $student->id)->count());
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertDatabaseHas('administrative_decisions', ['student_id' => $student->id, 'outcome' => 'REJECTED']);
    }

    public function test_no_archive_or_purge_command_for_rejected_registrations_exists(): void
    {
        $names = array_keys(Artisan::all());

        $this->assertEmpty(array_filter($names, fn ($n) => str_contains($n, 'reject') || str_contains($n, 'archive-rejected')));
        $this->assertFileDoesNotExist(app_path('Console/Commands/ArchiveRejectedRegistrations.php'));
        $this->assertStringNotContainsString('rejectAndPurge', file_get_contents(app_path('Http/Controllers/Api/StudentController.php')));
    }

    public function test_numbered_students_are_untouched_by_a_rejection(): void
    {
        $before = Student::withoutGlobalScopes()->where('academic_status', 'ENROLLED_ACTIVE')->pluck('academic_number', 'id')->all();

        $this->rejectedStudent();

        $after = Student::withoutGlobalScopes()->where('academic_status', 'ENROLLED_ACTIVE')->pluck('academic_number', 'id')->all();
        $this->assertSame($before, $after);
    }
}
