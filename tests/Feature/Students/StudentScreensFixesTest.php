<?php

namespace Tests\Feature\Students;

use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Registration\RegistrationTestCase;

/**
 * Student screens review follow-up: edit without wiping stored data, registry paging and branch columns,
 * file tab data, document delete cleanup, and the SMS endpoint telling the truth.
 */
class StudentScreensFixesTest extends RegistrationTestCase
{
    private function requiredUpdatePayload(Student $s): array
    {
        return [
            'first_name' => $s->first_name, 'father_name' => $s->father_name, 'grandfather_name' => $s->grandfather_name,
            'family_name' => $s->family_name, 'gender' => $s->gender, 'birth_date' => $s->birth_date->format('Y-m-d'),
            'birth_place' => $s->birth_place, 'nationality' => $s->nationality, 'nationality_category' => 'LIBYAN',
            'national_id' => $s->national_id, 'department_id' => $s->department_id,
            'current_study_year_id' => $s->current_study_year_id, 'study_type' => $s->study_type,
        ];
    }

    public function test_update_without_optional_fields_keeps_the_stored_values(): void
    {
        $s = $this->makeStudentIn($this->branchA, '120000000001');
        Student::withoutGlobalScopes()->whereKey($s->id)->update([
            'religion' => 'مسيحي', 'address' => 'شارع الجمهورية', 'blood_type' => 'AB-', 'health_status' => 'مصاب', 'notes' => 'ملاحظة قديمة',
        ]);
        $s = Student::withoutGlobalScopes()->find($s->id);

        $this->actingAs($this->gm)->putJson("/api/v1/students/{$s->id}", $this->requiredUpdatePayload($s))->assertOk();

        $after = Student::withoutGlobalScopes()->find($s->id);
        $this->assertSame('مسيحي', $after->religion);
        $this->assertSame('شارع الجمهورية', $after->address);
        $this->assertSame('AB-', $after->blood_type);
        $this->assertSame('مصاب', $after->health_status);
        $this->assertSame('ملاحظة قديمة', $after->notes);
        $this->assertSame($s->mother_name, $after->mother_name);
        $this->assertSame($s->phone, $after->phone);
        $this->assertSame($s->guardian_phone, $after->guardian_phone);
    }

    public function test_an_unknown_academic_status_is_refused_and_a_known_one_is_accepted(): void
    {
        $s = $this->makeStudentIn($this->branchA, '120000000002');
        $payload = $this->requiredUpdatePayload($s);

        $this->actingAs($this->gm)->putJson("/api/v1/students/{$s->id}", $payload + ['academic_status' => 'BANANA'])
            ->assertStatus(422)->assertJsonValidationErrors('academic_status');
        $this->assertSame('ENROLLED_ACTIVE', Student::withoutGlobalScopes()->find($s->id)->academic_status);

        $this->actingAs($this->gm)->putJson("/api/v1/students/{$s->id}", $payload + ['academic_status' => 'ENROLLED_ACTIVE'])->assertOk();
    }

    public function test_registry_returns_the_branch_gender_type_and_pages_cover_every_listed_row(): void
    {
        $this->makeStudentIn($this->branchA, '120000000003', 'PENDING_HQ');
        $this->makeStudentIn($this->branchA, '120000000004', 'NEW_DRAFT');

        $res = $this->actingAs($this->gm)->getJson('/api/v1/students/registry?per_page=1&is_archived=all')->assertOk();

        $row = $res->json('data.0');
        $this->assertArrayHasKey('gender_type', $row['branch']);
        $listed = Student::withoutGlobalScopes()->importVisible()->count();
        $this->assertSame($listed, $res->json('pagination.total'));
        $this->assertSame($listed, $res->json('pagination.last_page'));
    }

    public function test_the_student_file_carries_the_legacy_numbers_relation(): void
    {
        $s = $this->makeStudentIn($this->branchA, '120000000005');

        $this->actingAs($this->gm)->getJson("/api/v1/students/{$s->id}/file")->assertOk()
            ->assertJsonPath('student.legacy_numbers', []);
    }

    public function test_deleting_the_photo_document_clears_the_students_photo_path(): void
    {
        $s = $this->makeStudentIn($this->branchA, '120000000006');
        $path = "secure_vault/students/documents/branch_{$this->branchA->id}/{$s->id}-photo.enc";
        Storage::disk('local')->put($path, 'photo');
        $doc = StudentDocument::forceCreate([
            'student_id' => $s->id, 'document_type' => 'PERSONAL_PHOTO', 'original_name' => 'photo', 'file_size' => 5,
            'mime_type' => 'image/jpeg', 'is_required' => true, 'file_path' => $path, 'file_hash' => str_repeat('a', 64),
            'uploaded_by' => $this->gm->id,
        ]);
        Student::withoutGlobalScopes()->whereKey($s->id)->update(['profile_photo_path' => $path]);

        $this->actingAs($this->gm)->deleteJson("/api/v1/students/{$s->id}/file/documents/{$doc->id}")->assertOk();

        $this->assertNull(Student::withoutGlobalScopes()->find($s->id)->profile_photo_path);
    }

    public function test_sending_guardian_credentials_says_it_is_not_available(): void
    {
        $s = $this->makeStudentIn($this->branchA, '120000000007');

        $this->actingAs($this->gm)->postJson("/api/v1/students/{$s->id}/file/send-guardian-sms")
            ->assertStatus(501)->assertJsonPath('success', false);
    }
}
