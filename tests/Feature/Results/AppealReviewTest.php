<?php

namespace Tests\Feature\Results;

use App\Models\Marks\Mark;
use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * T056: the branch review (three-way comparison per subject), the content-validated report in the private vault, the statuses
 * FILED -> UNDER_REVIEW -> ESCALATED -> DECIDED without skipping, and the appeals.review / appeals.decide separation.
 */
class AppealReviewTest extends ResultsTestCase
{
    use BuildsAppeals;

    /** @return array{0: int, 1: int, 2: \App\Models\StudentEnrollment} */
    private function filed(): array
    {
        $s = $this->announcedWorld();
        $subject = $this->failedSubjects($s['fail1'])[0];
        $id = (int) $this->file($s['fail1'], [$subject])->assertStatus(201)->json('data.id');

        return [$id, $subject, $s['fail1']];
    }

    private function row(int $subject, array $extra = []): array
    {
        return $extra + ['subject_id' => $subject, 'inside_paper_value' => 12.5, 'outside_paper_value' => 12.5, 'teacher_sheet_value' => 12.5, 'review_outcome' => 'CONFIRMED'];
    }

    private function examMarkOf(\App\Models\StudentEnrollment $e, int $subjectId): Mark
    {
        return Mark::withoutGlobalScopes()->where('enrollment_id', $e->id)
            ->whereIn('mark_sheet_id', \App\Models\Marks\MarkSheet::withoutGlobalScopes()->where('subject_id', $subjectId)->where('period_key', 'S2_EXAM')->where('round', 'FIRST')->select('id'))->firstOrFail();
    }

    public function test_the_review_records_the_three_values_and_compares_them(): void
    {
        [$id, $subject, $e] = $this->filed();
        $mark = $this->examMarkOf($e, $subject);

        $this->review($id, [$this->row($subject, ['review_outcome' => 'CORRECTION', 'mark_id' => $mark->id, 'corrected_value' => 12.5])])->assertStatus(422); // whole marks only
        $r = $this->review($id, [$this->row($subject, ['inside_paper_value' => 10, 'outside_paper_value' => 12, 'teacher_sheet_value' => (float) $mark->raw_value, 'review_outcome' => 'CORRECTION', 'mark_id' => $mark->id, 'corrected_value' => floor((float) $mark->raw_value) + 1])])->assertOk();

        $this->assertSame('UNDER_REVIEW', $r->json('data.status'));
        $line = $r->json('data.subjects.0');
        $this->assertSame($subject, $line['subject_id']);
        $this->assertFalse($line['inside_vs_outside_match']);
        $this->assertFalse($line['system_vs_paper_match']);   // system value (the cell) vs the paper it was typed from
        $this->assertTrue($line['system_vs_teacher_match']);
        $this->assertNotEmpty($line['review_outcome_label']);
        $stored = AppealSubject::where('appeal_id', $id)->firstOrFail();
        $this->assertEquals((float) $mark->raw_value, (float) $stored->recorded_mark_snapshot);
        $this->assertSame('CORRECTION', $stored->review_outcome);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEAL_REVIEWED')->count());
    }

    public function test_a_correction_needs_a_cell_and_a_value_of_the_same_student_and_subject(): void
    {
        [$id, $subject, $e] = $this->filed();
        $mark = $this->examMarkOf($e, $subject);
        $other = Mark::withoutGlobalScopes()->where('enrollment_id', '!=', $e->id)->firstOrFail();

        $this->review($id, [$this->row($subject, ['review_outcome' => 'CORRECTION'])])->assertStatus(422);
        $this->review($id, [$this->row($subject, ['review_outcome' => 'CORRECTION', 'mark_id' => $mark->id])])->assertStatus(422);
        $this->review($id, [$this->row($subject, ['review_outcome' => 'CORRECTION', 'mark_id' => $other->id, 'corrected_value' => 20])])->assertStatus(422);
        $this->review($id, [$this->row(999999)])->assertStatus(422);
        $this->assertSame('FILED', $this->appealRow($id)->status);
    }

    public function test_the_report_goes_to_the_private_vault_and_escalates(): void
    {
        Storage::fake('local');
        [$id, $subject] = $this->filed();

        $this->submitReport($id)->assertStatus(409); // nothing reviewed yet: no skipping
        $this->review($id, [$this->row($subject)])->assertOk();
        $r = $this->submitReport($id)->assertOk();

        $this->assertSame('ESCALATED', $r->json('data.status'));
        $appeal = $this->appealRow($id);
        $this->assertNotNull($appeal->report_file_path);
        $this->assertStringStartsWith('secure_vault/', $appeal->report_file_path);
        Storage::disk('local')->assertExists($appeal->report_file_path);
        $this->assertStringNotContainsString('%PDF', Storage::disk('local')->get($appeal->report_file_path), 'encrypted at rest');
        $this->assertSame('تقرير الفرع المفصل عن مراجعة الطعن', $appeal->branch_report);
        $this->assertStringNotContainsString($appeal->report_file_path, json_encode($r->json()), 'the vault path is never exposed');

        // the review is closed once escalated
        $this->review($id, [$this->row($subject)])->assertStatus(409);
    }

