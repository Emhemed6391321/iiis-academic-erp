<?php

namespace Tests\Feature\Results;

use App\Models\Branch;
use App\Models\Results\Appeal;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Results\ReleaseService;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/** Fixtures of the appeal tests (US4): an announced round with failing students, filing / review / report / decide helpers. */
trait BuildsAppeals
{
    use BuildsRounds;

    /** Request -> central approval -> announcement through the real service. */
    protected function announce(Branch $branch, int $yearId, string $round = 'FIRST'): ResultRelease
    {
        $releases = app(ReleaseService::class);
        $manager = $this->resultsUser('branch_manager', $branch);
        $release = $releases->request($manager, $branch->id, $yearId, $round);
        $release = $releases->approveCentral($this->director(), $release, 'اعتماد النتائج لاختبار الطعون');

        return $releases->announce($manager, $release);
    }

    /** A callable preset failing every subject. */
    protected function failEverything(): callable
    {
        return fn (int $code, string $field, float $cap) => round($cap * 0.2, 2);
    }

    /** @return int[] ids of the subjects the enrollment failed in the round */
    protected function failedSubjects(StudentEnrollment $e, string $round = 'FIRST'): array
    {
        return SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', $round)->where('outcome', 'FAIL')->orderBy('subject_id')->pluck('subject_id')->map(fn ($i) => (int) $i)->all();
    }

    /** @return int[] ids of the subjects the enrollment passed in the round */
    protected function passedSubjects(StudentEnrollment $e, string $round = 'FIRST'): array
    {
        return SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', $round)->where('outcome', 'PASS')->orderBy('subject_id')->pluck('subject_id')->map(fn ($i) => (int) $i)->all();
    }

    /** Branch A announced for year A: [fail1 student, failAll student, pass student]. @return array<string, StudentEnrollment> */
    protected function announcedWorld(): array
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $students = $this->firstRound($this->branchA, ['fail1' => 'fail1', 'failAll' => $this->failEverything(), 'pass' => 'pass']);
        $this->announce($this->branchA, $this->yearId);

        return $students;
    }

    protected function filer(?Branch $branch = null): User
    {
        return $this->resultsUser('branch_manager', $branch ?? $this->branchA);
    }

    protected function reviewer(?Branch $branch = null): User
    {
        return $this->resultsUser('branch_exams_officer', $branch ?? $this->branchA);
    }

    protected function file(StudentEnrollment $e, array $subjectIds, string $round = 'FIRST', ?User $user = null, ?string $reason = 'الطالب يطلب إعادة تدقيق ورقة الإجابة'): TestResponse
    {
        return $this->actingAs($user ?? $this->filer())->postJson('/api/v1/appeals', array_filter([
            'enrollment_id' => $e->id, 'round' => $round, 'subject_ids' => $subjectIds, 'reason' => $reason,
        ], fn ($v) => $v !== null));
    }

    protected function appealRow(int $id): Appeal
    {
        return Appeal::withoutGlobalScopes()->findOrFail($id);
    }

    protected function pdf(string $name = 'report.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<< /Root 1 0 R >>\n%%EOF\n");
    }

    /** @param  array<int, array<string, mixed>>  $subjects */
    protected function review(int $appealId, array $subjects, ?User $user = null, string $notes = 'تمت مراجعة أوراق الإجابة وكشف المدرس'): TestResponse
    {
        return $this->actingAs($user ?? $this->reviewer())->putJson("/api/v1/appeals/{$appealId}/review", ['subjects' => $subjects, 'notes' => $notes]);
    }

    protected function submitReport(int $appealId, ?User $user = null, ?UploadedFile $file = null): TestResponse
    {
        return $this->actingAs($user ?? $this->reviewer())->post("/api/v1/appeals/{$appealId}/submit-report", [
            'report' => $file ?? $this->pdf(), 'branch_report' => 'تقرير الفرع المفصل عن مراجعة الطعن',
        ], ['Accept' => 'application/json']);
    }

    protected function decide(int $appealId, string $decision = 'CONFIRMED', ?User $user = null, string $notes = 'قرار اللجنة بعد دراسة التقرير'): TestResponse
    {
        return $this->actingAs($user ?? $this->director())->postJson("/api/v1/appeals/{$appealId}/decide", ['decision' => $decision, 'notes' => $notes]);
    }

    /** Files an appeal on one failed subject and takes it to ESCALATED. @return array{0:int,1:int} appeal id, subject id */
    protected function escalatedAppeal(StudentEnrollment $e, string $outcome = 'CONFIRMED', ?int $markId = null, ?string $corrected = null): array
    {
        $subject = $this->failedSubjects($e)[0];
        $id = (int) $this->file($e, [$subject])->assertStatus(201)->json('data.id');
        $row = ['subject_id' => $subject, 'inside_paper_value' => 10, 'outside_paper_value' => 10, 'teacher_sheet_value' => 10, 'review_outcome' => $outcome];
        if ($markId !== null) {
            $row += ['mark_id' => $markId, 'corrected_value' => $corrected];
        }
        $this->review($id, [$row])->assertOk();
        $this->submitReport($id)->assertOk();

        return [$id, $subject];
    }
}
