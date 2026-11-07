<?php

namespace Tests\Feature\Registration;

use App\Exceptions\RegistrationBlockedException;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\Registration\ComputerExemptionService;
use App\Services\Registration\RegistrationEnrollmentService;
use App\Services\StudentDocumentService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * T081 / US8 / FR-044..047 / SC-009: the computer exemption is derived, never typed.
 *  exempt  <=>  health status is blind (بصرية / كف بصر) AND a signed PDF medical report is attached.
 *  Only the computer subject is affected (no other flag is written); the flag is not mass-assignable.
 */
class ComputerExemptionTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    private const BLIND = 'بصرية / كف بصر';

    /** A student of the branch with the given health status, optionally with a medical report of a given mime type. */
    private function studentWithHealth(string $nid, bool $blind, ?string $reportMime = null): Student
    {
        $s = $this->makeStudentIn($this->branchA, $nid, 'PENDING_HQ');
        Student::withoutGlobalScopes()->whereKey($s->id)->update([
            'has_disability' => $blind, 'disability_type' => $blind ? self::BLIND : null,
        ]);

        if ($reportMime !== null) {
            $path = "secure_vault/students/documents/branch_{$this->branchA->id}/{$s->id}-report.enc";
            Storage::disk('local')->put($path, 'report');
            StudentDocument::forceCreate([
                'student_id' => $s->id, 'document_type' => 'DISABILITY_MEDICAL_REP', 'original_name' => 'report',
                'file_size' => 6, 'mime_type' => $reportMime, 'is_required' => true, 'file_path' => $path,
                'file_hash' => str_repeat('b', 64), 'uploaded_by' => $this->gm->id,
            ]);
        }

        return Student::withoutGlobalScopes()->findOrFail($s->id);
    }

    public function test_blind_without_report_is_not_exempt_and_the_approval_is_blocked_naming_the_report(): void
    {
        $s = $this->studentWithHealth('100000001001', true, null);
        $this->assertFalse(app(ComputerExemptionService::class)->sync($s));
        $this->assertFalse((bool) $s->fresh()->computer_exempt);

        try {
            app(RegistrationEnrollmentService::class)->enroll($s->fresh(), $this->gm, null);
            $this->fail('a blind student without a medical report must not be approved');
        } catch (RegistrationBlockedException $e) {
            $this->assertContains('التقرير الطبي الخاص بالإعاقة', $e->blockers['missing_documents']);
        }
        $this->assertSame('PENDING_HQ', Student::withoutGlobalScopes()->find($s->id)->academic_status);
    }

    public function test_the_direct_registration_of_a_blind_student_without_report_answers_blind_report_required(): void
    {
        $payload = $this->registrationPayload(['has_disability' => true, 'disability_type' => self::BLIND], $this->branchA->id);
        $payload['attached_documents'] = array_values(array_filter($payload['attached_documents'], fn ($d) => $d['type'] !== 'DISABILITY_MEDICAL_REP'));

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)
            ->assertStatus(422)->assertJsonPath('code', 'BLIND_REPORT_REQUIRED');
        $this->assertSame(0, Student::withoutGlobalScopes()->where('national_id', '119912340001')->count());
    }

    public function test_blind_with_a_signed_pdf_report_is_exempt_from_the_computer_only(): void
    {
        $s = $this->studentWithHealth('100000001002', true, 'application/pdf');
        $before = $s->only(['academic_status', 'academic_number', 'approved_by', 'current_study_year_id', 'department_id']);

        $this->assertTrue(app(ComputerExemptionService::class)->sync($s));

        $fresh = Student::withoutGlobalScopes()->find($s->id);
        $this->assertTrue((bool) $fresh->computer_exempt);
        $this->assertNotNull($fresh->computer_exempt_at);
        $this->assertSame($before, $fresh->only(array_keys($before)), 'the exemption touches the computer flag only');
    }

    public function test_non_blind_with_a_report_gets_no_exemption(): void
    {
        $s = $this->studentWithHealth('100000001003', false, 'application/pdf');

        $this->assertFalse(app(ComputerExemptionService::class)->sync($s));
        $this->assertFalse((bool) Student::withoutGlobalScopes()->find($s->id)->computer_exempt);
    }

    public function test_a_blind_report_that_is_not_a_pdf_gives_no_exemption_and_the_approval_names_it(): void
    {
        $s = $this->studentWithHealth('100000001004', true, 'image/jpeg');

        $this->assertFalse(app(ComputerExemptionService::class)->sync($s));
        $blockers = app(StudentDocumentService::class)->approvalBlockers($s->fresh());
        $this->assertNotEmpty($blockers['unreadable_documents'], 'a JPG report must be re-uploaded as a signed PDF');
    }

    public function test_a_registration_with_a_signed_report_is_stored_exempt(): void
    {
        $payload = $this->registrationPayload(['has_disability' => true, 'disability_type' => self::BLIND], $this->branchA->id);
        $payload['attached_documents'][] = [
            'type' => 'DISABILITY_MEDICAL_REP', 'name' => 'medical.pdf',
            'base64' => 'data:application/pdf;base64,' . base64_encode(self::PDF_BYTES),
        ];

        $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)->assertCreated();

        $student = Student::withoutGlobalScopes()->where('national_id', '119912340001')->firstOrFail();
        $this->assertTrue((bool) $student->computer_exempt);
        $this->assertSame(1, StudentDocument::where('student_id', $student->id)->where('document_type', 'DISABILITY_MEDICAL_REP')->count());
    }

    public function test_deleting_the_report_removes_the_exemption(): void
    {
        $s = $this->studentWithHealth('100000001005', true, 'application/pdf');
        app(ComputerExemptionService::class)->sync($s);
        $this->assertTrue((bool) Student::withoutGlobalScopes()->find($s->id)->computer_exempt);

        $doc = StudentDocument::where('student_id', $s->id)->where('document_type', 'DISABILITY_MEDICAL_REP')->firstOrFail();
        $this->actingAs($this->gm)->deleteJson("/api/v1/students/{$s->id}/file/documents/{$doc->id}")->assertOk();

        $this->assertFalse((bool) Student::withoutGlobalScopes()->find($s->id)->computer_exempt);
    }

    public function test_changing_the_health_status_after_approval_removes_the_exemption(): void
    {
        $s = $this->studentWithHealth('100000001006', true, 'application/pdf');
        app(ComputerExemptionService::class)->sync($s);
        Student::withoutGlobalScopes()->whereKey($s->id)->update(['academic_status' => 'ENROLLED_ACTIVE', 'approved_at' => now()]);
        $this->assertTrue((bool) Student::withoutGlobalScopes()->find($s->id)->computer_exempt);

        // A health change of an approved student is a core-data change (US7): the central user states the reason.
        $this->actingAs($this->gm)->putJson("/api/v1/students/{$s->id}", $this->coreUpdatePayload($s, [
            'has_disability' => false, 'disability_type' => null, 'reason' => 'تصحيح الحالة الصحية بعد الفحص الطبي',
        ]))->assertOk();

        $this->assertFalse((bool) Student::withoutGlobalScopes()->find($s->id)->computer_exempt);
    }

    public function test_the_flag_is_not_mass_assignable(): void
    {
        $this->assertNotContains('computer_exempt', (new Student)->getFillable());
        $this->assertNotContains('computer_exempt_at', (new Student)->getFillable());

        $s = $this->studentWithHealth('100000001007', false, null);
        $s->fill(['computer_exempt' => true]);
        $this->assertFalse((bool) $s->computer_exempt);
    }

    public function test_the_report_is_visible_only_to_its_own_branch(): void
    {
        $s = $this->studentWithHealth('100000001008', true, 'application/pdf');
        $doc = StudentDocument::where('student_id', $s->id)->where('document_type', 'DISABILITY_MEDICAL_REP')->firstOrFail();
        $url = URL::temporarySignedRoute('secure.vault.download', now()->addMinutes(5), ['path' => base64_encode($doc->file_path)]);

        $this->actingAs($this->managerB)->getJson($url)->assertForbidden();
        $this->actingAs($this->managerB)->getJson("/api/v1/students/{$s->id}/file")->assertNotFound();
    }

    /** Full update payload for an existing student: the stored values with the given overrides, no attachments. */
    private function coreUpdatePayload(Student $s, array $overrides): array
    {
        $base = $this->registrationPayload([
            'nationality_category' => $s->nationality_category ?: 'LIBYAN',
            'national_id' => $s->national_id,
            'birth_date' => $s->birth_date?->format('Y-m-d'),
            'attached_documents' => [],
        ], $s->branch_id, (string) $s->national_id);
        unset($base['attached_documents'], $base['branch_id']);

        return array_merge($base, $overrides);
    }
}