    public function test_a_report_that_is_not_a_real_document_is_refused(): void
    {
        Storage::fake('local');
        [$id, $subject] = $this->filed();
        $this->review($id, [$this->row($subject)])->assertOk();

        $fake = \Illuminate\Http\UploadedFile::fake()->createWithContent('report.pdf', 'MZ this is an executable pretending to be a pdf');
        $this->submitReport($id, null, $fake)->assertStatus(422);
        $this->assertSame('UNDER_REVIEW', $this->appealRow($id)->status);
        $this->assertNull($this->appealRow($id)->report_file_path);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->actingAs($this->reviewer())->postJson("/api/v1/appeals/{$id}/submit-report", ['branch_report' => 'بلا ملف'])->assertStatus(422);
    }

    public function test_the_statuses_move_forward_only_and_decide_needs_escalation(): void
    {
        Storage::fake('local');
        [$id, $subject] = $this->filed();

        $this->decide($id)->assertStatus(409);                      // FILED
        $this->review($id, [$this->row($subject)])->assertOk();
        $this->decide($id)->assertStatus(409);                      // UNDER_REVIEW
        $this->submitReport($id)->assertOk();
        $this->decide($id)->assertOk();                             // ESCALATED
        $this->assertSame('DECIDED', $this->appealRow($id)->status);
        $this->decide($id)->assertStatus(409);                      // not twice
        $this->review($id, [$this->row($subject)])->assertStatus(409);
        $this->submitReport($id)->assertStatus(409);
    }

    public function test_a_confirmed_decision_closes_the_appeal_and_frees_the_slot(): void
    {
        Storage::fake('local');
        [$id, $subject, $e] = $this->filed();
        $this->review($id, [$this->row($subject)])->assertOk();
        $this->submitReport($id)->assertOk();

        $r = $this->decide($id, 'CONFIRMED')->assertOk();

        $appeal = $this->appealRow($id);
        $this->assertSame('DECIDED', $appeal->status);
        $this->assertNull($appeal->open_key);
        $this->assertNotNull($appeal->decided_by);
        $this->assertSame('قرار اللجنة بعد دراسة التقرير', $appeal->decision_notes);
        $this->assertSame('CONFIRMED', AppealSubject::where('appeal_id', $id)->value('review_outcome'));
        $this->assertNull(AppealSubject::where('appeal_id', $id)->value('unlock_request_id'));
        $this->assertSame(0, \App\Models\Marks\UnlockRequest::withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEAL_DECIDED')->count());
        $this->assertNotEmpty($r->json('data.status_label'));
        // a new appeal on the same round is possible again
        $this->file($e, [$subject])->assertStatus(201);
    }

    public function test_review_and_decide_are_separate_permissions(): void
    {
        Storage::fake('local');
        [$id, $subject] = $this->filed();
        $filerOnly = $this->userWithPermissions(['appeals.file', 'results.view'], $this->branchA);
        $reviewOnly = $this->userWithPermissions(['appeals.review'], $this->branchA);
        $deciderOnly = $this->userWithPermissions(['appeals.decide'], null, 'GLOBAL_SCOPE');

        $this->review($id, [$this->row($subject)], $filerOnly)->assertForbidden();
        $this->review($id, [$this->row($subject)], $deciderOnly)->assertForbidden();
        $this->review($id, [$this->row($subject)], $reviewOnly)->assertOk();
        $this->submitReport($id, $filerOnly)->assertForbidden();
        $this->submitReport($id, $reviewOnly)->assertOk();
        $this->decide($id, 'CONFIRMED', $reviewOnly)->assertForbidden();
        $this->decide($id, 'CONFIRMED', $filerOnly)->assertForbidden();
        $this->decide($id, 'CONFIRMED', $deciderOnly)->assertOk();
    }

    public function test_an_escalated_appeal_reaches_the_central_board_and_its_report_is_readable_only_by_staff(): void
    {
        Storage::fake('local');
        [$id, $subject] = $this->filed();
        $this->review($id, [$this->row($subject)])->assertOk();
        $this->submitReport($id)->assertOk();

        $rows = $this->actingAs($this->director())->getJson('/api/v1/appeals?status=ESCALATED')->assertOk()->json('data.rows');
        $this->assertSame([$id], array_column($rows, 'id'));
        $this->assertSame('ESCALATED', $rows[0]['status']);
        $this->assertTrue($rows[0]['has_report']);

        $report = $this->actingAs($this->director())->get("/api/v1/appeals/{$id}/report");
        $report->assertOk();
        $this->assertStringStartsWith('%PDF', $report->getContent());
        $this->actingAs($this->userWithPermissions(['results.view'], $this->branchA))->get("/api/v1/appeals/{$id}/report")->assertForbidden();
    }

    public function test_the_listing_filters_by_status_and_hides_nothing_from_the_owner_branch(): void
    {
        [$id] = $this->filed();
        $rows = $this->actingAs($this->filer())->getJson('/api/v1/appeals')->assertOk()->json('data.rows');
        $this->assertSame([$id], array_column($rows, 'id'));
        $this->assertSame([], $this->actingAs($this->filer())->getJson('/api/v1/appeals?status=DECIDED')->assertOk()->json('data.rows'));
        $this->assertSame($id, $this->actingAs($this->filer())->getJson("/api/v1/appeals/{$id}")->assertOk()->json('data.id'));
        $this->assertInstanceOf(Appeal::class, $this->appealRow($id));
    }
}
