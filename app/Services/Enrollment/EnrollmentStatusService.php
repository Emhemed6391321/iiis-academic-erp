<?php

namespace App\Services\Enrollment;

use App\Exceptions\Academic\EnrollmentLedgerException;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentStatusHistory;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Rollover\RolloverGate;
use Illuminate\Support\Facades\DB;

/**
 * Manual change of the annual status of ONE enrollment by the head of the studies and exams office (permission
 * enrollments.change_status), with a written reason. The write goes through EnrollmentLedger::changeStatus, which stores the
 * status-change row and the hash-chained audit entry (old value, new value, reason, user) in the same transaction.
 *
 * It never contradicts a computed result: outcome statuses (promoted, held back, failed, graduated) are written by the results
 * engine and the rollover only, so they are neither a source nor a target here; and an enrollment that already has a computed
 * result, sits in an approved or announced release, belongs to a rollover item, or has a follow-up enrollment is refused.
 */
class EnrollmentStatusService
{
    /** Statuses the office head may set by hand. */
    public const TARGETS = ['ENROLLED', 'SUSPENDED', 'DISCONTINUED'];

    /** Statuses the office head may change away from. */
    public const SOURCES = ['ENROLLED', 'SUSPENDED', 'DISCONTINUED'];

    private const LABELS = [
        'ENROLLED' => 'مقيد', 'PROVISIONAL' => 'قيد مؤقت', 'SUSPENDED' => 'موقوف', 'DISCONTINUED' => 'منقطع', 'TRANSFERRED' => 'منقول',
        'PROMOTED' => 'منقول للمستوى التالي', 'HELD_BACK' => 'معاد', 'FAILED' => 'راسب', 'GRADUATED' => 'متخرج',
    ];

    public function __construct(
        private readonly EnrollmentLedger $ledger,
        private readonly RolloverGate $gate,
    ) {}

    public static function label(?string $code): string
    {
        return self::LABELS[$code] ?? '-';
    }

    /** @return array<string, string> the statuses that can be chosen, code => Arabic label */
    public static function targets(): array
    {
        return array_intersect_key(self::LABELS, array_flip(self::TARGETS));
    }

