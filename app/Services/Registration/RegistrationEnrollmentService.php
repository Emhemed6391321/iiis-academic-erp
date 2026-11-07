<?php

namespace App\Services\Registration;

use App\Exceptions\RegistrationBlockedException;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicNumberGeneratorService;
use App\Services\StudentDocumentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The single place that turns a registration file into an official enrollment (extracted from StudentController::approveByHq).
 *
 * It re-checks the blockers (mandatory fields/documents readable in the vault), issues the academic number with a
 * collision-safe retry, and sets ENROLLED_ACTIVE + approver. It joins the caller's transaction (nested = savepoint) so a
 * request decision and its enrollment commit or roll back together.
 *
 * EXTENSION POINT: afterEnrollment() is the only hook. Feature 002's ComputerExemptionService::sync() and, later, 003's
 * EnrollmentLedger::createForRegistration() are called from there (one guarded call each) - no other code is added here.
 */
class RegistrationEnrollmentService
{
    public function __construct(
        private readonly AcademicNumberGeneratorService $numbers,
        private readonly StudentDocumentService $documents,
    ) {}

    /**
     * @param  ?int  $decisionId  the administrative decision this enrollment executes (null = direct HQ/branch approval)
     *
     * @throws RegistrationBlockedException when a mandatory field or document is missing
     */
    public function enroll(Student $student, User $actor, ?int $decisionId = null): Student
    {
        $blockers = $this->documents->approvalBlockers($student);
        if (array_filter($blockers)) {
            throw new RegistrationBlockedException($blockers);
        }

        return DB::transaction(function () use ($student, $actor, $decisionId) {
            $persist = function (?string $number) use ($student, $actor) {
                $student->update([
                    'academic_number' => $number ?? $student->academic_number,
                    'academic_status' => 'ENROLLED_ACTIVE',
                    'approved_by' => $actor->id,
                    'approved_at' => Carbon::now(),
                ]);

                return $student;
            };

            if (empty($student->academic_number)) {
                $this->numbers->issueFor($student, fn (string $number) => $persist($number));
            } else {
                $persist(null);
            }

            $this->afterEnrollment($student->fresh(), $actor, $decisionId);

            return $student->fresh();
        });
    }

    /** Single extension point (see class docblock). US8: the computer exemption is derived at enrolment. */
    protected function afterEnrollment(Student $student, User $actor, ?int $decisionId): void
    {
        app(\App\Services\Registration\ComputerExemptionService::class)->sync($student);

        // 003 US8 (K-9): the yearly enrollment-ledger row, in this same transaction. Guarded: a no-op while the table does not
        // exist. A student whose level/branch/year is unknown never blocks the registration - it becomes a review item and the
        // nightly enrollments:backfill reports it; any real failure propagates and rolls the registration back.
        if (\Illuminate\Support\Facades\Schema::hasTable('student_enrollments')) {
            $ledger = app(\App\Services\Academic\EnrollmentLedger::class);
            $missing = $ledger->missingData($student);
            if ($missing === []) {
                $ledger->createForRegistration($student);
            } else {
                $ledger->reportIncomplete($student, $missing, 'registration');
            }
        }
    }
}
