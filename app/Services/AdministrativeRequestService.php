<?php

namespace App\Services;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\AdminRequests\DecisionIssuer;
use App\Services\AdminRequests\RequestTypeRegistry;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * مسار الاعتماد الرسمي: يقدّم الفرع الطلب، ولا تعتمده إلا الإدارة العامة.
 * الطلب المعتمد يُستهلك مرة واحدة فقط عند تنفيذه، والقرار يصدر برقم فريد لا يُعاد استخدامه.
 *
 * 002: الأنواع معرّفة في config/admin_requests.php (السجل RequestTypeRegistry)، والبت يتم عبر معالج النوع داخل معاملة واحدة،
 * والأرقام (REQ-/AD-) تصدر من SerialNumberAllocator (فهرس فريد + إعادة محاولة، بلا lockForUpdate).
 */
class AdministrativeRequestService
{
    public const OUTCOME_APPROVED = 'APPROVED';
    public const OUTCOME_REJECTED = 'REJECTED';

    /** Job position code of the institute director (المدير العام للمعهد) in the central settings. */
    public const DIRECTOR_POSITION_CODE = 'DIR_GEN';

    public function __construct(
        private readonly SerialNumberAllocator $allocator,
        private readonly AuditLedger $ledger,
        private readonly RequestTypeRegistry $registry,
        private readonly DecisionIssuer $issuer,
    ) {}

    /**
     * من يحق له البت في الطلب (قاعدة «الأشد»): يجب أن يملك المستخدم صلاحية البت لكل سبب من أسباب الطلب.
     * استثناء شرط العمر يبقى لمن يملك صلاحيته الصريحة أو لمدير المعهد (المدير العام DIR_GEN) كما كان قبل 002.
     * والبت من اختصاص الإدارة العامة (نطاق عام) دائماً.
     */
    public static function canDecide(AdministrativeRequest $request, User $user): bool
    {
        if (! $user->hasGlobalAccessScope()) {
            return false;
        }

        foreach ($request->reasonTypes() as $type) {
            if (! self::canDecideType($type, $user)) {
                return false;
            }
        }

        return true;
    }

    /** The decide right for ONE type (FR-036: read from the permission matrix, D6). */
    public static function canDecideType(string $type, User $user): bool
    {
        $permission = app(RequestTypeRegistry::class)->decidePermission($type);

        // Unknown / legacy type: the pre-002 rule (any global-scope user) applies.
        $held = $permission === null ? true : $user->hasPermission($permission);

        if (! $held && $type === AdministrativeRequest::TYPE_AGE_EXCEPTION) {
            $held = $user->currentPlacement?->jobPosition?->code === self::DIRECTOR_POSITION_CODE;
        }

        return $held;
    }

