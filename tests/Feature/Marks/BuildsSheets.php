<?php

namespace Tests\Feature\Marks;

use App\Models\Branch;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** US1 helpers: opens the module, publishes the golden rules, opens periods and creates sheets through the real API. */
trait BuildsSheets
{
    protected function openMarksModule(): void
    {
        $this->actingAs($this->superAdmin())
            ->putJson('/api/v1/system/feature-switches/marks_entry', ['open' => true, 'reason' => 'اختبار وحدة الدرجات'])
            ->assertOk();
    }

    /** Module open + published rules + the periods used by the tests open for everybody. */
    protected function readyMarks(array $periods = ['S1_EXAM', 'S2_EXAM', 'S1_COURSEWORK', 'P1_COURSEWORK', 'DIPLOMA_FINAL']): void
    {
        $this->publishRules();
        $this->openMarksModule();
        foreach ($periods as $p) {
            $this->openPeriod($p);
        }
    }

    protected function subjectByCode(int $officialCode): int
    {
        return (int) DB::table('subjects')->where('official_code', $officialCode)->value('id');
    }

    /** @return array<string, mixed> */
    protected function sheetPayload(string $period = 'S1_EXAM', int $level = 1, int $subjectCode = 1101, array $extra = []): array
    {
        return $extra + [
            'academic_year_id' => $this->yearId,
            'study_level_id' => $this->level($level)->id,
            'subject_id' => $this->subjectByCode($subjectCode),
            'period_key' => $period,
            'round' => 'FIRST',
        ];
    }

    protected function createSheet(User $user, array $payload): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/marks/sheets', $payload);
    }

    protected function sheetFor(User $user, array $payload): MarkSheet
    {
        $r = $this->createSheet($user, $payload);
        $this->assertContains($r->status(), [200, 201], $r->getContent());

        return MarkSheet::withoutGlobalScopes()->findOrFail($r->json('data.id'));
    }

    /** @return array<int, array{mark_id:int, version:int}> */
    protected function markRows(MarkSheet $sheet): array
    {
        return DB::table('marks')->where('mark_sheet_id', $sheet->id)->orderBy('id')->get()
            ->map(fn ($m) => ['mark_id' => $m->id, 'version' => $m->version])->all();
    }

    protected function voidEnrollment(StudentEnrollment $e): void
    {
        DB::table('student_enrollments')->where('id', $e->id)->update(['voided_at' => now()]);
    }

    protected function otherBranchManager(): User
    {
        return $this->branchUser('branch_manager', $this->branchB);
    }

    protected function ownBranch(): Branch
    {
        return $this->branchA;
    }
}
