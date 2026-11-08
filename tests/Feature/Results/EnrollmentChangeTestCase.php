<?php

namespace Tests\Feature\Results;

use App\Models\AcademicYear;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Rollover\RolloverTestCase;

/**
 * Feature 005 US5/US6 fixtures. Year A ($this->yearId, the current year) and year B ($this->yearBId) both publish: two failed years tolerated
 * for REGULAR, ONE exceptional year (then CONVERT_TO_INTISAB), and a 30-day suspension window. Year A keeps Intisab minimum age 22 and
 * year B 19 (policyA / policyB) so the target-year rule can be told apart.
 */
abstract class EnrollmentChangeTestCase extends RolloverTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function withRepeatLimit(array $raw): array
    {
        $raw = parent::withRepeatLimit($raw);
        $raw['policy']['repeat']['exceptional_year'] = ['enabled' => true, 'count' => 1, 'then' => 'CONVERT_TO_INTISAB'];
        $raw['policy']['enrollment_changes'] = ['suspension_window_days' => 30];

        return $raw;
    }

    protected function manager(?\App\Models\Branch $branch = null): User
    {
        return $this->resultsUser('branch_manager', $branch ?? $this->branchA);
    }

    protected function officer(?\App\Models\Branch $branch = null): User
    {
        return $this->resultsUser('branch_exams_officer', $branch ?? $this->branchA);
    }

    /** A user outside the branch scope that holds exactly these permissions. */
    protected function central(array $codes): User
    {
        return $this->userWithPermissions($codes, null, 'GLOBAL_SCOPE');
    }

    protected function yearStart(?int $yearId = null): Carbon
    {
        return Carbon::parse(AcademicYear::findOrFail($yearId ?? $this->yearId)->start_date)->startOfDay();
    }

    /** @param array<string, mixed> $extra */
    protected function submit(string $type, StudentEnrollment $e, array $extra = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->manager())->postJson('/api/v1/enrollment-changes', $extra + [
            'type' => $type, 'enrollment_id' => $e->id, 'reason' => 'عذر مقبول قدمه ولي الأمر للفرع',
        ]);
    }

    protected function decideChange(int $id, string $outcome = 'APPROVED', ?User $by = null, ?string $notes = 'تمت دراسة الطلب'): TestResponse
    {
        return $this->actingAs($by ?? $this->superAdmin())->postJson("/api/v1/enrollment-changes/{$id}/decide", ['outcome' => $outcome, 'notes' => $notes]);
    }

    protected function applyChange(int $id, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->officer())->postJson("/api/v1/enrollment-changes/{$id}/apply");
    }

    protected function change(int $id): EnrollmentChangeRequest
    {
        return EnrollmentChangeRequest::withoutGlobalScopes()->findOrFail($id);
    }

    /** Submit + approve one request; returns its id. @param array<string, mixed> $extra */
    protected function approved(string $type, StudentEnrollment $e, array $extra = []): int
    {
        $id = (int) $this->submit($type, $e, $extra)->assertStatus(201)->json('data.id');
        $this->decideChange($id)->assertOk();

        return $id;
    }

    /** A REGULAR enrollment of year A that failed a second year in a row (the exceptional-year case). */
    protected function failedTwice(): StudentEnrollment
    {
        return $this->enrolledAfter(['REPEAT'], 'REPEAT');
    }

    /** Year A enrollment with no result yet (a student at the beginning of the year). */
    protected function fresh(string $type = 'REGULAR', int $level = 1): StudentEnrollment
    {
        return $this->enrollIn($this->yearId, $this->branchA, $type, $level);
    }
}