    /**
     * @throws ResultsException
     */
    public function change(User $user, StudentEnrollment $enrollment, string $to, string $reason, string $origin = 'تغيير يدوي من مكتب الدراسة والامتحانات'): StudentEnrollment
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < (int) config('audit.min_reason_length', 5)) {
            throw $this->refuse('reason', 'سبب التغيير مطلوب (5 أحرف على الأقل).', 'validation');
        }
        if (! in_array($to, self::TARGETS, true)) {
            throw $this->refuse('status', 'الحالة المطلوبة لا تُضبط يدوياً.', 'validation');
        }

        return DB::transaction(function () use ($user, $enrollment, $to, $reason, $origin): StudentEnrollment {
            $fresh = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
            $this->assertChangeable($user, $fresh, $to);

            try {
                $changed = $this->ledger->changeStatus($fresh, $to, $origin . ': ' . $reason, $user->id);
                $this->matchStudent($user, $changed, $to, $reason);

                return $changed;
            } catch (EnrollmentLedgerException $e) {
                throw $this->refuse('status', $e->getMessage(), 'state_conflict', 409);
            }
        });
    }

    /**
     * An interruption decided by hand, and the return from it, is also the student's own status, so the file, the lists and the
     * counts say the same whichever screen it came from. Only the newest year decides; a file that already says it is left alone.
     */
    public function matchStudent(User $user, StudentEnrollment $e, string $to, string $reason): void
    {
        $student = Student::withoutGlobalScopes()->findOrFail($e->student_id);
        $old = (string) $student->academic_status;
        $new = match (true) {
            $to === 'DISCONTINUED' && in_array($old, ['ENROLLED_ACTIVE', 'SUSPENDED'], true) => 'DISCONTINUED',
            $to !== 'DISCONTINUED' && $old === 'DISCONTINUED' => $to === 'SUSPENDED' ? 'SUSPENDED' : 'ENROLLED_ACTIVE',
            $to === 'ENROLLED' && $old === 'SUSPENDED' && $this->suspendedHere((int) $student->id) => 'ENROLLED_ACTIVE',
            default => $old,
        };
        if ($new === $old || $this->ledger->currentRow((int) $student->id)?->id !== $e->id) {
            return;
        }
        $student->update(['academic_status' => $new]);
        StudentStatusHistory::create([
            'student_id' => $student->id, 'event_type' => $new === 'DISCONTINUED' ? 'DISCONTINUED' : 'STATUS_CHANGE',
            'old_status' => $old, 'new_status' => $new, 'reason' => $reason, 'changed_by' => $user->id, 'event_date' => now(),
        ]);
    }

    /**
     * Only matchStudent turns DISCONTINUED into SUSPENDED: the student-file screen forbids that step and the requests flow refuses
     * to pause a discontinued student. So a suspension whose last status step is this one is ours to lift; any other is real.
     */
    private function suspendedHere(int $studentId): bool
    {
        $last = StudentStatusHistory::query()->where('student_id', $studentId)->whereIn('new_status', array_keys(Student::ENROLLMENT_STATUS_LABELS))
            ->whereColumn('new_status', '!=', 'old_status')->orderByDesc('id')->first();

        return $last !== null && $last->event_type === 'STATUS_CHANGE' && $last->old_status === 'DISCONTINUED' && $last->new_status === 'SUSPENDED';
    }

    /** Arabic reason this enrollment cannot be changed by hand, or null when it can. */
    public function blockReason(User $user, StudentEnrollment $e): ?string
    {
        try {
            $this->assertChangeable($user, $e, null);
        } catch (ResultsException $ex) {
            return $ex->getMessage();
        }

        return null;
    }

    /** @throws ResultsException */
    private function assertChangeable(User $user, StudentEnrollment $e, ?string $to): void
    {
        if ($e->isVoided()) {
            throw $this->refuse('enrollment_id', 'القيد ملغى ولا تتغير حالته.', 'state_conflict', 409);
        }
        if ($to !== null && $e->annual_status === $to) {
            throw $this->refuse('status', 'الحالة المطلوبة هي الحالة الحالية.', 'state_conflict', 409);
        }
        if (! in_array($e->annual_status, self::SOURCES, true)) {
            throw $this->refuse('enrollment_id', 'حالة هذا القيد (' . self::label($e->annual_status) . ') تنتج عن النتيجة أو الترحيل أو النقل ولا تُغيَّر من هنا.', 'state_conflict', 409);
        }

        $year = AcademicYear::withoutGlobalScopes()->find($e->academic_year_id);
        if ($year !== null && $year->lifecycle === AcademicYear::LIFECYCLE_CLOSED) {
            throw $this->refuse('enrollment_id', 'العام الدراسي مغلق؛ لا تتغير حالة قيد فيه.', 'year_closed');
        }

        $student = Student::withoutGlobalScopes()->findOrFail($e->student_id);
        $this->gate->assertStudentMovable($student, $user);

        if (EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->exists()) {
            throw $this->refuse('enrollment_id', 'للقيد نتيجة محسوبة؛ لا تُغيَّر حالته من هنا حتى لا تتعارض مع النتيجة.', 'has_result');
        }
        if (ResultRelease::withoutGlobalScopes()->where('branch_id', $e->branch_id)->where('academic_year_id', $e->academic_year_id)
            ->whereIn('state', [ResultRelease::STATE_CENTRAL_APPROVED, ResultRelease::STATE_ANNOUNCED])->exists()) {
            throw $this->refuse('enrollment_id', 'نتائج هذا الفرع في هذا العام معتمدة أو معلنة؛ لا تتغير حالة قيد فيها.', 'results_frozen');
        }

        $inRollover = RolloverItem::withoutGlobalScopes()->where('source_enrollment_id', $e->id)
            ->whereIn('status', [RolloverItem::STATUS_PENDING, RolloverItem::STATUS_DONE])
            ->whereIn('run_id', RolloverRun::withoutGlobalScopes()->whereNotIn('status', [RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED])->select('id'))
            ->exists();
        $hasFollowUp = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $e->id)->whereNull('voided_at')->exists();
        if ($inRollover || $hasFollowUp) {
            throw $this->refuse('enrollment_id', 'القيد داخل الترحيل السنوي أو له قيد تالٍ؛ لا تتغير حالته من هنا.', 'rollover');
        }

        if (EnrollmentChangeRequest::withoutGlobalScopes()->where('enrollment_id', $e->id)
            ->whereIn('status', [EnrollmentChangeRequest::STATUS_PENDING_HQ, EnrollmentChangeRequest::STATUS_APPROVED])->exists()) {
            throw $this->refuse('enrollment_id', 'يوجد طلب تغيير قيد مفتوح لهذا القيد؛ يُنفَّذ أو يُلغى أولاً.', 'open_request');
        }
    }

    private function refuse(string $field, string $message, string $code, int $status = 422): ResultsException
    {
        return new ResultsException($message, $code, $status, [$field => [$message]]);
    }
}
