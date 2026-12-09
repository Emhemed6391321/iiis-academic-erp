<?php

namespace App\Services\AdminRequests\Handlers;

use App\Exceptions\DecisionBlockedException;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\StudentStatusHistory;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Registration\ComputerExemptionService;
use App\Services\Registration\CoreDataGuard;
use App\Services\Registration\RegistrationRequirementsRepository;

/**
 * US7 (T079): effect of a core-data change request, executed inside the decision transaction.
 *  APPROVED -> only the fields the decider approved (approved_fields, default all) are written; the identity is re-checked
 *              (FR-043); status history DATA_UPDATE; the computer exemption is re-derived (US8); CORE_DATA_CHANGED with old,
 *              new, reason, request number and approver. A refusal throws and rolls the decision back (request stays pending).
 *  REJECTED -> nothing changes; the branch notice carries the reason (written by the decision issuer).
 */
class CoreDataChangeHandler implements RequestHandler
{
    private const IDENTITY_FIELDS = ['national_id', 'administrative_number', 'passport_number'];

    public function __construct(
        private readonly AuditLedger $ledger,
        private readonly ComputerExemptionService $exemption,
        private readonly RegistrationRequirementsRepository $requirements,
    ) {
    }

    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        if ($decision->outcome !== 'APPROVED') {
            return;
        }

        $student = Student::withoutGlobalScopes()->find($request->student_id);
        if (! $student) {
            throw new DecisionBlockedException('STUDENT_NOT_FOUND', 'الطالب المرتبط بطلب التعديل لم يعد موجوداً.');
        }

        $changes = (array) (($request->payload ?? [])['changes'] ?? []);
        $approved = array_values(array_unique(array_filter(
            isset($input['approved_fields']) ? (array) $input['approved_fields'] : array_keys($changes)
        )));

        $notRequested = array_values(array_diff($approved, array_keys($changes)));
        if ($notRequested !== []) {
            throw new DecisionBlockedException('NOT_REQUESTED_FIELD', 'حقول غير واردة في الطلب: ' . implode('، ', $notRequested), ['fields' => $notRequested]);
        }

        $notCore = array_values(array_diff($approved, $this->requirements->coreFields()));
        if ($notCore !== []) {
            throw new DecisionBlockedException('NOT_CORE_FIELD', 'حقول ليست أساسية: ' . implode('، ', $notCore), ['fields' => $notCore]);
        }

        $values = [];
        $old = [];
        foreach ($approved as $field) {
            $values[$field] = $changes[$field]['new'] ?? null;
            $old[$field] = CoreDataGuard::display($field, $student->getAttribute($field));
        }

        // FR-043: identity uniqueness is checked again at execution, against every branch.
        foreach (self::IDENTITY_FIELDS as $field) {
            if (! array_key_exists($field, $values) || blank($values[$field])) {
                continue;
            }
            $taken = Student::withoutGlobalScopes()->where('id', '!=', $student->id)->where($field, $values[$field])->exists();
            if ($taken) {
                throw new DecisionBlockedException('DUPLICATE_IDENTITY', 'الهوية المطلوبة مسجّلة لطالب آخر؛ لم يُنفَّذ التعديل ويبقى الطلب معلّقاً.', ['field' => $field]);
            }
        }

        $student->forceFill($values)->save();

        // owner decision 2026-12-09: an approved change of level or enrollment type moves this year's enrollment with it;
        // a year with a final status throws, which rolls the decision back (the request stays pending)
        if (array_intersect(['current_study_year_id', 'study_type'], array_keys($values)) !== []) {
            try {
                app(\App\Services\Academic\EnrollmentLedger::class)->followStudent($student, 'تصحيح قيد العام بقرار الإدارة العامة (' . $request->request_no . ').', $actor->id);
            } catch (\App\Exceptions\Academic\EnrollmentLedgerException $e) {
                throw new DecisionBlockedException($e->errorCode, $e->getMessage());
            }
        }

        StudentStatusHistory::create([
            'student_id' => $student->id,
            'old_status' => $student->academic_status,
            'new_status' => $student->academic_status,
            'event_type' => 'DATA_UPDATE',
            'reason' => 'تعديل بيانات أساسية بقرار الإدارة العامة (' . $request->request_no . ').',
            'changed_by' => $actor->id,
            'event_date' => now(),
            'meta' => ['updated_fields' => array_keys($values), 'request_no' => $request->request_no],
        ]);

        $this->exemption->sync($student);

        $reason = (string) (($request->payload ?? [])['reason'] ?? $request->justification);
        $this->ledger->record(new AuditRecord(
            eventType: 'CORE_DATA_CHANGED',
            entityType: 'student',
            entityId: $student->id,
            old: $old,
            new: $values,
            reason: $reason,
            requestNo: $request->request_no,
            approverId: $actor->id,
            actorId: $actor->id,
            branchId: $student->branch_id !== null ? (int) $student->branch_id : null,
            description: "تعديل بيانات أساسية بالقرار {$decision->decision_number} على الطلب {$request->request_no}",
            payload: ['student_id' => $student->id, 'decision_number' => $decision->decision_number, 'fields' => array_keys($values)],
        ));
    }
}
