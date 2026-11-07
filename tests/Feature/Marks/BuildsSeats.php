<?php

namespace Tests\Feature\Marks;

use App\Models\Branch;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/** US6 helpers: module open, exam codes on the two fixture branches, named enrollments and the seat endpoints. */
trait BuildsSeats
{
    protected function seatWorld(bool $examCodes = true): void
    {
        $this->openMarksModule();
        if ($examCodes) {
            DB::table('branches')->where('id', $this->branchA->id)->update(['exam_center_code' => 201]);
            DB::table('branches')->where('id', $this->branchB->id)->update(['exam_center_code' => 202]);
        }
    }

    protected function named(Branch $branch, string $firstName, int $level = 1): StudentEnrollment
    {
        return $this->enrollmentFor($branch, 'REGULAR', $level, ['first_name' => $firstName]);
    }

    protected function seatOf(StudentEnrollment $e, string $scope = 'BRANCH'): ?string
    {
        return DB::table('seat_numbers')->where('enrollment_id', $e->id)->where('scope', $scope)->value('seat_number');
    }

    protected function generateSeats($user, int $level = 1, array $extra = [])
    {
        return $this->actingAs($user)->postJson('/api/v1/marks/seats/generate', $extra + ['year' => $this->yearId, 'level' => $this->level($level)->id]);
    }

    protected function seatAuditCount(): int
    {
        return DB::table('system_audit_trails')->where('event_type', 'SEAT_ISSUED')->count();
    }
}
