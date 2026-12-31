<?php

namespace Tests\Feature\Safety;

use App\Models\EnrollmentStatusRequest;
use App\Models\StudentDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** Spec 001 FR-026: writes on the student file are closed to users of another branch. */
class BranchIsolationStudentFileWriteTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
        Storage::fake('local');
        Storage::fake('public');
        $this->grant($this->managerA, 'students.create');
    }

    private function upload(int $studentId)
    {
        return $this->post("/api/v1/students/{$studentId}/file/documents", [
            'document_type' => 'NATIONAL_ID_CARD',
            'document' => UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"),
        ], ['Accept' => 'application/json']);
    }

    private function submit(int $studentId)
    {
        return $this->post("/api/v1/students/{$studentId}/file/status-requests", [
            'request_type' => 'PAUSE',
            'reason' => 'سبب كاف جداً لهذا الطلب',
            'document' => UploadedFile::fake()->createWithContent('req.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"),
        ], ['Accept' => 'application/json']);
    }

    public function test_foreign_branch_user_cannot_upload_a_document(): void
    {
        $this->actingAs($this->managerA);
        $this->upload($this->studentB->id)->assertStatus(404);
        $this->assertSame(0, StudentDocument::withoutGlobalScopes()->where('student_id', $this->studentB->id)->count());
    }

    public function test_central_user_can_upload_a_document(): void
    {
        $this->actingAs($this->central);
        $this->upload($this->studentB->id)->assertOk();
        $this->assertSame(1, StudentDocument::withoutGlobalScopes()->where('student_id', $this->studentB->id)->count());
    }

    public function test_foreign_branch_user_cannot_submit_a_status_request(): void
    {
        $this->actingAs($this->managerA);
        $this->submit($this->studentB->id)->assertStatus(404);
        $this->assertSame(0, EnrollmentStatusRequest::withoutGlobalScopes()->where('student_id', $this->studentB->id)->count());
    }

    public function test_central_user_can_submit_a_status_request(): void
    {
        $this->actingAs($this->central);
        $this->submit($this->studentB->id)->assertOk();
        $this->assertSame(1, EnrollmentStatusRequest::withoutGlobalScopes()->where('student_id', $this->studentB->id)->count());
    }
}
