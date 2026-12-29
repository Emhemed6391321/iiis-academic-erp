<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Models\SystemAuditTrail;
use App\Services\AdminRequests\RequestTypeRegistry;
use App\Services\AdministrativeRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdministrativeRequestController extends Controller
{
    public function __construct(
        private readonly AdministrativeRequestService $requests,
        private readonly RequestTypeRegistry $registry,
    ) {
    }

    /**
     * أنواع الطلبات من السجل (FR-037): المفتوحة للإنشاء، والمؤجلة لمراحل لاحقة، ومن يحق له البت في كل نوع.
     */
    public function types(): JsonResponse
    {
        $user = Auth::user();

        $types = collect($this->registry->all())->map(fn (array $type, string $code) => [
            'type' => $code,
            'label' => $type['label'] ?? $code,
            'enabled_in_ui' => (bool) ($type['enabled_in_ui'] ?? false),
            'workflow_managed' => (bool) ($type['workflow_managed'] ?? false),
            'requires_student' => (bool) ($type['requires_student'] ?? false),
            'decide_permission' => $type['decide_permission'] ?? null,
            'can_decide' => $user->hasGlobalAccessScope() && AdministrativeRequestService::canDecideType($code, $user),
        ])->values();

        return response()->json(['success' => true, 'types' => $types]);
    }

    /**
     * قائمة الطلبات وحالتها. الفرع يرى طلباته فقط، والإدارة العامة ترى الكل.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, false);
    }

    /**
     * قائمة الاعتماد المركزي (FR-035): كل الفروع، وتُصفّى بالنوع والفرع والحالة والتاريخ ونص البحث.
     */
    public function central(Request $request): JsonResponse
    {
        if (! Auth::user()->hasGlobalAccessScope()) {
            return response()->json(['success' => false, 'message' => 'قائمة الاعتماد المركزي للإدارة العامة فقط.'], 403);
        }

        return $this->listing($request, true);
    }

    private function listing(Request $request, bool $central): JsonResponse
    {
        $user = Auth::user();

        $filters = $request->validate([
            'status' => 'nullable|string|max:20',
            'type' => 'nullable|string|max:40',
            'request_type' => 'nullable|string|max:40',
            'branch_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'q' => 'nullable|string|max:100',
        ]);

        $query = AdministrativeRequest::query()
            ->with(['branch:id,name', 'requester:id,name', 'decider:id,name', 'decision:id,request_id,decision_number,outcome,issued_at', 'student:id,academic_number'])
            ->latest('id');

        if (! $user->hasGlobalAccessScope()) {
            // A branch sees its own requests only; a branch filter cannot widen this.
            $query->where('branch_id', $user->branch_id);
        } elseif (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        $type = $filters['type'] ?? $filters['request_type'] ?? null;
        if ($type) {
            $query->where('request_type', $type);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('request_no', 'like', "%{$q}%")
                    ->when(ctype_digit(ltrim($q, '#')), fn ($n) => $n->orWhere('id', (int) ltrim($q, '#')))
                    ->orWhereHas('student', fn ($s) => $s->where('academic_number', $q))
                    ->orWhere('subject_name', 'like', "%{$q}%")
                    ->orWhere('national_id', $q)
                    ->orWhere('passport_number', $q)
                    ->orWhere('administrative_number', $q)
                    ->orWhereHas('decision', fn ($d) => $d->where('decision_number', $q));
            });
        }

        // can_decide tells the screen which decision buttons to show; the decide endpoint enforces it again.
        $requests = $query->limit(200)->get()->map(function (AdministrativeRequest $item) use ($user) {
            $item->setAttribute(
                'can_decide',
                $item->status === AdministrativeRequest::STATUS_PENDING && AdministrativeRequestService::canDecide($item, $user)
            );

            $item->setAttribute('type_label', config("admin_requests.types.{$item->request_type}.label", $item->request_type));

            return $item;
        });

        return response()->json([
            'success' => true,
            'requests' => $requests,
            'meta' => ['count' => $requests->count(), 'central' => $central],
        ]);
    }

    /**
     * تفاصيل طلب واحد (الفرع يرى طلبه فقط) مع الطالب والملفات والقرار، والفروق القديمة/الجديدة للتعديل (FR-040).
     */
    public function show(int $id): JsonResponse
    {
        $target = AdministrativeRequest::with(['branch:id,name', 'requester:id,name', 'decision'])->findOrFail($id);
        $vault = app(\App\Services\SecureFileVaultService::class);

        return response()->json([
            'success' => true,
            'request' => $target,
            'student' => $target->student_id ? Student::find($target->student_id, ['id', 'full_name', 'academic_status', 'academic_number', 'nationality_category', 'branch_id']) : null,
            'payload' => $target->payload,
            'diff' => $this->diffOf($target),
            'files' => $target->files->map(fn ($f) => ['id' => $f->id, 'slot' => $f->slot, 'label' => $f->label, 'original_name' => $f->original_name, 'url' => $vault->urlFor($f->vault_path)])->values(),
            'decision' => $target->decision,
            'can_decide' => $target->status === AdministrativeRequest::STATUS_PENDING && AdministrativeRequestService::canDecide($target, Auth::user()),
        ]);
    }

    /** CORE_DATA_CHANGE old/new values side by side; other types carry no diff. */
    private function diffOf(AdministrativeRequest $request): array
    {
        return collect($request->payload['changes'] ?? [])
            ->map(fn ($change, $field) => ['field' => (string) $field, 'old' => $change['old'] ?? null, 'new' => $change['new'] ?? null])
            ->values()
            ->all();
    }

    /**
     * يقدّم الفرع طلباً من الأنواع المفتوحة للإنشاء فقط. لا يُنشأ أي قيد عن الطلب قبل اعتماده.
     */
    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        // Same format the registration form demands: an approval is matched to the student by this exact number.
        if ($request->filled('national_id')) {
            $request->merge(['national_id' => preg_replace('/\s+/', '', (string) $request->input('national_id'))]);
        }
        $validated = $request->validate([
            'request_type' => 'required|string|max:40',
            'subject_name' => 'required_without:student_id|nullable|string|max:150',
            'student_id' => 'nullable|integer',
            'national_id' => ['nullable', 'string', 'regex:/^[0-9]{12}$/'],
            'passport_number' => 'nullable|string|max:50',
            'administrative_number' => 'nullable|string|max:50',
            'study_year_id' => 'required_if:request_type,' . AdministrativeRequest::TYPE_GRADE_LEVEL . '|nullable|exists:study_years,id',
            'branch_id' => 'nullable|exists:branches,id',
            'justification' => 'required|string|min:10|max:2000',
            'payload' => 'nullable|array',
        ], ['national_id.regex' => 'الرقم الوطني يجب أن يتكون من 12 رقماً بالضبط.']);

        // US7: core-data changes are filed from the student file (POST /students/{id}/core-change-requests), never here.
        if ($validated['request_type'] === AdministrativeRequest::TYPE_CORE_DATA_CHANGE) {
            return response()->json(['success' => false, 'code' => 'USE_CORE_CHANGE_REQUEST', 'message' => 'طلب تعديل البيانات الأساسية يُرفع من ملف الطالب (طلب تعديل بيانات).'], 422);
        }

        $type = $this->registry->get($validated['request_type']);
        if ($type === null || empty($type['enabled_in_ui']) || ! empty($type['workflow_managed'])) {
            return response()->json([
                'success' => false,
                'code' => 'TYPE_NOT_AVAILABLE',
                'message' => 'هذا النوع من الطلبات لا يُقدَّم من هذه الشاشة.',
            ], 422);
        }

        $branchId = $user->hasGlobalAccessScope() && !empty($validated['branch_id'])
            ? (int) $validated['branch_id']
            : (int) $user->branch_id;

        if (!$branchId) {
            return response()->json(['success' => false, 'message' => 'تعذّر تحديد الفرع الذي يُقدَّم عنه الطلب.'], 422);
        }

        if (! empty($validated['student_id'])) {
            // The student must belong to the caller's branch (central users: any branch). A foreign id is 404.
            $student = Student::withoutGlobalScopes()->find($validated['student_id']);
            if (! $student || (! $user->hasGlobalAccessScope() && (int) $student->branch_id !== (int) $user->branch_id)) {
                return response()->json(['success' => false, 'message' => 'الطالب غير موجود ضمن فرعك.'], 404);
            }
            $validated['subject_name'] = $validated['subject_name'] ?? (string) $student->full_name;
        }

        $created = $this->requests->submit($validated, $branchId, $user);

        // ADMIN_REQUEST_SUBMITTED is written to the protected ledger by AdministrativeRequestService::submit().

        return response()->json([
            'success' => true,
            'message' => 'تم تقديم الطلب وإحالته إلى الإدارة العامة للاعتماد. لا يُنفَّذ أي إجراء قبل صدور القرار.',
            'request' => $created,
        ], 201);
    }

    /**
     * قرار الإدارة العامة: اعتماد أو رفض. الفرع لا يعتمد طلباته بنفسه، والقرار الصادر من مسار آخر لا يُبَتّ هنا.
     */
    public function decide(Request $request, int $id): JsonResponse
    {
        $user = Auth::user();

        // Resolved first through the branch scope: a request of another branch is 404, never a 403 that confirms it exists.
        $target = AdministrativeRequest::findOrFail($id);

        if (!$user->hasGlobalAccessScope()) {
            return response()->json(['success' => false, 'message' => 'قرار الاعتماد من صلاحيات الإدارة العامة فقط.'], 403);
        }

        if ($target->workflow_managed) {
            return response()->json([
                'success' => false,
                'code' => 'WORKFLOW_MANAGED',
                'message' => 'هذا القرار صدر من مسار الطلب نفسه (النقل أو تغيير القيد)، ولا يُبَتّ فيه من هذه الشاشة.',
            ], 422);
        }

        $validated = $request->validate([
            'outcome' => 'required|in:' . AdministrativeRequestService::OUTCOME_APPROVED . ',' . AdministrativeRequestService::OUTCOME_REJECTED,
            'notes' => 'nullable|string|max:2000',
            // US7: a core-data change may be approved field by field (default: every requested field).
            'approved_fields' => 'nullable|array',
            'approved_fields.*' => 'string|max:60',
        ]);

        if ($validated['outcome'] === AdministrativeRequestService::OUTCOME_REJECTED && empty($validated['notes'])) {
            return response()->json(['success' => false, 'message' => 'يجب ذكر سبب الرفض.'], 422);
        }

        if (!AdministrativeRequestService::canDecide($target, $user)) {
            $required = AdministrativeRequestService::requiredDecidePermissions($target);

            return response()->json([
                'success' => false,
                'code' => 'DECIDE_NOT_ALLOWED',
                'required' => $required,
                'message' => 'لا تملك صلاحية البت في هذا النوع من الطلبات. الصلاحيات المطلوبة: ' . implode('، ', $required) . '.',
            ], 403);
        }

        try {
            $decision = $this->requests->decide($target, $user, $validated['outcome'], $validated['notes'] ?? null, [
                'approved_fields' => $validated['approved_fields'] ?? null,
            ]);
        } catch (\App\Exceptions\DecisionBlockedException $e) {
            // Refused at execution (e.g. a duplicate identity): nothing is issued and the request stays pending.
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details], 422);
        } catch (\App\Exceptions\RegistrationBlockedException $e) {
            // The enrolment was refused inside the decision transaction: nothing was issued, the request stays pending.
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'blockers' => $e->blockers], 422);
        }

        SystemAuditTrail::log(
            'ADMIN_REQUEST_DECIDED',
            "قرار {$decision->outcome} رقم {$decision->decision_number} على الطلب #{$target->id}",
            ['request_id' => $target->id, 'decision_number' => $decision->decision_number],
            $user->id,
            $target->branch_id,
            AdministrativeRequest::class,
            $target->id,
            ['status' => AdministrativeRequest::STATUS_PENDING],
            ['status' => $decision->outcome],
            'INFO',
            $request
        );

        return response()->json([
            'success' => true,
            'message' => "تم إصدار القرار الإداري رقم {$decision->decision_number}.",
            'decision' => $decision,
        ]);
    }
}
