<?php

namespace Tests\Feature\Registration;

use App\Exceptions\RegistrationBlockedException;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\Registration\RegistrationEnrollmentService;
use App\Services\StudentDocumentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** T009 - RegistrationEnrollmentService::enroll() is the extracted approveByHq logic (regression guard). */
class RegistrationEnrollmentServiceTest extends RegistrationTestCase
{
    private function pendingWithDocs(string $nid, bool $withDocs = true): Student
    {
        $s = $this->makeStudentIn($this->branchA, $nid, 'PENDING_HQ');
        if ($withDocs) {
            foreach (app(StudentDocumentService::class)->requiredTypesFor($s) as $type) {
                $path = "secure_vault/test/{$s->id}/{$type}.enc";
                Storage::disk('local')->put($path, 'x');
                StudentDocument::forceCreate([
                    'student_id' => $s->id, 'document_type' => $type, 'original_name' => "$type.pdf", 'file_size' => 10,
                    'mime_type' => 'application/pdf', 'is_required' => true, 'file_path' => $path,
                    'file_hash' => hash('sha256', $type), 'uploaded_by' => $this->gm->id,
                ]);
            }
        }

        return $s->fresh();
    }

    public function test_enroll_issues_number_sets_status_and_approver(): void
    {
        $s = $this->pendingWithDocs('700000000001');
        $this->actingAs($this->gm);

        $out = app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, 55);

        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame('ENROLLED_ACTIVE', $fresh->academic_status);
        $this->assertNotEmpty($fresh->academic_number);
        $this->assertSame($this->gm->id, (int) $fresh->approved_by);
        $this->assertNotNull($fresh->approved_at);
        $this->assertFalse((bool) $fresh->computer_exempt, 'non-blind student is not exempt');
        $this->assertSame($fresh->academic_number, $out->academic_number);
    }

    public function test_enroll_keeps_an_existing_academic_number(): void
    {
        $s = $this->pendingWithDocs('700000000002');
        Student::withoutGlobalScopes()->whereKey($s->id)->update(['academic_number' => '9990001']);
        $this->actingAs($this->gm);

        app(RegistrationEnrollmentService::class)->enroll($s->fresh(), $this->gm, null);

        $this->assertSame('9990001', Student::withoutGlobalScopes()->find($s->id)->academic_number);
    }

    public function test_enroll_rechecks_blockers_and_changes_nothing_when_blocked(): void
    {
        $s = $this->pendingWithDocs('700000000003', false);
        $this->actingAs($this->gm);

        try {
            app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);
            $this->fail('blocked enrollment must throw');
        } catch (RegistrationBlockedException $e) {
            $this->assertNotEmpty($e->blockers['missing_documents']);
        }
        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame('PENDING_HQ', $fresh->academic_status);
        $this->assertNull($fresh->academic_number);
    }

    public function test_enroll_joins_the_callers_transaction(): void
    {
        $s = $this->pendingWithDocs('700000000004');
        $this->actingAs($this->gm);

        DB::beginTransaction();
        app(RegistrationEnrollmentService::class)->enroll($s, $this->gm, null);
        DB::rollBack();

        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame('PENDING_HQ', $fresh->academic_status, 'caller rollback undoes the enrollment');
        $this->assertNull($fresh->academic_number);
    }

    public function test_approve_hq_endpoint_behaviour_is_unchanged_and_delegates(): void
    {
        $s = $this->pendingWithDocs('700000000005');

        $this->actingAs($this->gm)->postJson("/api/v1/students/{$s->id}/approve-hq")->assertOk()
            ->assertJsonPath('student.academic_status', 'ENROLLED_ACTIVE');
        $this->assertNotEmpty(Student::withoutGlobalScopes()->find($s->id)->academic_number);

        // a branch user is still refused
        $s2 = $this->pendingWithDocs('700000000006');
        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$s2->id}/approve-hq")->assertForbidden();
        $this->assertSame('PENDING_HQ', Student::withoutGlobalScopes()->find($s2->id)->academic_status);
    }

    public function test_approve_hq_still_returns_422_with_blockers_for_an_incomplete_file(): void
    {
        $s = $this->pendingWithDocs('700000000007', false);
        $this->actingAs($this->gm)->postJson("/api/v1/students/{$s->id}/approve-hq")
            ->assertStatus(422)->assertJsonPath('redirect_student_id', $s->id);
    }
}
