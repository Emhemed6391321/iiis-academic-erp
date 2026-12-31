<?php

namespace App\Services\Enrollment;

use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Results\Appeal;
use App\Models\Results\EnrollmentChangeRequest as Change;
use App\Models\Results\EnrollmentResult;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Results\ResultHistoryReader;
use App\Services\Results\TargetYearPolicy;
use App\Services\Rollover\RolloverGate;
use App\Services\Safety\SerialNumberAllocator;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enrollment changes that need the central administration (feature 005 US5 + US6): exceptional year, suspension, resume,
 * file withdrawal and the next-year enrollment-type change (REGULAR <-> INTISAB).
 *
 * Adapter over AdministrativeRequestService: every request is an administrative_requests row (REQ- number, decided centrally with
 * a numbered AD- decision) plus a domain row in enrollment_change_requests (EC- number). Lifecycle:
 *
 *   SUGGESTED (automatic type-change proposal) -> submit -> PENDING_HQ -> decide -> APPROVED -> apply -> APPLIED
 *                                                           PENDING_HQ -> REJECTED       any open -> CANCELLED
 *
 * Nothing changes in the ledger before apply (FR-025): submit and decide only write the two request rows. apply consumes the
 * approval once and then writes ONLY through EnrollmentLedger (createFollowUp / changeStatus); an old enrollment row is never
 * edited or deleted, and the type of a year is never rewritten (a type change is a new row of the next year).
 */
class EnrollmentChangeService
{
    /** enrollment change type -> administrative request type (config/admin_requests.php) */
    public const REQUEST_TYPE = [
        Change::TYPE_EXCEPTIONAL_YEAR => AdministrativeRequest::TYPE_EXCEPTIONAL_YEAR,
        Change::TYPE_SUSPENSION => AdministrativeRequest::TYPE_ENROLLMENT_SUSPENSION,
        Change::TYPE_RESUME => AdministrativeRequest::TYPE_ENROLLMENT_RESUME,
        Change::TYPE_WITHDRAWAL => AdministrativeRequest::TYPE_FILE_WITHDRAWAL,
        Change::TYPE_TYPE_CHANGE => AdministrativeRequest::TYPE_NEXT_YEAR_TYPE_CHANGE,
    ];

    public const SUSPEND_PERMISSION = 'enrollment_changes.apply_suspension';

    public function __construct(
        private readonly AdministrativeRequestService $requests,
        private readonly EnrollmentLedger $ledger,
        private readonly RolloverGate $gate,
        private readonly AuditLedger $audit,
        private readonly SerialNumberAllocator $allocator,
        private readonly TargetYearPolicy $policies,
        private readonly ResultHistoryReader $history,
        private readonly EnrollmentStatusService $statuses,
    ) {}

    // ------------------------------------------------------------------ submit

