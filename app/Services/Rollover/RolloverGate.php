<?php

namespace App\Services\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;

/**
 * FR-036 / SC-009: no movement on a student (edit, transfer, enrollment-type change, new change request) while the record of
 * the student's last enrollment has not been rolled over into the current year.
 *
 *  - Inert while the results_rollover module is closed (the live system behaves exactly as before the module is opened).
 *  - A student with no enrollment, or whose last enrollment is already in the current year (or later), is movable.
 *  - Terminal enrollments (graduated, withdrawn/discontinued, transferred) are ignored.
 *  - "Rolled over" = a rollover item of that enrollment is DONE, or the rollover decided there is nothing to do (DEFER / NONE).
 *  - A per-student exception is a numbered central decision (grantMovementException); a user holding rollover.override passes
 *    for any student and every such pass is audited (branch-level bypass).
 */
class RolloverGate
{
    public const MODULE = 'results_rollover';

    private const TERMINAL = ['GRADUATED', 'DISCONTINUED', 'TRANSFERRED'];

    private const EXCEPTION_SOURCE = 'rollover_movement_exception';

    public function __construct(
        private readonly AdministrativeRequestService $requests,
        private readonly AuditLedger $audit,
    ) {}

    /** @throws ResultsException 422 blocked */
    public function assertStudentMovable(Student $student, ?User $actor = null): void
    {
        $reason = $this->blockReason($student);
        if ($reason === null) {
            return;
        }
        if ($actor !== null && $actor->hasPermission('rollover.override')) {
            $this->audit->record(new AuditRecord(
                eventType: 'ROLLOVER_MOVEMENT_OVERRIDE', entityType: 'student', entityId: $student->id,
                new: ['override' => true], reason: 'تجاوز منع الحركة قبل الترحيل بصلاحية التجاوز', actorId: $actor->id, branchId: (int) $student->branch_id,
                description: 'تجاوز بوابة الترحيل لطالب لم يُرحَّل قيده',
            ), allowSystemActor: true);

            return;
        }

        throw new ResultsException($reason, 'blocked', 422, ['student' => [$reason]]);
    }

    public function isMovable(Student $student): bool
    {
        return $this->blockReason($student) === null;
    }

    /** Arabic reason the student cannot be moved, or null when movement is allowed. */
    public function blockReason(Student $student): ?string
    {
        if (! FeatureSwitch::isOpenForEveryone(self::MODULE)) {
            return null;
        }
        $current = AcademicYear::withoutGlobalScopes()->where('is_current', true)->orderByDesc('start_date')->first();
        if ($current === null) {
            return null;
        }

        $last = StudentEnrollment::withoutGlobalScopes()
            ->join('academic_years', 'academic_years.id', '=', 'student_enrollments.academic_year_id')
            ->where('student_enrollments.student_id', $student->id)->whereNull('student_enrollments.voided_at')->whereNull('student_enrollments.import_voided_at')
            ->orderByDesc('academic_years.start_date')->orderByDesc('student_enrollments.id')
            ->select('student_enrollments.*')->first();
        if ($last === null || (int) $last->academic_year_id === (int) $current->id) {
            return null;
        }
        $lastYear = AcademicYear::withoutGlobalScopes()->find($last->academic_year_id);
        if ($lastYear === null || $lastYear->start_date >= $current->start_date || in_array($last->annual_status, self::TERMINAL, true)) {
            return null;
        }

        $item = RolloverItem::withoutGlobalScopes()->where('source_enrollment_id', $last->id)
            ->whereIn('run_id', RolloverRun::withoutGlobalScopes()->whereNotIn('status', [RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED])->select('id'))
            ->first();
        if ($item !== null && ($item->status === RolloverItem::STATUS_DONE || in_array($item->outcome, [RolloverItem::OUTCOME_DEFER, RolloverItem::OUTCOME_NONE], true))) {
            return null;
        }
        if ($this->hasException($student)) {
            return null;
        }

        return 'لا يمكن إجراء حركة على الطالب قبل اكتمال ترحيل قيده من العام السابق.';
    }

    /** A numbered central decision that lets ONE student be moved before their record is rolled over. */
    public function grantMovementException(Student $student, User $approver, string $reason): AdministrativeDecision
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw new ResultsException('سبب الاستثناء مطلوب (5 أحرف على الأقل).', 'validation', 422, ['reason' => ['سبب الاستثناء مطلوب (5 أحرف على الأقل).']]);
        }

        return DB::transaction(function () use ($student, $approver, $reason): AdministrativeDecision {
            $existing = $this->exceptionRequest($student);
            if ($existing !== null) {
                return AdministrativeDecision::query()->where('request_id', $existing->id)->orderBy('id')->firstOrFail(); // one exception per student, idempotent
            }
            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, $student, AdministrativeRequestService::OUTCOME_APPROVED, $approver, $reason, [
                'justification' => $reason,
                'payload' => ['kind' => 'ROLLOVER_MOVEMENT_EXCEPTION', 'student_id' => $student->id],
                'source_type' => self::EXCEPTION_SOURCE, 'source_id' => $student->id,
            ]);
            $this->audit->record(new AuditRecord(
                eventType: 'ROLLOVER_MOVEMENT_OVERRIDE', entityType: 'student', entityId: $student->id,
                new: ['decision_number' => $decision->decision_number], reason: $reason, requestNo: $decision->decision_number,
                approverId: $approver->id, actorId: $approver->id, branchId: (int) $student->branch_id,
                description: "استثناء حركة طالب قبل الترحيل بالقرار {$decision->decision_number}",
            ));

            return $decision;
        });
    }

    private function hasException(Student $student): bool
    {
        return $this->exceptionRequest($student) !== null;
    }

    private function exceptionRequest(Student $student): ?AdministrativeRequest
    {
        return AdministrativeRequest::withoutGlobalScopes()
            ->where('request_type', AdministrativeRequest::TYPE_RESULTS_APPROVAL)
            ->where('student_id', $student->id)->where('source_type', self::EXCEPTION_SOURCE)
            ->where('status', AdministrativeRequest::STATUS_APPROVED)->orderBy('id')->first();
    }
}
