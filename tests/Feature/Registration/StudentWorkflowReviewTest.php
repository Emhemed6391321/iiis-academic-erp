<?php

namespace Tests\Feature\Registration;

use App\Models\EnrollmentStatusRequest;
use App\Models\StudentTransfer;
use App\Models\StudyTypeChangeRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Review of the student workflow centre (2026-11-10): each test pins one defect found in it. */
class StudentWorkflowReviewTest extends RegistrationTestCase
{
    private function submit(array $more = [], $user = null)
    {
        return $this->actingAs($user ?? $this->managerA)->post('/api/v1/student-workflow/submit', $more + [
            'track' => 'status', 'student_id' => $this->studentA->id, 'reason' => 'ظرف صحي موثق', 'request_type' => 'PAUSE',
        ], ['Accept' => 'application/json']);
    }

    private function statusRequest(): EnrollmentStatusRequest
    {
        $this->submit()->assertOk();

        return EnrollmentStatusRequest::query()->latest('id')->firstOrFail();
    }

    private function decide(EnrollmentStatusRequest $r, array $body)
    {
        return $this->actingAs($this->hqUser)->postJson("/api/v1/student-workflow/status-request/{$r->id}/action", $body);
    }

    public function test_the_notes_the_screen_sends_are_saved_with_a_rejection(): void
    {
        $r = $this->statusRequest();

        $this->decide($r, ['action' => 'REJECT', 'notes' => 'المستند غير مصدق'])->assertOk();

        $this->assertSame('المستند غير مصدق', $r->fresh()->rejection_notes);
    }