    /**
     * @param  array{reason:string, target_year_id?:?int, target_type?:?string, study_year_id?:?int, age_exception_note?:?string}  $input
     *
     * @throws ResultsException
     */
    public function submit(User $user, string $type, StudentEnrollment $enrollment, array $input): Change
    {
        if (! isset(self::REQUEST_TYPE[$type])) {
            throw $this->invalid('type', 'نوع الطلب غير معروف.');
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < (int) config('audit.min_reason_length', 5)) {
            throw $this->invalid('reason', 'سبب الطلب مطلوب (5 أحرف على الأقل).');
        }
        $student = Student::withoutGlobalScopes()->findOrFail($enrollment->student_id);

        return DB::transaction(function () use ($user, $type, $enrollment, $input, $reason, $student): Change {
            $this->gate->assertStudentMovable($student, $user);
            $this->assertNoOpenAppeal($enrollment);

            $suggested = Change::withoutGlobalScopes()->where('student_id', $student->id)->where('type', $type)
                ->where('status', Change::STATUS_SUGGESTED)->first();
            $open = Change::withoutGlobalScopes()->where('student_id', $student->id)->where('type', $type)
                ->whereIn('status', [Change::STATUS_PENDING_HQ, Change::STATUS_APPROVED])->exists();
            if ($open) {
                throw new ResultsException('يوجد طلب مفتوح من النوع نفسه لهذا الطالب؛ لا يُقدَّم طلب مكرر.', 'duplicate_open', 422, ['type' => ['يوجد طلب مفتوح من النوع نفسه لهذا الطالب.']]);
            }
            if ($type === Change::TYPE_SUSPENSION && Change::withoutGlobalScopes()->where('student_id', $student->id)->where('type', $type)
                ->whereNotIn('status', [Change::STATUS_REJECTED, Change::STATUS_CANCELLED])->exists()) {
                throw new ResultsException('أُوقف قيد هذا الطالب أو طُلب إيقافه من قبل؛ لا يُسمح بإيقاف ثانٍ.', 'suspension_once', 422, ['type' => ['لا يُسمح بإيقاف ثانٍ للطالب نفسه.']]);
            }
            if ($suggested !== null && (int) $suggested->enrollment_id !== (int) $enrollment->id) {
                throw new ResultsException('يوجد اقتراح مفتوح من النوع نفسه على قيد آخر لهذا الطالب؛ يُقدَّم الطلب عليه أو يُلغى الاقتراح أولاً.', 'duplicate_open', 422, ['type' => ['يوجد اقتراح مفتوح من النوع نفسه لهذا الطالب.']]);
            }

            $payload = $this->validated($type, $enrollment, $student, $input, $suggested);
            $payload['reason'] = $reason;

            try {
                $change = $suggested !== null
                    ? $this->submitSuggested($user, $suggested, $enrollment, $student, $reason, $payload)
                    : $this->create($user, $type, $enrollment, $student, $reason, $payload);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate') || str_contains($e->getMessage(), 'unique')) {
                    throw new ResultsException('يوجد طلب مفتوح من النوع نفسه لهذا الطالب؛ لا يُقدَّم طلب مكرر.', 'duplicate_open', 422, ['type' => ['يوجد طلب مفتوح من النوع نفسه لهذا الطالب.']]);
                }
                throw $e;
            }

            return $change->fresh();
        });
    }

    /** @param array<string, mixed> $payload */
    private function create(User $user, string $type, StudentEnrollment $enrollment, Student $student, string $reason, array $payload): Change
    {
        $adminRequest = $this->newAdministrativeRequest($user, $type, $enrollment, $student, $reason, $payload);

        $change = $this->allocator->issue('enrollment_change_requests', 'request_number', 'EC-' . Carbon::now()->format('Y') . '-', 6,
            fn (string $number) => Change::withoutGlobalScopes()->create([
                'request_number' => $number, 'branch_id' => $enrollment->branch_id, 'student_id' => $student->id, 'enrollment_id' => $enrollment->id,
                'type' => $type, 'origin' => Change::ORIGIN_MANUAL, 'status' => Change::STATUS_PENDING_HQ, 'payload' => $payload,
                'administrative_request_id' => $adminRequest->id, 'requested_by' => $user->id,
                'open_key' => $student->id . ':' . $type,
                'suspension_once_key' => $type === Change::TYPE_SUSPENSION ? $student->id : null,
            ]));

        $this->linkRequest($adminRequest, $change);
        $this->auditRequested($change, $user, $reason);

        return $change;
    }

    /** @param array<string, mixed> $payload */
    private function submitSuggested(User $user, Change $suggested, StudentEnrollment $enrollment, Student $student, string $reason, array $payload): Change
    {
        $adminRequest = $this->newAdministrativeRequest($user, $suggested->type, $enrollment, $student, $reason, $payload);
        $suggested->forceFill([
            'status' => Change::STATUS_PENDING_HQ, 'administrative_request_id' => $adminRequest->id, 'requested_by' => $user->id,
            'payload' => array_merge((array) $suggested->payload, $payload),
        ])->save();
        $this->linkRequest($adminRequest, $suggested);
        $this->auditRequested($suggested, $user, $reason);

        return $suggested;
    }

    /** @param array<string, mixed> $payload */
    private function newAdministrativeRequest(User $user, string $type, StudentEnrollment $enrollment, Student $student, string $reason, array $payload): AdministrativeRequest
    {
        return $this->allocator->issue('administrative_requests', 'request_no', 'REQ-' . Carbon::now()->format('Y') . '-', 6,
            fn (string $requestNo) => AdministrativeRequest::withoutGlobalScopes()->create([
                'request_no' => $requestNo, 'request_type' => self::REQUEST_TYPE[$type], 'status' => AdministrativeRequest::STATUS_PENDING,
                'branch_id' => $enrollment->branch_id, 'requested_by' => $user->id, 'subject_name' => (string) $student->full_name,
                'national_id' => $student->national_id, 'passport_number' => $student->passport_number, 'administrative_number' => $student->administrative_number,
                'student_id' => $student->id, 'study_year_id' => $enrollment->study_year_id, 'justification' => $reason,
                'payload' => ['enrollment_id' => $enrollment->id, 'change_type' => $type] + $payload,
            ]));
    }

    private function linkRequest(AdministrativeRequest $adminRequest, Change $change): void
    {
        $adminRequest->forceFill(['source_type' => 'enrollment_change_request', 'source_id' => $change->id, 'payload' => ($adminRequest->payload ?? []) + ['enrollment_change_id' => $change->id]])->save();
    }

    private function auditRequested(Change $change, User $user, string $reason): void
    {
        $this->audit->record(new AuditRecord(
            eventType: 'ENROLLMENT_CHANGE_REQUESTED', entityType: 'enrollment_change_request', entityId: $change->id,
            new: ['type' => $change->type, 'status' => $change->status, 'enrollment_id' => $change->enrollment_id],
            reason: $reason, requestNo: $change->request_number, actorId: $user->id, branchId: (int) $change->branch_id,
            description: 'تقديم طلب ' . EnrollmentChangeLabels::type($change->type) . ' رقم ' . $change->request_number,
            payload: ['student_id' => $change->student_id, 'administrative_request_id' => $change->administrative_request_id],
        ));
    }

    // ------------------------------------------------------------------ rules per type

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the payload to store
     *
     * @throws ResultsException
     */
    private function validated(string $type, StudentEnrollment $e, Student $student, array $input, ?Change $suggested): array
    {
        if ($e->isVoided()) {
            throw $this->invalid('enrollment_id', 'القيد ملغى ولا يُقدَّم عليه طلب.');
        }
        $payload = [];

        switch ($type) {
            case Change::TYPE_SUSPENSION:
                $this->requireStatus($e, 'ENROLLED', 'لا يُوقف إلا قيد قائم (مقيد).');
                $this->assertInsideSuspensionWindow($e);
                break;

            case Change::TYPE_WITHDRAWAL:
                $this->requireStatus($e, 'ENROLLED', 'لا يُسحب ملف إلا لقيد قائم (مقيد).');
                if ($e->enrollment_type !== 'REGULAR') {
                    throw $this->invalid('enrollment_id', 'سحب الملف خاص بالطالب النظامي ولا أثر له على المنتسب.');
                }
                break;

            case Change::TYPE_EXCEPTIONAL_YEAR:
                $this->requireStatus($e, 'ENROLLED', 'السنة الاستثنائية تُطلب لقيد قائم رسب فيه الطالب.');
                $this->assertExceptionalEligible($e);
                $payload['target_year_id'] = $this->targetYear($e, $input['target_year_id'] ?? null)->id;
                $payload['study_year_id'] = (int) $e->study_year_id;
                break;

            case Change::TYPE_RESUME:
                $this->requireStatus($e, 'SUSPENDED', 'الاستئناف يخص قيداً موقوفاً فقط.');
                $payload['target_year_id'] = $this->targetYear($e, $input['target_year_id'] ?? null)->id;
                $payload['study_year_id'] = (int) $e->study_year_id; // the SAME level the student was suspended in (FR-023)
                break;

            case Change::TYPE_TYPE_CHANGE:
                $this->requireStatus($e, 'ENROLLED', 'تغيير الصفة يُطلب لقيد قائم.');
                $payload = $this->validatedTypeChange($e, $student, $input, $suggested);
                break;
        }

        if (isset($payload['target_year_id'])) {
            $this->assertNoLiveRow($student, (int) $payload['target_year_id']);
        }

        return $payload;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validatedTypeChange(StudentEnrollment $e, Student $student, array $input, ?Change $suggested): array
    {
        $target = (string) ($input['target_type'] ?? ($suggested?->payload['target_type'] ?? ''));
        if (! in_array($target, StudentEnrollment::TYPES, true) || $target === $e->enrollment_type) {
            throw $this->invalid('target_type', 'اختر صفة قيد مختلفة عن صفة القيد الحالية (نظامي أو انتساب).');
        }
        $year = $this->targetYear($e, $input['target_year_id'] ?? ($suggested?->payload['target_year_id'] ?? null));
        $levelId = $this->targetLevel($e, $input['study_year_id'] ?? null);
        $payload = ['target_type' => $target, 'target_year_id' => (int) $year->id, 'study_year_id' => $levelId, 'from_type' => (string) $e->enrollment_type];

        // Automatic proposals never check age (FR-026). A manual conversion to INTISAB reads the minimum age of the TARGET year's
        // policy (Q-005b / P-5): below it only with an explicit note that the central decision then judges.
        $auto = $suggested !== null && $suggested->origin === Change::ORIGIN_AUTO_SUGGESTED;
        if ($target === 'INTISAB' && ! $auto) {
            $min = $this->policies->forYear((int) $year->id)?->intisabMinAge();
            if ($min === null) {
                throw new ResultsException(
                    'لم يُحدَّد الحد الأدنى لسن الانتساب في قواعد العام المستهدف. حدّده من قواعد ذلك العام ثم أعد المحاولة.',
                    'intisab_min_age_unset', 422, ['target_year_id' => ['الحد الأدنى لسن الانتساب غير محدد في قواعد العام المستهدف.']],
                );
            }
            $birth = $student->birth_date;
            if ($min !== null && $birth !== null) {
                $age = (int) Carbon::parse($birth)->diffInYears(Carbon::parse($year->start_date), false);
                if ($age < $min) {
                    $note = trim((string) ($input['age_exception_note'] ?? ''));
                    if (mb_strlen($note) < (int) config('audit.min_reason_length', 5)) {
                        throw new ResultsException(
                            "عمر الطالب ({$age}) دون الحد الأدنى لسن الانتساب في العام المستهدف ({$min}). اكتب مبرر الاستثناء لتحيله الإدارة العامة.",
                            'age_below_min', 422, ['age_exception_note' => ['مبرر الاستثناء من شرط السن مطلوب.']],
                        );
                    }
                    $payload['age_exception_note'] = $note;
                }
                $payload['age_at_target_year'] = $age;
                $payload['min_age_at_target_year'] = $min;
            }
        }

        return $payload;
    }

    private function requireStatus(StudentEnrollment $e, string $status, string $message): void
    {
        if ($e->annual_status !== $status) {
            throw new ResultsException($message, 'state_conflict', 409, ['enrollment_id' => [$message]]);
        }
    }

    /** Suspension is requested at the beginning of the year only: inside enrollment_changes.suspension_window_days of the year start. */
    private function assertInsideSuspensionWindow(StudentEnrollment $e): void
    {
        $year = AcademicYear::withoutGlobalScopes()->findOrFail($e->academic_year_id);
        $days = $this->policies->forYear((int) $year->id)?->suspensionWindowDays();
        if ($days === null) {
            throw new ResultsException('مدة تقديم طلب الإيقاف غير مضبوطة في قواعد هذا العام؛ يُرجى مراجعة الإدارة العامة.', 'window_not_configured', 422, ['type' => ['مدة تقديم الإيقاف غير مضبوطة لهذا العام.']]);
        }
        $last = Carbon::parse($year->start_date)->startOfDay()->addDays($days)->endOfDay();
        if (Carbon::now()->gt($last)) {
            throw new ResultsException("طلب الإيقاف يُقبل في بداية العام فقط (خلال {$days} يوماً من بدايته) وقد انتهت المدة.", 'outside_window', 422, ['type' => ['انتهت مدة تقديم طلب الإيقاف.']]);
        }
    }

    /** Exceptional year: only a REGULAR student who failed the year that exhausts the tolerated failed years, and only within the policy's count. */
    private function assertExceptionalEligible(StudentEnrollment $e): void
    {
        $fail = fn (string $m, string $code = 'not_eligible') => new ResultsException($m, $code, 422, ['enrollment_id' => [$m]]);
        if ($e->enrollment_type !== 'REGULAR') {
            throw $fail('السنة الاستثنائية خاصة بالطالب النظامي.');
        }
        $policy = $this->policies->forYear((int) $e->academic_year_id);
        $exceptional = $policy?->exceptionalYear();
        if ($policy === null || $exceptional === null || ! $exceptional['enabled']) {
            throw $fail('السنة الاستثنائية غير مفعلة في قواعد هذا العام.');
        }
        $result = $this->history->ownResult($e);
        if ($result === null || ! in_array($result->outcome, [EnrollmentResult::OUTCOME_REPEAT, EnrollmentResult::OUTCOME_FAILED], true)) {
            throw $fail('لا تُطلب السنة الاستثنائية إلا لطالب رسب في هذا العام.');
        }
        $max = $policy->maxConsecutiveFails('REGULAR');
        if ($max === null || $this->history->consecutiveFails($e, $result->outcome) < $max) {
            throw $fail('الطالب لم يستنفد سنوات الرسوب المسموحة بعد؛ يُعيد السنة دون طلب استثنائي.');
        }
        $used = StudentEnrollment::withoutGlobalScopes()->where('student_id', $e->student_id)->where('is_exceptional_year', true)->whereNull('voided_at')->count();
        if ($used >= $exceptional['count']) {
            $then = $exceptional['then'] === 'CONVERT_TO_INTISAB' ? ' ويُقترح تحويله إلى الانتساب.' : '';
            throw $fail('استُنفدت السنوات الاستثنائية المسموحة للطالب.' . $then, 'exceptional_exhausted');
        }
    }

    private function targetYear(StudentEnrollment $source, mixed $requested): AcademicYear
    {
        $from = AcademicYear::withoutGlobalScopes()->findOrFail($source->academic_year_id);
        $query = AcademicYear::withoutGlobalScopes()->where('start_date', '>', $from->start_date)->where('lifecycle', '!=', AcademicYear::LIFECYCLE_CLOSED);
        $year = $requested !== null && $requested !== ''
            ? (clone $query)->whereKey((int) $requested)->first()
            : (clone $query)->orderBy('start_date')->first();
        if ($year === null) {
            throw $this->invalid('target_year_id', 'لا يوجد عام دراسي لاحق مفتوح يُنشأ فيه القيد الجديد.');
        }

        return $year;
    }

    /** Same level, or the next level by level_order (data of the structure). */
    private function targetLevel(StudentEnrollment $e, mixed $requested): int
    {
        $levels = StudyYear::query()->orderBy('level_order')->pluck('level_order', 'id')->map(fn ($o) => (int) $o);
        $same = (int) $e->study_year_id;
        $next = $levels->filter(fn ($order) => $order > ($levels[$same] ?? 0))->sort()->keys()->first();
        $promoted = $this->history->ownResult($e)?->outcome === EnrollmentResult::OUTCOME_PROMOTED;
        if ($requested === null || $requested === '') {
            $choice = $promoted && $next !== null ? (int) $next : $same;
        } else {
            $choice = (int) $requested;
            if ($choice !== $same && $choice !== (int) $next) {
                throw $this->invalid('study_year_id', 'المستوى المطلوب يكون مستوى القيد الحالي أو المستوى التالي له فقط.');
            }
        }

        return $choice;
    }

    private function assertNoLiveRow(Student $student, int $yearId): void
    {
        if ($this->ledger->liveRow((int) $student->id, $yearId) !== null) {
            throw new ResultsException('للطالب قيد قائم في العام المستهدف؛ لا يُنشأ قيد ثانٍ لنفس العام.', 'enrollment_exists', 422, ['target_year_id' => ['للطالب قيد قائم في العام المستهدف.']]);
        }
    }

    private function assertNoOpenAppeal(StudentEnrollment $e): void
    {
        $query = Appeal::withoutGlobalScopes()->where('enrollment_id', $e->id)
            ->where(fn ($q) => Schema::hasColumn('appeals', 'correction_pending')
                ? $q->where('status', '!=', Appeal::STATUS_DECIDED)->orWhere('correction_pending', true)
                : $q->where('status', '!=', Appeal::STATUS_DECIDED));
        if ($query->exists()) {
            throw new ResultsException('نتيجة الطالب قيد المراجعة (طعن مفتوح)؛ لا يُقدَّم طلب تغيير حتى يُبتّ فيه.', 'result_under_review', 422, ['enrollment_id' => ['نتيجة الطالب قيد المراجعة بطعن مفتوح.']]);
        }
    }

    // ------------------------------------------------------------------ decide

    /** @throws ResultsException */
    public function decide(User $user, Change $change, string $outcome, ?string $notes): Change
    {
        if (! in_array($outcome, [AdministrativeRequestService::OUTCOME_APPROVED, AdministrativeRequestService::OUTCOME_REJECTED], true)) {
            throw $this->invalid('outcome', 'القرار يكون اعتماداً أو رفضاً.');
        }
        $notes = $notes === null ? null : trim($notes);
        if ($outcome === AdministrativeRequestService::OUTCOME_REJECTED && mb_strlen((string) $notes) < (int) config('audit.min_reason_length', 5)) {
            throw $this->invalid('notes', 'سبب الرفض مطلوب (5 أحرف على الأقل).');
        }

        return DB::transaction(function () use ($user, $change, $outcome, $notes): Change {
            $fresh = Change::withoutGlobalScopes()->findOrFail($change->id);
            if ($fresh->status !== Change::STATUS_PENDING_HQ || $fresh->administrative_request_id === null) {
                throw ResultsException::stateConflict('الطلب ليس بانتظار قرار الإدارة العامة.');
            }
            $adminRequest = AdministrativeRequest::withoutGlobalScopes()->findOrFail($fresh->administrative_request_id);
            if (! $user->hasGlobalAccessScope() || ! AdministrativeRequestService::canDecideType($adminRequest->request_type, $user)) {
                throw new ResultsException('البت في هذا النوع من الطلبات من اختصاص الإدارة العامة بصلاحيته المخصصة.', 'forbidden', 403);
            }

            $this->requests->decide($adminRequest, $user, $outcome, $notes); // AD- number, then recordDecision() through the handler, one transaction

            return Change::withoutGlobalScopes()->findOrFail($change->id);
        });
    }

    /** Called by the request handler inside the decision transaction: mirrors the decision on the domain row. */
    public function recordDecision(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor): void
    {
        $change = Change::withoutGlobalScopes()->where('administrative_request_id', $request->id)->first();
        if ($change === null || $change->status !== Change::STATUS_PENDING_HQ) {
            return;
        }
        $approved = $decision->outcome === AdministrativeRequestService::OUTCOME_APPROVED;
        $change->forceFill($approved
            ? ['status' => Change::STATUS_APPROVED]
            : ['status' => Change::STATUS_REJECTED, 'open_key' => null, 'suspension_once_key' => null])->save();

        $this->audit->record(new AuditRecord(
            eventType: $approved ? 'ENROLLMENT_CHANGE_APPROVED' : 'ENROLLMENT_CHANGE_REJECTED', entityType: 'enrollment_change_request', entityId: $change->id,
            old: ['status' => Change::STATUS_PENDING_HQ], new: ['status' => $change->status, 'decision_number' => $decision->decision_number],
            reason: $decision->notes, requestNo: $decision->decision_number, approverId: $actor->id, actorId: $actor->id, branchId: (int) $change->branch_id,
            description: ($approved ? 'اعتماد' : 'رفض') . ' طلب ' . EnrollmentChangeLabels::type($change->type) . " رقم {$change->request_number} بالقرار {$decision->decision_number}",
            payload: ['student_id' => $change->student_id, 'administrative_request_id' => $request->id],
        ));
    }

    // ------------------------------------------------------------------ cancel

    public function cancel(User $user, Change $change, string $reason): Change
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < (int) config('audit.min_reason_length', 5)) {
            throw $this->invalid('reason', 'سبب الإلغاء مطلوب (5 أحرف على الأقل).');
        }

        return DB::transaction(function () use ($user, $change, $reason): Change {
            $fresh = Change::withoutGlobalScopes()->findOrFail($change->id);
            if (! in_array($fresh->status, [Change::STATUS_SUGGESTED, Change::STATUS_PENDING_HQ], true)) {
                throw ResultsException::stateConflict('لا يُلغى إلا اقتراح أو طلب لم تبتّ فيه الإدارة العامة.');
            }
            $old = $fresh->status;
            $fresh->forceFill(['status' => Change::STATUS_CANCELLED, 'open_key' => null, 'suspension_once_key' => null])->save();
            if ($fresh->administrative_request_id !== null) {
                // the central request is withdrawn with it: it is rejected by the requester's own cancel, without a numbered decision
                AdministrativeRequest::withoutGlobalScopes()->whereKey($fresh->administrative_request_id)->where('status', AdministrativeRequest::STATUS_PENDING)
                    ->update(['status' => AdministrativeRequest::STATUS_REJECTED, 'decision_notes' => 'سُحب الطلب من الفرع: ' . $reason]);
            }
            $this->audit->record(new AuditRecord(
                eventType: 'ENROLLMENT_CHANGE_REJECTED', entityType: 'enrollment_change_request', entityId: $fresh->id,
                old: ['status' => $old], new: ['status' => Change::STATUS_CANCELLED], reason: $reason, requestNo: $fresh->request_number,
                actorId: $user->id, branchId: (int) $fresh->branch_id, description: "إلغاء طلب {$fresh->request_number}",
            ));

            return $fresh;
        });
    }

    // ------------------------------------------------------------------ apply

    /**
     * The only step with an effect. HQ approval is consumed exactly once; every enrollment write goes through EnrollmentLedger.
     * A suspension is finalized by the branch exams head (enrollment_changes.apply_suspension).
     *
     * @throws ResultsException
     */
    public function apply(User $user, Change $change): Change
    {
        if ($change->type === Change::TYPE_SUSPENSION && ! $user->hasPermission(self::SUSPEND_PERMISSION)) {
            throw new ResultsException('اعتماد الإيقاف النهائي من اختصاص رئيس الدراسة والامتحانات بالفرع.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($user, $change): Change {
            $fresh = Change::withoutGlobalScopes()->findOrFail($change->id);
            if ($fresh->status !== Change::STATUS_APPROVED) {
                throw ResultsException::stateConflict('لا يُنفَّذ إلا طلب اعتمدته الإدارة العامة ولم يُنفَّذ بعد.');
            }
            $adminRequest = AdministrativeRequest::withoutGlobalScopes()->findOrFail($fresh->administrative_request_id);
            $decision = AdministrativeDecision::query()->where('request_id', $adminRequest->id)->where('outcome', AdministrativeRequestService::OUTCOME_APPROVED)->firstOrFail();

            $source = StudentEnrollment::withoutGlobalScopes()->findOrFail($fresh->enrollment_id);
            $student = Student::withoutGlobalScopes()->findOrFail($fresh->student_id);
            if ($source->isVoided()) {
                throw ResultsException::stateConflict('قيد الطلب أُلغي بعد الاعتماد؛ لا يُنفَّذ.');
            }
            $this->gate->assertStudentMovable($student, $user);
            $this->assertNoOpenAppeal($source);

            // approval is single use: a second apply (or a concurrent one) finds it consumed
            if (! $this->requests->consume($adminRequest)) {
                throw ResultsException::stateConflict('استُهلك اعتماد هذا الطلب مسبقاً.');
            }

            $result = $this->perform($user, $fresh, $source, $student, $decision);

            $fresh->forceFill([
                'status' => Change::STATUS_APPLIED, 'applied_at' => Carbon::now(), 'open_key' => null,
                'resulting_enrollment_id' => $result?->id,
                'branch_head_applied_by' => $fresh->type === Change::TYPE_SUSPENSION ? $user->id : null,
                'branch_head_applied_at' => $fresh->type === Change::TYPE_SUSPENSION ? Carbon::now() : null,
            ])->save();

            $this->audit->record(new AuditRecord(
                eventType: 'ENROLLMENT_CHANGE_APPLIED', entityType: 'enrollment_change_request', entityId: $fresh->id,
                old: ['status' => Change::STATUS_APPROVED], new: ['status' => Change::STATUS_APPLIED, 'resulting_enrollment_id' => $result?->id],
                reason: (string) ($fresh->payload['reason'] ?? 'تنفيذ طلب معتمد'), requestNo: $decision->decision_number, approverId: $adminRequest->decided_by,
                actorId: $user->id, branchId: (int) $fresh->branch_id,
                description: 'تنفيذ ' . EnrollmentChangeLabels::type($fresh->type) . " بالقرار {$decision->decision_number}",
                payload: ['student_id' => $fresh->student_id, 'enrollment_id' => $fresh->enrollment_id],
            ));

            return $fresh;
        });
    }

    private function perform(User $user, Change $change, StudentEnrollment $source, Student $student, AdministrativeDecision $decision): ?StudentEnrollment
    {
        $payload = (array) $change->payload;
        $why = (string) ($payload['reason'] ?? '');
        $note = "{$decision->decision_number}: {$why}";

        switch ($change->type) {
            case Change::TYPE_SUSPENSION:
                $this->requireStatus($source, 'ENROLLED', 'تغيّرت حالة القيد بعد الاعتماد؛ لا يُوقف.');
                $this->ledger->changeStatus($source, 'SUSPENDED', 'إيقاف قيد بالقرار ' . $note, $user->id);

                return null;

            case Change::TYPE_WITHDRAWAL:
                $this->requireStatus($source, 'ENROLLED', 'تغيّرت حالة القيد بعد الاعتماد؛ لا يُسحب الملف.');
                if ($source->enrollment_type !== 'REGULAR') {
                    throw $this->invalid('enrollment_id', 'سحب الملف لا أثر له على المنتسب.');
                }
                $this->ledger->changeStatus($source, 'DISCONTINUED', 'سحب ملف (منقطع) بالقرار ' . $note, $user->id);
                // the student's own status says the same, as when the interruption is set by hand
                $this->statuses->matchStudent($user, $source, 'DISCONTINUED', 'سحب ملف بالقرار ' . $note);

                return null;

            case Change::TYPE_EXCEPTIONAL_YEAR:
                $this->requireStatus($source, 'ENROLLED', 'تغيّرت حالة القيد بعد الاعتماد؛ لا تُنشأ سنة استثنائية.');

                return $this->followUp($user, $source, $payload, (string) $source->enrollment_type, $decision, true);

            case Change::TYPE_RESUME:
                $this->requireStatus($source, 'SUSPENDED', 'تغيّرت حالة القيد بعد الاعتماد؛ لا يُستأنف.');

                return $this->followUp($user, $source, $payload, (string) $source->enrollment_type, $decision, false);

            case Change::TYPE_TYPE_CHANGE:
                $this->requireStatus($source, 'ENROLLED', 'تغيّرت حالة القيد بعد الاعتماد؛ لا تُغيَّر الصفة.');

                return $this->followUp($user, $source, $payload, (string) $payload['target_type'], $decision, false);
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function followUp(User $user, StudentEnrollment $source, array $payload, string $type, AdministrativeDecision $decision, bool $exceptional): StudentEnrollment
    {
        $year = AcademicYear::withoutGlobalScopes()->findOrFail((int) $payload['target_year_id']);
        $from = AcademicYear::withoutGlobalScopes()->findOrFail($source->academic_year_id);
        if ($year->lifecycle === AcademicYear::LIFECYCLE_CLOSED || $year->start_date <= $from->start_date) {
            throw $this->invalid('target_year_id', 'العام المستهدف لم يعد صالحاً لإنشاء القيد.');
        }
        $this->assertNoLiveRow(Student::withoutGlobalScopes()->findOrFail($source->student_id), (int) $year->id);

        return $this->ledger->createFollowUp($source, (int) ($payload['study_year_id'] ?? $source->study_year_id), $type, (int) $year->id, [
            'annual_status' => 'ENROLLED', 'is_exceptional_year' => $exceptional, 'created_by_decision_id' => $decision->id, 'actor_id' => $user->id,
        ]);
    }

    // ------------------------------------------------------------------ reads

    /** @param array<string, mixed> $filters @return Collection<int, Change> */
    public function list(array $filters = [], ?\Closure $scope = null): Collection
    {
        return Change::query()
            ->when($scope !== null, $scope) // e.g. the viewer's sections, applied before the cap so the cap counts visible rows only
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['type']), fn ($q) => $q->where('type', $filters['type']))
            ->when(! empty($filters['branch']), fn ($q) => $q->where('branch_id', (int) $filters['branch']))
            ->when(! empty($filters['student_id']), fn ($q) => $q->where('student_id', (int) $filters['student_id']))
            ->when(! empty($filters['suggested']), fn ($q) => $q->where('status', Change::STATUS_SUGGESTED))
            ->orderByDesc('id')->limit(500)->get();
    }

    /** @param Collection<int, Change> $rows @return list<array<string, mixed>> */
    public function present(Collection $rows): array
    {
        $students = Student::withoutGlobalScopes()->whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');
        $branches = \App\Models\Branch::query()->whereIn('id', $rows->pluck('branch_id')->unique())->pluck('name', 'id');
        $requests = AdministrativeRequest::withoutGlobalScopes()->whereIn('id', $rows->pluck('administrative_request_id')->filter()->unique())->get()->keyBy('id');
        $decisions = AdministrativeDecision::query()->whereIn('request_id', $requests->keys())->get()->keyBy('request_id');
        $years = AcademicYear::withoutGlobalScopes()->pluck('name', 'id');

        return $rows->map(function (Change $c) use ($students, $branches, $requests, $decisions, $years): array {
            $p = (array) $c->payload;

            return [
                'id' => (int) $c->id, 'request_number' => $c->request_number, 'type' => $c->type, 'type_label' => EnrollmentChangeLabels::type($c->type),
                'origin' => $c->origin, 'origin_label' => EnrollmentChangeLabels::origin($c->origin),
                'status' => $c->status, 'status_label' => EnrollmentChangeLabels::status($c->status),
                'student_id' => (int) $c->student_id, 'student_name' => $students[$c->student_id]?->full_name,
                'enrollment_id' => (int) $c->enrollment_id, 'branch_id' => (int) $c->branch_id, 'branch_name' => $branches[$c->branch_id] ?? null,
                'reason' => $p['reason'] ?? null, 'suggestion_label' => isset($p['suggestion']) ? EnrollmentChangeLabels::suggestion($p['suggestion']) : null,
                'target_year_name' => isset($p['target_year_id']) ? ($years[$p['target_year_id']] ?? null) : null,
                'target_type_label' => isset($p['target_type']) ? EnrollmentChangeLabels::enrollmentType($p['target_type']) : null,
                'age_exception_note' => $p['age_exception_note'] ?? null,
                'administrative_request_no' => $requests[$c->administrative_request_id]->request_no ?? null,
                'decision_number' => isset($requests[$c->administrative_request_id]) ? ($decisions[$c->administrative_request_id]->decision_number ?? null) : null,
                'applied_at' => $c->applied_at?->toDateTimeString(), 'resulting_enrollment_id' => $c->resulting_enrollment_id,
                'created_at' => $c->created_at?->toDateTimeString(),
            ];
        })->values()->all();
    }

    private function invalid(string $field, string $message): ResultsException
    {
        return new ResultsException($message, 'validation', 422, [$field => [$message]]);
    }
}
