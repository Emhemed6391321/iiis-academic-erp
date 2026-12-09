<?php

namespace Tests\Feature\Documents;

use App\Jobs\GenerateIssuedDocumentJob;
use App\Models\DocumentBatch;
use App\Models\IssuedDocument;
use Illuminate\Support\Facades\DB;

/** T069: batch issuing needs no queue worker: the scheduled command and dispatchSync both complete it; gate errors never abort the batch. */
class BatchIssuanceTest extends ArchiveTestCase
{
    private \App\Models\User $officer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['transfer_pass_form']);
        $this->openModule();
        $this->officer = $this->issuer();
    }

    /** @return int[] student ids of $n approved enrollments in branch A */
    private function students(int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->approvedEnrollment()->student_id;
        }

        return $ids;
    }

    private function submit(array $ids, ?\App\Models\User $user = null, array $more = [])
    {
        return $this->actingAs($user ?? $this->officer)->postJson('/api/v1/documents/batch', ['document_type' => 'TRANSFER_PASS_FORM', 'student_ids' => $ids] + $more);
    }

    public function test_submitting_answers_202_with_a_batch_id_and_nothing_is_issued_yet(): void
    {
        $r = $this->submit($this->students(3))->assertStatus(202);
        $this->assertNotEmpty($r->json('data.batch_id'));
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
        $status = $this->actingAs($this->officer)->getJson('/api/v1/documents/batch/' . $r->json('data.batch_id'))->assertOk()->json('data');
        $this->assertSame('PENDING', $status['status']);
        $this->assertSame(3, $status['total']);
        $this->assertSame(0, $status['done']);
    }

    public function test_the_scheduled_command_processes_pending_batches_without_a_worker(): void
    {
        $id = $this->submit($this->students(3))->json('data.batch_id');
        $this->artisan('documents:process-batch')->assertSuccessful();

        $status = $this->actingAs($this->officer)->getJson("/api/v1/documents/batch/{$id}")->json('data');
        $this->assertSame('DONE', $status['status']);
        $this->assertSame(3, $status['done']);
        $this->assertSame([], $status['failed']);
        $this->assertCount(3, $status['documents']);
        $this->assertSame(3, IssuedDocument::withoutGlobalScopes()->where('status', 'VALID')->count());
        $this->assertCount(3, array_unique(array_column($status['documents'], 'serial_label')));
    }

    public function test_dispatch_sync_completes_the_batch_too(): void
    {
        $id = $this->submit($this->students(2))->json('data.batch_id');
        GenerateIssuedDocumentJob::dispatchSync($id);
        $this->assertSame('DONE', DocumentBatch::find($id)->status);
        $this->assertSame(2, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_per_student_gate_errors_are_listed_and_do_not_abort_the_batch(): void
    {
        $ok = $this->students(2);
        $notApproved = $this->approvedEnrollment();
        $this->results->approved = array_values(array_diff($this->results->approved, [$notApproved->id . '|FIRST']));
        $loose = $this->enrollStudent($this->branchA)->id; // no enrollment at all
        $foreign = $this->approvedEnrollment($this->branchB)->student_id;

        $id = $this->submit([$ok[0], $notApproved->student_id, $loose, $foreign, $ok[1]])->json('data.batch_id');
        $this->artisan('documents:process-batch')->assertSuccessful();

        $status = $this->actingAs($this->officer)->getJson("/api/v1/documents/batch/{$id}")->json('data');
        $this->assertSame('DONE', $status['status']);
        $this->assertSame(5, $status['total']);
        $this->assertSame(2, $status['done']);
        $this->assertEqualsCanonicalizing(['RESULTS_NOT_APPROVED', 'NOT_ENROLLED', 'WRONG_BRANCH'], array_column($status['failed'], 'gate'));
        foreach ($status['failed'] as $f) {
            $this->assertNotEmpty($f['message']);
            $this->assertNotEmpty($f['student_id']);
        }
        $this->assertSame(2, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_the_limit_the_type_and_the_permission_are_validated(): void
    {
        $this->submit([])->assertStatus(422);
        $this->submit(range(1, (int) config('documents.batch_max') + 1))->assertStatus(422);
        $this->actingAs($this->officer)->postJson('/api/v1/documents/batch', ['document_type' => 'NOPE', 'student_ids' => [1]])->assertStatus(422);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson('/api/v1/documents/batch', ['document_type' => 'TRANSFER_PASS_FORM', 'student_ids' => [1]])->assertStatus(403);
    }

    public function test_a_batch_is_visible_to_its_requester_only_and_the_module_switch_applies(): void
    {
        $id = $this->submit($this->students(1))->json('data.batch_id');
        $this->actingAs($this->officer)->getJson("/api/v1/documents/batch/{$id}")->assertOk();
        $this->actingAs($this->issuer($this->branchB))->getJson("/api/v1/documents/batch/{$id}")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson("/api/v1/documents/batch/{$id}")->assertStatus(403);
        \App\Support\Modules\FeatureSwitch::set('official_documents', false);
        $this->actingAs($this->officer)->getJson("/api/v1/documents/batch/{$id}")->assertStatus(423);
        $this->submit([1])->assertStatus(423);
    }

    public function test_a_second_run_never_issues_twice_and_a_stuck_batch_resumes_without_duplicates(): void
    {
        $ids = $this->students(3);
        $id = $this->submit($ids)->json('data.batch_id');
        $this->artisan('documents:process-batch')->assertSuccessful();
        $this->artisan('documents:process-batch')->assertSuccessful();
        $this->assertSame(3, IssuedDocument::withoutGlobalScopes()->count());

        // a batch left PROCESSING by a dead process, one student already issued: resuming issues the rest only
        $batch = DocumentBatch::find($id);
        $stuck = DocumentBatch::create([
            'document_type_id' => $batch->document_type_id, 'requested_by' => $batch->requested_by, 'status' => 'PROCESSING', 'total' => 3,
            'request' => $batch->request, 'results' => array_slice($batch->results, 0, 1), 'failures' => [], 'done' => 1,
        ]);
        DB::table('document_batches')->where('id', $stuck->id)->update(['updated_at' => now()->subHour()]);
        $this->artisan('documents:process-batch')->assertSuccessful();
        $this->assertSame('DONE', $stuck->fresh()->status);
        $this->assertSame(3, $stuck->fresh()->done);
        // the first student was NOT issued a second time by the stuck batch: 3 (first run) + 2 (the other two students)
        $this->assertSame(5, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_the_screen_completes_a_batch_in_chunks_without_a_scheduler(): void
    {
        config(['documents.batch_chunk' => 2]);
        $id = $this->submit($this->students(5))->json('data.batch_id');
        $run = fn () => $this->actingAs($this->officer)->postJson("/api/v1/documents/batch/{$id}/run")->assertOk()->json('data');

        $first = $run();
        $this->assertSame('PENDING', $first['status']);
        $this->assertSame(2, $first['done']);
        $this->assertSame(4, $run()['done']);
        $last = $run();
        $this->assertSame('DONE', $last['status']);
        $this->assertSame(5, $last['done']);
        $this->assertCount(5, $last['documents']);
        // a call after DONE issues nothing more
        $this->assertSame('DONE', $run()['status']);
        $this->assertSame(5, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_a_batch_another_process_is_working_on_is_left_alone(): void
    {
        $id = $this->submit($this->students(2))->json('data.batch_id');
        DB::table('document_batches')->where('id', $id)->update(['status' => 'PROCESSING', 'updated_at' => now()]);

        $status = $this->actingAs($this->officer)->postJson("/api/v1/documents/batch/{$id}/run")->assertOk()->json('data');
        $this->assertSame('PROCESSING', $status['status']);
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
        $this->artisan('documents:process-batch')->assertSuccessful();
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_running_a_batch_follows_the_same_visibility_as_its_status(): void
    {
        $id = $this->submit($this->students(1))->json('data.batch_id');
        $this->actingAs($this->issuer($this->branchB))->postJson("/api/v1/documents/batch/{$id}/run")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson("/api/v1/documents/batch/{$id}/run")->assertStatus(403);
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
        \App\Support\Modules\FeatureSwitch::set('official_documents', false);
        $this->actingAs($this->officer)->postJson("/api/v1/documents/batch/{$id}/run")->assertStatus(423);
    }

    public function test_a_batch_with_the_second_round_issues_second_round_documents(): void
    {
        $e = $this->approvedEnrollment(null, 'REGULAR', null, [], 'SECOND');
        $id = $this->submit([$e->student_id], null, ['round' => 'SECOND'])->assertStatus(202)->json('data.batch_id');
        $this->assertSame('SECOND', DocumentBatch::find($id)->request['round']);
        $this->artisan('documents:process-batch')->assertSuccessful();

        $status = $this->actingAs($this->officer)->getJson("/api/v1/documents/batch/{$id}")->json('data');
        $this->assertSame(1, $status['done']);
        $this->assertSame('SECOND', IssuedDocument::withoutGlobalScopes()->firstOrFail()->round);
    }

    public function test_an_invalid_round_is_422_and_an_omitted_round_keeps_the_default(): void
    {
        $this->submit($this->students(1), null, ['round' => 'THIRD'])->assertStatus(422);
        $id = $this->submit($this->students(1))->assertStatus(202)->json('data.batch_id');
        $this->assertNull(DocumentBatch::find($id)->request['round']);
        $this->artisan('documents:process-batch')->assertSuccessful();
        $this->assertSame('FIRST', IssuedDocument::withoutGlobalScopes()->firstOrFail()->round);
    }

    public function test_the_command_is_scheduled_every_minute(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('documents:process-batch')->assertSuccessful();
    }
}
