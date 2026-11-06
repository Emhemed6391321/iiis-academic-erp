<?php

namespace Tests\Feature\Registration;

use App\Models\RegistrationDraft;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * US2 / FR-008, FR-009: drafts keep what the user typed and survive a failed upload.
 */
class RegistrationDraftTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    private function createDraft(array $payload = ['first_name' => 'مسودة', 'family_name' => 'تجربة', 'national_id' => '119912340099'], int $step = 1)
    {
        return $this->actingAs($this->managerA)->postJson('/api/v1/registration-drafts', ['payload' => $payload, 'current_step' => $step]);
    }

    public function test_create_update_and_resume(): void
    {
        $id = $this->createDraft()->assertCreated()->json('draft.id');
        $draft = RegistrationDraft::findOrFail($id);
        $this->assertSame($this->branchA->id, (int) $draft->branch_id);
        $this->assertSame('DRAFT', $draft->status);
        $this->assertSame('NID:119912340099', $draft->identity_key);

        $token = $this->actingAs($this->managerA)->getJson("/api/v1/registration-drafts/{$id}")->assertOk()->json('draft.updated_at');

        $this->actingAs($this->managerA)->putJson("/api/v1/registration-drafts/{$id}", [
            'payload' => ['first_name' => 'مسودة', 'father_name' => 'أب', 'national_id' => '119912340099'], 'current_step' => 2, 'updated_at' => $token,
        ])->assertOk()->assertJsonPath('draft.current_step', 2);

        $list = $this->actingAs($this->managerA)->getJson('/api/v1/registration-drafts')->assertOk()->json('drafts');
        $this->assertCount(1, $list);
        $this->assertSame(2, $list[0]['current_step']);

        $this->actingAs($this->managerA)->getJson("/api/v1/registration-drafts/{$id}")
            ->assertOk()->assertJsonPath('draft.payload.father_name', 'أب');
    }

    public function test_a_stale_update_is_refused_with_409(): void
    {
        $id = $this->createDraft()->json('draft.id');
        $old = $this->actingAs($this->managerA)->getJson("/api/v1/registration-drafts/{$id}")->json('draft.updated_at');

        $this->travel(5)->seconds();
        $this->actingAs($this->managerA)->putJson("/api/v1/registration-drafts/{$id}", ['payload' => ['first_name' => 'الأول'], 'current_step' => 1, 'updated_at' => $old])->assertOk();

        $this->actingAs($this->managerA)->putJson("/api/v1/registration-drafts/{$id}", ['payload' => ['first_name' => 'الثاني'], 'current_step' => 1, 'updated_at' => $old])
            ->assertStatus(409)->assertJsonPath('code', 'DRAFT_STALE');

        $this->assertSame('الأول', RegistrationDraft::findOrFail($id)->payload['first_name']);
    }

    public function test_files_go_to_the_vault_and_are_content_sniffed(): void
    {
        $id = $this->createDraft()->json('draft.id');

        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile('birth.pdf')], ['Accept' => 'application/json'])
            ->assertCreated();

        $file = RegistrationDraft::findOrFail($id)->files()->firstOrFail();
        $this->assertStringStartsWith('secure_vault/', $file->vault_path);
        Storage::disk('local')->assertExists($file->vault_path);
        $this->assertSame('BIRTH_CERT', $file->slot);

        // An executable renamed to .pdf is refused by content, not by extension.
        $evil = UploadedFile::fake()->createWithContent('evil.pdf', "MZ\x90\x00\x03\x00\x00\x00 not a pdf");
        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BASIC_EDUCATION_CERT', 'file' => $evil], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'FILE_REJECTED');
    }

    public function test_a_failed_upload_does_not_lose_the_draft_data_or_the_other_files(): void
    {
        $id = $this->createDraft(['first_name' => 'باقٍ', 'national_id' => '119912340098'], 3)->json('draft.id');
        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile()], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", [
            'slot' => 'BASIC_EDUCATION_CERT', 'file' => UploadedFile::fake()->createWithContent('bad.pdf', 'not a document at all'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $draft = RegistrationDraft::findOrFail($id);
        $this->assertSame('باقٍ', $draft->payload['first_name']);
        $this->assertSame(3, (int) $draft->current_step);
        $this->assertSame('DRAFT', $draft->status);
        $this->assertSame(['BIRTH_CERT'], $draft->files()->pluck('slot')->all());
    }

    public function test_replacing_a_slot_keeps_a_single_row_and_delete_removes_the_row(): void
    {
        $id = $this->createDraft()->json('draft.id');
        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile('a.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $fileId = $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile('b.pdf')], ['Accept' => 'application/json'])->assertCreated()->json('file.id');

        $this->assertSame(1, RegistrationDraft::findOrFail($id)->files()->count());

        $this->actingAs($this->managerA)->deleteJson("/api/v1/registration-drafts/{$id}/files/{$fileId}")->assertOk();
        $this->assertSame(0, RegistrationDraft::findOrFail($id)->files()->count());
    }

    public function test_duplicate_identity_is_a_warning_not_a_block(): void
    {
        $student = $this->makeStudent($this->branchA, '119912340050');

        $res = $this->createDraft(['first_name' => 'مكرر', 'national_id' => $student->national_id])->assertCreated();
        $this->assertSame('DUPLICATE_IDENTITY', $res->json('warnings.0.type'));
    }

    public function test_discard_only_changes_the_status(): void
    {
        $id = $this->createDraft()->json('draft.id');
        $this->actingAs($this->managerA)->postJson("/api/v1/registration-drafts/{$id}/discard")->assertOk();

        $this->assertSame('DISCARDED', RegistrationDraft::findOrFail($id)->status);
        $this->assertSame(0, $this->actingAs($this->managerA)->getJson('/api/v1/registration-drafts')->json('drafts') ? count($this->actingAs($this->managerA)->getJson('/api/v1/registration-drafts')->json('drafts')) : 0);
    }

    public function test_submit_with_draft_id_converts_the_draft_and_merges_its_files(): void
    {
        $id = $this->createDraft()->json('draft.id');
        // The BIRTH_CERT only exists in the draft; the rest comes with the submit.
        $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile('birth.pdf')], ['Accept' => 'application/json'])->assertCreated();

        $payload = $this->registrationPayload(['draft_id' => $id], $this->branchA->id);
        $payload['attached_documents'] = array_values(array_filter($payload['attached_documents'], fn ($d) => $d['type'] !== 'BIRTH_CERT'));

        $res = $this->actingAs($this->managerA)->postJson('/api/v1/students', $payload)->assertCreated();

        $draft = RegistrationDraft::findOrFail($id);
        $this->assertSame('CONVERTED', $draft->status);
        $this->assertSame($res->json('student.id'), (int) $draft->student_id);
        $this->assertTrue(Student::findOrFail($draft->student_id)->documents()->where('document_type', 'BIRTH_CERT')->exists());
    }
}
