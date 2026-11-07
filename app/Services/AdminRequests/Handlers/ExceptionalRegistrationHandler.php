<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\Registration\RegistrationEnrollmentService;

/**
 * Effect of an exceptional registration decision (US3), executed inside the decision transaction:
 *  APPROVED -> the saved file is enrolled and numbered (RegistrationEnrollmentService); a blocker throws and rolls the decision back.
 *  REJECTED -> the file becomes REJECTED_REVISION and is kept with all its data and files (client decision C-6).
 * Requests that belong to no student (legacy typed-number requests) are decision-only; the decision is the deliverable.
 */
class ExceptionalRegistrationHandler implements RequestHandler
{
    public function __construct(private readonly RegistrationEnrollmentService $enrollment)
    {
    }

    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        if (! $request->student_id) {
            return;
        }

        $student = Student::withoutGlobalScopes()->find($request->student_id);
        if (! $student || $student->academic_status !== 'PENDING_HQ') {
            return;
        }

        if ($decision->outcome === 'APPROVED') {
            $this->enrollment->enroll($student, $actor, $decision->id);

            return;
        }

        $student->update([
            'academic_status' => 'REJECTED_REVISION',
            'notes' => 'سبب رفض الإدارة العامة: ' . (string) $decision->notes,
        ]);
    }
}