    /** The permissions a refusal names (DECIDE_NOT_ALLOWED), one per reason of the request. */
    public static function requiredDecidePermissions(AdministrativeRequest $request): array
    {
        $registry = app(RequestTypeRegistry::class);
        $codes = [];
        foreach ($request->reasonTypes() as $type) {
            $permission = $registry->decidePermission($type);
            if ($permission !== null) {
                $codes[] = $permission;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * يوحّد صيغة الهوية بالطريقة نفسها التي تُحفظ بها في الطالب.
     */
    public static function normalizeIdentity(array $input): array
    {
        $national = preg_replace('/\s+/', '', (string) ($input['national_id'] ?? ''));
        $passport = strtoupper(trim((string) ($input['passport_number'] ?? '')));
        $administrative = trim((string) ($input['administrative_number'] ?? ''));

        return [
            'national_id' => $national !== '' ? $national : null,
            'passport_number' => $passport !== '' ? $passport : null,
            'administrative_number' => $administrative !== '' ? $administrative : null,
        ];
    }

    public function submit(array $data, int $branchId, User $requester): AdministrativeRequest
    {
        $identity = self::normalizeIdentity($data);

        // A request about a student carries the student's identity, so the duplicate guard can see it (no empty match).
        if (empty(array_filter($identity)) && ! empty($data['student_id'])) {
            $student = Student::withoutGlobalScopes()->find($data['student_id']);
            $identity = self::normalizeIdentity([
                'national_id' => $student?->national_id,
                'passport_number' => $student?->passport_number,
                'administrative_number' => $student?->administrative_number,
            ]);
        }

        if (empty(array_filter($identity)) && empty($data['student_id'])) {
            throw ValidationException::withMessages([
                'identity' => 'يجب تحديد هوية الطالب (الرقم الوطني أو الرقم الإداري أو رقم الجواز).',
            ]);
        }

        $type = $this->registry->get((string) $data['request_type']);
        if ($type === null) {
            throw ValidationException::withMessages(['request_type' => 'نوع الطلب غير معرّف.']);
        }
        if (empty($type['enabled_in_ui']) || ! empty($type['workflow_managed'])) {
            throw ValidationException::withMessages(['request_type' => 'هذا النوع لا يُقدَّم من هذه الشاشة.']);
        }

        return DB::transaction(function () use ($data, $branchId, $requester, $identity) {
            // Duplicate guard stays institute-wide: it must see pending requests of every branch (scope intentionally off).
            $duplicatePending = AdministrativeRequest::withoutGlobalScopes()
                ->where('request_type', $data['request_type'])
                ->where('status', AdministrativeRequest::STATUS_PENDING)
                ->when(! empty($data['study_year_id']), fn (Builder $q) => $q->where('study_year_id', $data['study_year_id']))
                ->where(fn (Builder $q) => $this->matchIdentity($q, $identity))
                ->exists();

            if ($duplicatePending) {
                throw ValidationException::withMessages([
                    'request_type' => 'يوجد طلب معلّق بالنوع نفسه لهذه الهوية، ولا يُقدَّم طلب مكرر.',
                ]);
            }

            $year = Carbon::now()->format('Y');

            return $this->allocator->issue('administrative_requests', 'request_no', "REQ-{$year}-", 6,
                function (string $requestNo) use ($data, $branchId, $requester, $identity) {
                    $created = AdministrativeRequest::withoutGlobalScopes()->create([
                        'request_no' => $requestNo,
                        'request_type' => $data['request_type'],
                        'status' => AdministrativeRequest::STATUS_PENDING,
                        'branch_id' => $branchId,
                        'requested_by' => $requester->id,
                        'subject_name' => $data['subject_name'],
                        'national_id' => $identity['national_id'],
                        'passport_number' => $identity['passport_number'],
                        'administrative_number' => $identity['administrative_number'],
                        'study_year_id' => $data['study_year_id'] ?? null,
                        'justification' => $data['justification'],
                        'student_id' => $data['student_id'] ?? null,
                        'reasons' => $data['reasons'] ?? null,
                        'payload' => $data['payload'] ?? null,
                    ]);

                    $this->ledger->record(new AuditRecord(
                        eventType: 'ADMIN_REQUEST_SUBMITTED',
                        entityType: 'administrative_request',
                        entityId: $created->id,
                        new: ['request_type' => $created->request_type, 'status' => $created->status],
                        requestNo: $requestNo,
                        actorId: $requester->id,
                        branchId: $branchId,
                        description: "تقديم طلب اعتماد ({$created->request_type}) رقم {$requestNo}",
                        payload: ['request_id' => $created->id, 'student_id' => $created->student_id],
                    ));

                    return $created;
                });
        });
    }

    /**
     * يصدر قرار الاعتماد أو الرفض في معاملة واحدة: القرار برقمه، أثر المعالج، حالة الطلب، سجل التدقيق، وإشعار الفرع.
     * فشل أي خطوة يلغي الكل (لا ثغرة في الترقيم).
     */
    public function decide(AdministrativeRequest $request, User $decider, string $outcome, ?string $notes, array $input = []): AdministrativeDecision
    {
        return DB::transaction(function () use ($request, $decider, $outcome, $notes, $input) {
            // lockForUpdate is a no-op on SQLite; the unique request_id on decisions is the real double-decision guard.
            $locked = AdministrativeRequest::withoutGlobalScopes()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== AdministrativeRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['status' => 'تم البت في هذا الطلب مسبقاً، ولا يُعاد اعتماده.']);
            }

            $locked = $this->issuer->ensureRequestNo($locked);
            $now = Carbon::now();

            $decision = $this->issuer->createDecision($locked, $outcome, $decider, $notes, $now);

            $locked->update([
                'status' => $outcome === self::OUTCOME_APPROVED
                    ? AdministrativeRequest::STATUS_APPROVED
                    : AdministrativeRequest::STATUS_REJECTED,
                'decided_by' => $decider->id,
                'decided_at' => $now,
                'decision_notes' => $notes,
            ]);

            $this->registry->handler($locked->request_type)->handle($locked->fresh(), $decision, $decider, $input);

            $this->issuer->afterDecision($locked->fresh(), $decision, $decider);

            return $decision;
        });
    }

    /**
     * قرار مباشر من الإدارة العامة بلا مرحلة انتظار (مثل تعديل بيانات أساسية يجريه موظف مركزي): طلب مُقرَّر + قرار مرقم.
     */
    public function issueDirectDecision(string $type, ?Student $student, string $outcome, User $actor, ?string $notes, array $attrs = []): AdministrativeDecision
    {
        return $this->issuer->issueDirect($type, ['student' => $student] + $attrs, $outcome, $actor, $notes);
    }

    /**
     * أقرب طلب معتمد وغير مستهلك يطابق الهوية (ومرحلة الدراسة عند الحاجة).
     */
    public function findApproved(string $type, array $identity, ?int $studyYearId = null): ?AdministrativeRequest
    {
        if (empty(array_filter($identity))) {
            return null;
        }

        return AdministrativeRequest::query()
            ->where('request_type', $type)
            ->where('status', AdministrativeRequest::STATUS_APPROVED)
            ->whereNull('consumed_at')
            ->whereNull('student_id')   // a request that belongs to a student is decided through the request path, never a typed number
            ->when($studyYearId !== null, fn (Builder $q) => $q->where('study_year_id', $studyYearId))
            ->where(fn (Builder $q) => $this->matchIdentity($q, $identity))
            ->orderByDesc('decided_at')
            ->first();
    }

    /**
     * يستهلك الطلب المعتمد مرة واحدة. يعيد false إذا استُهلك في الأثناء.
     */
    public function consume(AdministrativeRequest $request): bool
    {
        return AdministrativeRequest::whereKey($request->id)
            ->where('status', AdministrativeRequest::STATUS_APPROVED)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => Carbon::now()]) === 1;
    }

    private function matchIdentity(Builder $query, array $identity): void
    {
        foreach (array_filter($identity) as $field => $value) {
            $query->orWhere($field, $value);
        }
    }
}