    public function test_a_rejection_needs_its_reason(): void
    {
        $r = $this->statusRequest();

        $this->decide($r, ['action' => 'REJECT', 'notes' => ''])->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->final_status);
    }

    public function test_an_unknown_action_is_refused(): void
    {
        $r = $this->statusRequest();

        $this->decide($r, ['action' => 'ANYTHING', 'notes' => 'x'])->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->final_status);
    }

    public function test_a_decided_request_cannot_be_decided_again(): void
    {
        $r = $this->statusRequest();
        $this->decide($r, ['action' => 'REJECT', 'notes' => 'سبب الرفض'])->assertOk();

        $this->decide($r, ['action' => 'APPROVE', 'notes' => ''])->assertStatus(409);

        $this->assertSame('REJECTED', $r->fresh()->final_status);
        $this->assertSame('ENROLLED_ACTIVE', $this->studentA->fresh()->academic_status);
    }

    public function test_a_study_type_request_follows_the_same_guards(): void
    {
        $this->submit(['track' => 'system', 'new_type' => 'INTISAB'])->assertOk();
        $r = StudyTypeChangeRequest::query()->latest('id')->firstOrFail();
        $url = "/api/v1/student-workflow/system-request/{$r->id}/action";

        $this->actingAs($this->hqUser)->postJson($url, ['action' => 'ANYTHING'])->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->final_status);
        $this->actingAs($this->hqUser)->postJson($url, ['action' => 'APPROVE', 'notes' => 'موافق'])->assertOk();
        $this->actingAs($this->hqUser)->postJson($url, ['action' => 'REJECT', 'notes' => 'تراجع'])->assertStatus(409);
        $this->assertSame('INTISAB', $this->studentA->fresh()->study_type);
    }

    public function test_the_same_request_is_not_filed_twice_while_pending(): void
    {
        $this->submit()->assertOk();

        $this->submit()->assertStatus(422);
        $this->assertSame(1, EnrollmentStatusRequest::query()->count());
    }

    public function test_a_change_to_the_type_the_student_already_has_is_refused(): void
    {
        $this->submit(['track' => 'system', 'new_type' => $this->studentA->study_type ?: 'REGULAR'])->assertStatus(422);
    }

    public function test_an_attachment_goes_to_the_private_vault_never_to_the_public_disk(): void
    {
        Storage::fake('public');

        $this->submit(['document' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n")])->assertOk();

        $path = (string) EnrollmentStatusRequest::query()->latest('id')->value('document_path');
        $this->assertStringStartsWith('secure_vault/', $path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_script_disguised_as_an_attachment_is_refused_and_nothing_is_filed(): void
    {
        Storage::fake('public');

        $this->submit(['document' => UploadedFile::fake()->createWithContent('scan.pdf', '<?php echo 1;')])->assertStatus(422);

        $this->assertSame(0, EnrollmentStatusRequest::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_transfer_keeps_its_attachment_and_the_receiving_branch_sees_the_student(): void
    {
        Storage::fake('public');
        $this->submit(['track' => 'transfer', 'to_branch_id' => $this->branchB->id,
            'document' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n")])->assertOk();

        $this->assertStringStartsWith('secure_vault/', (string) StudentTransfer::query()->latest('id')->value('document_path'));

        $row = $this->actingAs($this->managerB)->getJson('/api/v1/student-workflow/requests?track=transfer')->assertOk()->json('data.items.0');
        $this->assertNotNull($row['student'], 'the receiving branch must see who is being transferred to it');
        $this->assertNotEmpty($row['document_url']);
    }

    public function test_a_renewal_is_for_a_suspended_student_only(): void
    {
        $this->submit(['request_type' => 'RENEWAL'])->assertStatus(422);

        DB::table('students')->where('id', $this->studentA->id)->update(['academic_status' => 'SUSPENDED']);
        $this->submit(['request_type' => 'RENEWAL'])->assertOk();
    }

    public function test_an_approval_is_refused_when_the_student_is_no_longer_in_the_state_the_request_needs(): void
    {
        DB::table('students')->where('id', $this->studentA->id)->update(['academic_status' => 'SUSPENDED']);
        $this->submit(['request_type' => 'RENEWAL'])->assertOk();
        $r = EnrollmentStatusRequest::query()->latest('id')->firstOrFail();
        DB::table('students')->where('id', $this->studentA->id)->update(['academic_status' => 'WITHDRAWN']);

        $this->decide($r, ['action' => 'APPROVE'])->assertStatus(422);

        $this->assertSame('WITHDRAWN', $this->studentA->fresh()->academic_status);
        $this->assertSame('PENDING', $r->fresh()->final_status);
    }

    public function test_filing_a_request_needs_its_own_permission(): void
    {
        $viewer = $this->cloneManager('viewer', $this->branchA);
        $viewer->forceFill(['role_id' => \App\Models\Role::where('name', 'branch_registrar')->value('id')])->save();
        $this->grant($viewer, 'students.view');

        $this->submit([], $viewer->fresh())->assertForbidden();
        $this->submit()->assertOk();
    }

    public function test_old_public_attachments_move_to_the_vault_and_nothing_is_lost(): void
    {
        Storage::fake('public');
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
        Storage::disk('public')->put('requests/status/1/old.pdf', $pdf);
        Storage::disk('public')->put('requests/status/1/bad.php', '<?php echo 1;');
        $good = EnrollmentStatusRequest::create(['student_id' => $this->studentA->id, 'request_type' => 'PAUSE', 'reason' => 'قديم', 'document_path' => 'requests/status/1/old.pdf', 'branch_status' => 'APPROVED', 'hq_status' => 'APPROVED', 'final_status' => 'APPROVED']);
        $bad = EnrollmentStatusRequest::create(['student_id' => $this->studentA->id, 'request_type' => 'PAUSE', 'reason' => 'قديم', 'document_path' => 'requests/status/1/bad.php', 'branch_status' => 'APPROVED', 'hq_status' => 'REJECTED', 'final_status' => 'REJECTED']);

        $this->artisan('workflow:secure-attachments', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('requests/status/1/old.pdf', $good->fresh()->document_path, 'a dry run changes nothing');

        $this->artisan('workflow:secure-attachments')->assertSuccessful();

        $this->assertStringStartsWith('secure_vault/', (string) $good->fresh()->document_path);
        $this->assertSame($pdf, app(\App\Services\SecureFileVaultService::class)->retrieveDecrypted($good->fresh()->document_path));
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing stays public');
        $this->assertSame($pdf, Storage::disk('local')->get('legacy_public_attachments/requests/status/1/old.pdf'), 'the original is kept privately');
        $this->assertTrue(Storage::disk('local')->exists('legacy_public_attachments/requests/status/1/bad.php'), 'a refused file is kept for review, not deleted');
        $this->assertSame('requests/status/1/bad.php', $bad->fresh()->document_path);
        $this->artisan('workflow:secure-attachments')->assertSuccessful();
    }

    public function test_the_list_tells_the_screen_what_it_shows(): void
    {
        $this->statusRequest();

        $row = $this->actingAs($this->hqUser)->getJson('/api/v1/student-workflow/requests?track=status&page=abc')->assertOk()->json('data.items.0');

        $this->assertSame('PAUSE', $row['request_type']);
        $this->assertNotEmpty($row['student']['branch_name']);
        $this->assertArrayHasKey('document_url', $row);
    }

    public function test_the_screen_reads_the_fields_the_list_sends(): void
    {
        $view = (string) file_get_contents(resource_path('views/dashboard/sections/student_workflow.blade.php'));

        foreach (['req.type ===', 'req.student_age', 'req.absent_count', 'req.request_date', 'req.current_study_type', 'req.requested_study_type', 'req.from_branch?.name', 'req.to_branch?.name', 'student?.first_name', 'student?.branch?.name'] as $stale) {
            $this->assertStringNotContainsString($stale, $view, "the screen still reads «{$stale}», which the list never sends");
        }
        $this->assertStringContainsString('data-wf-pagination', $view);
        $this->assertStringContainsString('req.document_url', $view);
    }
}
