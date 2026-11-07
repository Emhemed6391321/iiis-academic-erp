<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** US2 helpers: a branch A world with N students and two exam sheets (subjects 1101 and 1102), plus the entry calls. */
trait BuildsEntryModes
{
    /** @return array{0: User, 1: array<int, StudentEnrollment>, 2: MarkSheet, 3: MarkSheet} */
    protected function entryWorld(int $students = 2, array $periods = ['S1_EXAM', 'S2_EXAM', 'S1_COURSEWORK', 'P1_COURSEWORK', 'DIPLOMA_FINAL']): array
    {
        $this->readyMarks($periods);
        $enrollments = [];
        for ($i = 0; $i < $students; $i++) {
            $enrollments[] = $this->enrollmentFor($this->branchA);
        }
        $user = $this->branchUser('branch_manager');
        $one = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1101));
        $two = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1102));

        return [$user, $enrollments, $one, $two];
    }

    protected function markOf(MarkSheet $sheet, StudentEnrollment $e): Mark
    {
        return Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->firstOrFail();
    }

    protected function saveSheet(User $user, MarkSheet $sheet, array $cells, ?string $uuid = null): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => $uuid ?? (string) Str::uuid(), 'cells' => $cells]);
    }

    protected function saveByStudent(User $user, StudentEnrollment|int $enrollment, array $cells, ?string $uuid = null, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/marks/by-student', $extra + [
            'enrollment_id' => $enrollment instanceof StudentEnrollment ? $enrollment->id : $enrollment,
            'batch_uuid' => $uuid ?? (string) Str::uuid(),
            'cells' => $cells,
        ]);
    }

    protected function auditCount(): int
    {
        return DB::table('system_audit_trails')->count();
    }
}
