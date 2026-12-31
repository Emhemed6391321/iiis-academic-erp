<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Models\Student;
use App\Models\StudentNote;
use App\Models\StudentBehavior;
use App\Models\ExcuseRequest;
use App\Models\StudentStatusHistory;
use App\Models\EnrollmentStatusRequest;
use App\Models\StudentAttendance;
use App\Models\StudentDocument;
use App\Models\Branch;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\SystemAuditTrail;
use App\Services\Attendance\WarningLockGuard;
use App\Services\StudentStateMachineService;
use App\Services\SecureFileVaultService;
use App\Services\StudentDocumentService;

class StudentFileController extends Controller
{
    // ===================================================================
    // SHOW — جلب الملف الكامل للطالب
    // ===================================================================

    public function show(Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('view', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك الاطلاع على ملف طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        SystemAuditTrail::log(
            eventType: 'STUDENT_FILE_VIEWED',
            modelType: Student::class,
            modelId: $student->id,
            description: "عرض الملف الأكاديمي الشامل للطالب: {$student->full_name} ({$student->academic_number}).",
            branchId: $student->branch_id,
            severity: 'INFO'
        );

        $student->load([
            'branch',
            'department',
            'currentStudyYear',
            'enrolledAcademicYear',
            'approver',
            'dataVerifier',
            'documents',
            'transfers.fromBranch',
            'transfers.toBranch',
            'legacyNumbers',
        ]);

        // إحصائيات الحضور
        $attendanceStats = StudentAttendance::where('student_id', $student->id)
            ->selectRaw("status, COUNT(*) as count")
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        // عدد المخالفات حسب المستوى
        $behaviorCounts = StudentBehavior::where('student_id', $student->id)
            ->selectRaw("warning_level, COUNT(*) as count")
            ->groupBy('warning_level')
            ->pluck('count', 'warning_level')
            ->toArray();

        // المستندات مُصنَّفة
        $documentsByType = $student->documents->groupBy('document_type');

        return response()->json([
            'success' => true,
            'student' => $student,
            'stats' => [
                'attendance' => $attendanceStats,
                'behaviors'  => $behaviorCounts,
                'docs_count' => $student->documents->count(),
            ],
            'documents_by_type' => $documentsByType,
            'interruption' => $student->interruption(),
            // بيانات مساعدة للـ dropdowns
            'meta' => [
                'academic_years' => AcademicYear::selectable()->orderBy('id', 'desc')->get(['id', 'name']),
                'branches'       => Branch::where('is_active', true)->get(['id', 'name', 'gender_type as gender']),
                'departments'    => Department::where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'study_years'    => StudyYear::orderBy('level_order')->get(['id', 'name', 'level_order']),
            ],
        ]);
    }

    // ===================================================================
    // TIMELINE — السجل الموحد للأحداث
    // ===================================================================

    public function getTimeline(Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('view', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك الاطلاع على سجل أحداث طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $timeline = StudentStatusHistory::where('student_id', $student->id)
            ->with('changedBy:id,name')
            ->orderBy('event_date', 'desc')->orderByDesc('id')
            ->get()
            ->map(fn($h) => [
                'id'       => $h->id,
                'date'     => $h->event_date?->format('Y-m-d'),
                'type'     => $h->event_type,
                'meta'     => $h->timeline_meta,
                'old'      => $h->old_status,
                'new'      => isset(Student::ENROLLMENT_STATUS_LABELS[$h->new_status]) ? (new Student(['academic_status' => $h->new_status]))->status_label : $h->new_status,
                'reason'   => $h->reason,
                'doc_path' => app(SecureFileVaultService::class)->urlFor($h->document_path),
                'by'       => $h->changedBy?->name ?? 'غير محدد',
                'extra'    => $h->meta,
            ]);

        return response()->json(['success' => true, 'timeline' => $timeline]);
    }

    // ===================================================================
    // NOTES — الملاحظات
    // ===================================================================

    public function getNotes(Student $student): JsonResponse
    {
        $notes = StudentNote::where('student_id', $student->id)
            ->with(['author:id,name', 'replier:id,name'])
            ->latest()
            ->get();
        return response()->json(['success' => true, 'notes' => $notes]);
    }

    public function addNote(Request $request, Student $student): JsonResponse
    {
        $request->validate(['note_text' => 'required|string|min:3|max:2000']);
        $note = StudentNote::create([
            'student_id' => $student->id,
            'note_text'  => $request->note_text,
            'created_by' => Auth::id(),
        ]);
        return response()->json(['success' => true, 'message' => 'تم تدوين الملاحظة بنجاح.', 'note' => $note->load('author')]);
    }

    // ===================================================================
    // BEHAVIORS — السلوكيات
    // ===================================================================

    public function getBehaviors(Student $student): JsonResponse
    {
        $behaviors = StudentBehavior::where('student_id', $student->id)
            ->with('logger:id,name')
            ->latest('violation_date')
            ->get();
        return response()->json(['success' => true, 'behaviors' => $behaviors]);
    }

    public function addBehavior(Request $request, Student $student): JsonResponse
    {
        $request->validate([
            'violation_type' => 'required|string|max:150',
            'warning_level'  => 'required|in:LEVEL_1,LEVEL_2,LEVEL_3',
            'description'    => 'nullable|string',
            'action_taken'   => 'nullable|string',
        ]);

        $behavior = StudentBehavior::create([
            'student_id'     => $student->id,
            'violation_type' => $request->violation_type,
            'warning_level'  => $request->warning_level,
            'description'    => $request->description,
            'action_taken'   => $request->action_taken,
            'violation_date' => now()->toDateString(),
            'logged_by'      => Auth::id(),
        ]);

        // تسجيل الحدث في السجل الموحد إذا كان المستوى الثاني أو الثالث
        if (in_array($request->warning_level, ['LEVEL_2', 'LEVEL_3'])) {
            $this->logEvent($student, 'STATUS_CHANGE', null, $student->academic_status,
                "مخالفة سلوكية - {$request->violation_type}", null,
                ['level' => $request->warning_level]
            );
        }

        $warning = '';
        if ($request->warning_level === 'LEVEL_3') {
            $warning = ' ⚠️ تحذير: هذه مخالفة من المستوى الثالث — قد تستوجب إجراءات إدارية صارمة.';
        }

        return response()->json([
            'success'  => true,
            'message'  => 'تم تسجيل المخالفة السلوكية بنجاح.' . $warning,
            'behavior' => $behavior->load('logger'),
        ]);
    }

    // ===================================================================
    // EXCUSES — الأعذار
    // ===================================================================

    public function getExcuses(Student $student): JsonResponse
    {
        $excuses = ExcuseRequest::where('student_id', $student->id)
            ->with('submitter:id,name')
            ->latest()
            ->get();
        return response()->json(['success' => true, 'excuses' => $excuses]);
    }

    private function fileRejected(?string $message, string $field): JsonResponse
    {
        return response()->json(['success' => false, 'code' => 'FILE_REJECTED', 'message' => $message, 'field' => $field], 422);
    }

    public function addExcuse(Request $request, Student $student): JsonResponse
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date'   => 'nullable|date|after_or_equal:start_date',
            'reason'     => 'required|string|min:5',
            'document'   => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $stored = app(SecureFileVaultService::class)->storeSecure($request->file('document'), 'students/excuses', $student->branch_id);
        if (!$stored['success']) {
            return $this->fileRejected($stored['error'], 'document');
        }
        $path = $stored['path'];

        $excuse = ExcuseRequest::create([
            'student_id'      => $student->id,
            'start_date'      => $request->start_date,
            'end_date'        => $request->end_date ?? $request->start_date,
            'reason'          => $request->reason,
            'attachment_path' => $path,
            'status'          => 'PENDING',
            'submitted_by'    => Auth::id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم تقديم طلب العذر بنجاح وهو قيد المراجعة.',
            'excuse'  => $excuse->load('submitter'),
        ]);
    }

    public function getAllExcuses(Request $request): JsonResponse
    {
        $user = Auth::user();
        $status = $request->query('status');
        $query = ExcuseRequest::with(['student.branch', 'submitter:id,name', 'reviewer:id,name']);

        // MED-5: Branch isolation — branch users see only their branch's excuses
        if ($user && !$user->hasGlobalAccessScope() && !empty($user->branch_id)) {
            $query->whereHas('student', fn($q) => $q->where('branch_id', $user->branch_id));
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $excuses = $query->latest()->get();
        return response()->json(['success' => true, 'data' => $excuses, 'excuses' => $excuses]);
    }

    public function reviewExcuse(Request $request, ExcuseRequest $excuse): JsonResponse
    {
        $request->validate([
            'status'       => 'required|in:APPROVED,REJECTED',
            'review_notes' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        $student = Student::withoutGlobalScopes()->find($excuse->student_id);
        if (!$user || !$student || (!$user->hasGlobalAccessScope() && (int) $user->branch_id !== (int) $student->branch_id)) {
            return response()->json([
                'success' => false,
                'message' => 'لا تملك صلاحية البت في عذر طالب من فرع آخر.',
            ], 403);
        }

        if ($excuse->status !== 'PENDING') {
            return response()->json([
                'success' => false,
                'message' => 'تم البت في هذا العذر مسبقاً.',
            ], 422);
        }

        DB::transaction(function () use ($request, $excuse, $student, $user) {
            // Only a PENDING excuse can be decided; the guarded update stops a double decision.
            $updated = ExcuseRequest::where('id', $excuse->id)->where('status', 'PENDING')->update([
                'status'       => $request->status,
                'reviewed_by'  => $user->id,
                'review_notes' => $request->review_notes,
            ]);
            if (!$updated) {
                return;
            }

            if ($request->status === 'APPROVED') {
                // Unexcused absence inside the excuse dates becomes excused absence. PRESENT and LATE rows stay as they are.
                $rows = StudentAttendance::withoutGlobalScopes()
                    ->where('student_id', $excuse->student_id)
                    // the column holds "2026-12-31 00:00:00", so a bare date as the upper bound would leave the last day out
                    ->whereDate('record_date', '>=', $excuse->start_date->toDateString())
                    ->whereDate('record_date', '<=', ($excuse->end_date ?? $excuse->start_date)->toDateString())
                    ->whereIn('status', ['ABSENT', 'ABSENT_UNEXCUSED'])
                    ->get(['id', 'record_date', 'status']);

                if ($rows->isNotEmpty()) {
                    StudentAttendance::withoutGlobalScopes()
                        ->whereIn('id', $rows->pluck('id'))
                        ->update(['status' => 'EXCUSED', 'updated_by' => $user->id]);
                }

                SystemAuditTrail::log(
                    eventType: 'EXCUSE_APPROVED',
                    description: "اعتماد عذر الطالب {$student->full_name} وتحويل {$rows->count()} يوم غياب إلى غياب بعذر.",
                    payload: [
                        'excuse_id'      => $excuse->id,
                        'student_id'     => $student->id,
                        'attendance_ids' => $rows->pluck('id')->all(),
                        'dates'          => $rows->pluck('record_date')->map(fn ($d) => (string) $d)->all(),
                    ],
                    userId: $user->id,
                    branchId: $student->branch_id,
                    modelType: ExcuseRequest::class,
                    modelId: $excuse->id,
                );
            }
        });

        $excuse->refresh();

        return response()->json([
            'success' => true,
            'message' => $request->status === 'APPROVED' ? 'تم اعتماد العذر الطبي/الرسمي بنجاح.' : 'تم رفض طلب العذر.',
            'excuse'  => $excuse->load(['student.branch', 'submitter:id,name', 'reviewer:id,name']),
        ]);
    }


    // ===================================================================
    // ATTENDANCE — الحضور والغياب
    // ===================================================================

    public function getAttendance(Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('view', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك الاطلاع على حضور طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $records = StudentAttendance::where('student_id', $student->id)
            ->with('recorder:id,name')
            ->latest('record_date')
            ->limit(100)
            ->get();

        $summary = StudentAttendance::where('student_id', $student->id)
            ->selectRaw("status, COUNT(*) as count")
            ->groupBy('status')
            ->pluck('count', 'status');

        return response()->json(['success' => true, 'records' => $records, 'summary' => $summary]);
    }

    public function addAttendance(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('update', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك رصد حضور لطالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $request->validate([
            'record_date'    => 'required|date',
            'status'         => 'required|in:PRESENT,ABSENT,LATE,EXCUSED',
            'absence_reason' => 'nullable|string',
        ]);

        $guard = app(WarningLockGuard::class);
        $oldStatus = StudentAttendance::where('student_id', $student->id)->forDate($request->record_date)->value('status');
        $decision = $guard->decide($user, $student, $request->record_date, $oldStatus, $request->status);
        if ($decision === WarningLockGuard::LOCKED) {
            return response()->json([
                'success' => false,
                'code'    => WarningLockGuard::CODE,
                'message' => WarningLockGuard::MESSAGE,
            ], 422);
        }

        $attendance = StudentAttendance::updateOrCreate(
            ['student_id' => $student->id, 'record_date' => $request->record_date],
            [
                'status'         => $request->status,
                'absence_reason' => $request->absence_reason,
                'recorded_by'    => Auth::id(),
            ]
        );

        if ($decision === WarningLockGuard::OVERRIDE) {
            $guard->recordOverride($user, $student, $request->record_date, $oldStatus, $request->status);
        }

        return response()->json([
            'success'    => true,
            'message'    => 'تم تسجيل الحضور بنجاح.',
            'attendance' => $attendance,
        ]);
    }

    // ===================================================================
    // DOCUMENTS — المستندات
    // ===================================================================

    public function uploadDocument(Request $request, Student $student): JsonResponse
    {
        $allowedTypes = array_keys(StudentDocument::DOCUMENT_TYPES);

        $request->validate([
            'document_type'   => 'required|string|in:' . implode(',', $allowedTypes),
            'document'        => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'document_base64' => 'nullable|string',
            'captured_photo'  => 'nullable|string',
            'notes'           => 'nullable|string|max:500',
        ]);

        // الملف المرفوع أو الصورة الملتقطة بالكاميرا (تأتي باسم captured_photo من الواجهة)
        $capturedData = $request->input('document_base64') ?: $request->input('captured_photo');

        if (!$request->hasFile('document') && empty($capturedData)) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى اختيار ملف بصيغة (PDF / JPG / PNG) أو التقاط صورة بالكاميرا.',
            ], 422);
        }

        $user = Auth::user();
        if ($user && $user->cannot('create', [StudentDocument::class, $student])) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك رفع مستندات لطالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $hasUpload = $request->hasFile('document');
        $input = $hasUpload ? $request->file('document') : $capturedData;
        $originalName = $hasUpload ? $request->file('document')->getClientOriginalName() : 'capture_' . time() . '.jpg';

        $result = app(StudentDocumentService::class)->store(
            $student,
            $request->document_type,
            $input,
            $originalName,
            $request->notes,
            Auth::id() ?? 1
        );

        if (!$result['success']) {
            return response()->json(['success' => false, 'message' => $result['message']], 422);
        }

        $doc = $result['document'];
        $typeLabel = $doc->type_label;
        $replaced = $result['replaced'];

        $this->logEvent(
            $student,
            $replaced ? 'DOCUMENT_REPLACE' : 'DOCUMENT_UPLOAD',
            null,
            null,
            $replaced ? "تم استبدال مستند: {$typeLabel}" : "تم رفع وإرفاق مستند: {$typeLabel}",
            $doc->file_path,
            [
                'document_id'   => $doc->id,
                'document_type' => $request->document_type,
                'original_name' => $originalName,
                'file_size'     => $doc->file_size,
                'mime_type'     => $doc->mime_type,
            ]
        );

        return response()->json([
            'success'  => true,
            'message'  => ($replaced ? 'تم استبدال وتحديث المستند بنجاح.' : 'تم رفع وإرفاق المستند بملف الطالب بنجاح.'),
            'document' => $doc,
            'url'      => $doc->file_url,
        ]);
    }

    public function deleteDocument(Request $request, Student $student, StudentDocument $document): JsonResponse
    {
        if ($document->student_id !== $student->id) {
            return response()->json(['success' => false, 'message' => 'هذا المستند لا ينتمي لهذا الطالب.'], 403);
        }

        $user = Auth::user();
        if ($user && $user->cannot('delete', $document)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك حذف مستندات لطالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $typeLabel = $document->type_label;
        $filePath = $document->file_path;

        if (str_starts_with((string)$filePath, 'secure_vault/')) {
            Storage::disk('local')->delete($filePath);
        } else {
            Storage::disk('public')->delete($filePath);
        }
        $document->delete();

        // The student row must not keep pointing at the file that was just removed.
        if ($document->document_type === 'PERSONAL_PHOTO' && $student->profile_photo_path === $filePath) {
            $student->update(['profile_photo_path' => null]);
        } elseif ($document->document_type === 'DISABILITY_MEDICAL_REP' && $student->medical_report_path === $filePath) {
            $student->update(['medical_report_path' => null]);
        }

        // US8: removing the medical report removes the computer exemption (derived flag).
        app(\App\Services\Registration\ComputerExemptionService::class)->sync($student);

        $this->logEvent(
            $student,
            'DOCUMENT_DELETE',
            null,
            null,
            "تم حذف المستند: {$typeLabel}",
            null,
            ['document_type' => $document->document_type]
        );

        return response()->json(['success' => true, 'message' => 'تم حذف المستند وتوثيق العملية بالسجل.']);
    }

    // ===================================================================
    // STATUS CHANGE — تغيير الحالة مباشرة
    // ===================================================================

    public function changeStatus(Request $request, Student $student, StudentStateMachineService $stateMachine): JsonResponse
    {
        $user = Auth::user();

        $request->validate([
            'new_status' => 'required|in:NEW_DRAFT,PENDING_HQ,ENROLLED_ACTIVE,SUSPENDED,DISCONTINUED,TRANSFERRED,GRADUATED,EXPELLED',
            'reason'     => 'required|string|min:5|max:1000',
            'document'   => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ], [
            'reason.required' => 'اكتب سبب تغيير الحالة.', 'reason.min' => 'سبب تغيير الحالة 5 أحرف على الأقل.',
        ]);

        // R-3 (client decision): a branch never changes the status directly; it files a central request.
        if (! $user->hasGlobalAccessScope()) {
            return $this->useRequestFlow('status-request', $this->centralStatusRequestFor((string) $request->new_status), (string) $request->new_status);
        }

        $docPath = null;
        if ($request->hasFile('document')) {
            $vaultResult = app(SecureFileVaultService::class)->storeSecure(
                $request->file('document'),
                "students/{$student->id}/status_transitions",
                $student->branch_id
            );
            $docPath = $vaultResult['path'] ?? null;
        }

        try {
            $oldStatus = $student->academic_status;
            // US4.2 decision-only hook: the transition and its numbered decision commit or roll back together.
            [$student, $decision] = DB::transaction(function () use ($stateMachine, $student, $request, $docPath, $user, $oldStatus) {
                $updated = $stateMachine->transition(
                    student: $student,
                    targetStatus: $request->new_status,
                    reason: $request->reason,
                    documentPath: $docPath,
                    user: $user
                );
                $issued = app(\App\Services\AdminRequests\DecisionIssuer::class)->issueDirect('ENROLLMENT_STATUS_CHANGE', [
                    'student' => $updated,
                    'justification' => (string) $request->reason,
                    'payload' => ['old' => $oldStatus, 'new' => $request->new_status],
                ], 'APPROVED', $user, (string) $request->reason);

                return [$updated, $issued];
            });

            return response()->json([
                'success' => true,
                'message' => 'تم تغيير حالة الطالب بنجاح وتوثيقه في السجل.',
                'student' => $student->only(['id', 'academic_status', 'status_label']),
                'interruption' => $student->interruption(),
                'decision' => $this->decisionSummary($decision),
            ]);
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        }
    }

    // ===================================================================
    // STUDY TYPE CHANGE — تغيير صفة القيد
    // ===================================================================

    public function changeStudyType(Request $request, Student $student): JsonResponse
    {
        $request->validate([
            'new_type'   => 'required|in:REGULAR,INTISAB',
            'reason'     => 'required|string|min:5',
            'ref_number' => 'nullable|string',
        ]);

        // R-3 (client decision): a branch never changes the study type directly; it files a central request.
        $user = Auth::user();
        if ($user && ! $user->hasGlobalAccessScope()) {
            return $this->useRequestFlow('study-type-request', ['track' => 'system', 'new_type' => (string) $request->new_type]);
        }

        if ($student->study_type === $request->new_type) {
            return response()->json(['success' => false, 'message' => 'الطالب مسجل بهذه الصفة بالفعل.'], 422);
        }

        $oldType = $student->study_type;

        $decision = null;
        DB::transaction(function () use ($student, $request, $oldType, &$decision) {
            $student->update(['study_type' => $request->new_type]);
            $this->logEvent($student, 'SYSTEM_CHANGE', $oldType, $request->new_type, $request->reason, null, [
                'ref_number' => $request->ref_number,
            ]);
            // US4.2 decision-only hook: the direct change is numbered in the same transaction; its effect is unchanged.
            $decision = app(\App\Services\AdminRequests\DecisionIssuer::class)->issueDirect('ENROLLMENT_TYPE_CHANGE', [
                'student' => $student,
                'justification' => (string) $request->reason,
                'payload' => ['old' => $oldType, 'new' => $request->new_type, 'ref_number' => $request->ref_number],
            ], 'APPROVED', Auth::user(), (string) $request->reason);
        });

        return response()->json([
            'success' => true,
            'message' => 'تم تغيير صفة القيد بنجاح.',
            'student' => $student->fresh()->only(['id', 'study_type', 'study_type_label']),
            'decision' => $this->decisionSummary($decision),
        ]);
    }

    /**
     * R-3 (client decision, tasks T059/T062): the 403 a branch gets for a direct status or study-type change. It names the
     * central request the screen must file (`central_request`, the same shape POST /student-workflow/submit takes), so the
     * existing button can file it with the reason the user typed. `central_request` is null when no central track exists.
     */
    private function useRequestFlow(string $flow, ?array $central, ?string $newStatus = null): JsonResponse
    {
        $message = $flow === 'study-type-request'
            ? 'تغيير صفة القيد لا يُنفَّذ مباشرة من الفرع؛ يُرفع طلب تغيير صفة القيد إلى الإدارة العامة بالسبب المكتوب، وتصدر الإدارة قرارها برقم.'
            : ($central
                ? 'تغيير حالة القيد لا يُنفَّذ مباشرة من الفرع؛ يُرفع طلب ' . (new EnrollmentStatusRequest(['request_type' => $central['request_type']]))->getTypeLabel() . ' إلى الإدارة العامة بالسبب المكتوب، وتصدر الإدارة قرارها برقم.'
                : 'هذه الحالة لا يوجد لها طلب مركزي آلي بعد؛ يُرفع الأمر إلى الإدارة العامة بكتاب رسمي. (الحالة المطلوبة: ' . $newStatus . ')');

        return response()->json([
            'success' => false,
            'code' => 'USE_REQUEST_FLOW',
            'flow' => $flow,
            'central_request' => $central,
            'message' => $message,
        ], 403);
    }

    /** Status -> central track: suspension is a PAUSE request, return to enrolment a RENEWAL request, interruption a DISCONTINUE request; others have none yet. */
    private function centralStatusRequestFor(string $newStatus): ?array
    {
        return match ($newStatus) {
            'SUSPENDED' => ['track' => 'status', 'request_type' => 'PAUSE'],
            'ENROLLED_ACTIVE' => ['track' => 'status', 'request_type' => 'RENEWAL'],
            'DISCONTINUED' => ['track' => 'status', 'request_type' => 'DISCONTINUE'],
            default => null,
        };
    }

    // ===================================================================
    // ENROLLMENT STATUS REQUEST — طلب إيقاف/تجديد (Option B)
    // ===================================================================

    public function submitStatusRequest(Request $request, Student $student, StudentStateMachineService $stateMachine): JsonResponse
    {
        // feature 005 US7 (FR-036): no movement before the previous year's record is rolled over (inert while the module is closed)
        app(\App\Services\Rollover\RolloverGate::class)->assertStudentMovable($student, Auth::user());

        $request->validate([
            'request_type'           => 'required|in:PAUSE,RENEWAL',
            'target_academic_year_id'=> 'nullable|exists:academic_years,id',
            'reason'                 => 'required|string|min:10',
            'document'               => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $user = Auth::user();
        $targetStatus = ($request->request_type === 'PAUSE') ? 'SUSPENDED' : 'ENROLLED_ACTIVE';

        try {
            $statusRequest = $stateMachine->submitStatusChangeRequest(
                student: $student,
                requestedStatus: $targetStatus,
                reason: $request->reason,
                documentFile: $request->file('document'),
                requester: $user
            );

            if ($request->filled('target_academic_year_id')) {
                $statusRequest->update(['target_academic_year_id' => $request->target_academic_year_id]);
            }

            return response()->json([
                'success' => true,
                'message' => 'تم رفع طلب ' . ($request->request_type === 'PAUSE' ? 'الإيقاف' : 'التجديد') . ' بنجاح وهو قيد المراجعة المركزية.',
                'request' => $statusRequest,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function getStatusRequests(Student $student): JsonResponse
    {
        $requests = EnrollmentStatusRequest::where('student_id', $student->id)
            ->with(['creator:id,name', 'targetYear:id,name'])
            ->latest()
            ->get();
        return response()->json(['success' => true, 'requests' => $requests]);
    }

    // ===================================================================
    // APPROVE / REVOKE DATA — الاعتماد والتوثيق
    // ===================================================================

    public function approveData(Student $student): JsonResponse
    {
        // MED-8: Only HQ users or those with APPROVE_STUDENT_DATA permission can approve
        $user = Auth::user();
        if (!$user || (!$user->hasGlobalAccessScope() && !$user->hasPermission('APPROVE_STUDENT_DATA'))) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: اعتماد بيانات الطالب محصور في مسؤولي الإدارة العامة أو من يملك صلاحية خاصة.',
            ], 403);
        }

        if ($student->is_data_approved) {
            return response()->json(['success' => false, 'message' => 'البيانات معتمدة مسبقاً.'], 422);
        }

        $docService = app(\App\Services\StudentDocumentService::class);
        $blockMessage = $docService->approvalBlockMessage($student, 'approve-data');
        if ($blockMessage !== null) {
            return response()->json([
                'success' => false,
                'message' => $blockMessage,
                'blockers' => $docService->approvalBlockers($student),
                'redirect_student_id' => $student->id,
            ], 422);
        }

        $student->update([
            'approved_by' => Auth::id(),
            'approved_at' => now(),
        ]);

        SystemAuditTrail::log(
            eventType: 'STUDENT_DATA_APPROVED',
            modelType: Student::class,
            modelId: $student->id,
            description: "اعتماد وتوثيق بيانات الطالب: {$student->full_name} ({$student->academic_number}).",
            branchId: $student->branch_id,
            newValues: ['approved_by' => $user->id, 'approved_at' => now()->toIso8601String()],
            severity: 'CRITICAL'
        );

        return response()->json(['success' => true, 'message' => 'تم اعتماد بيانات الطالب بنجاح.']);
    }

    public function revokeData(Student $student): JsonResponse
    {
        // MED-8: Only HQ users or those with APPROVE_STUDENT_DATA permission can revoke
        $user = Auth::user();
        if (!$user || (!$user->hasGlobalAccessScope() && !$user->hasPermission('APPROVE_STUDENT_DATA'))) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: فك الاعتماد محصور في مسؤولي الإدارة العامة أو من يملك صلاحية خاصة.',
            ], 403);
        }

        $student->update(['approved_by' => null, 'approved_at' => null]);

        SystemAuditTrail::log(
            eventType: 'STUDENT_DATA_APPROVAL_REVOKED',
            modelType: Student::class,
            modelId: $student->id,
            description: "إلغاء وفك اعتماد بيانات الطالب: {$student->full_name} ({$student->academic_number}).",
            branchId: $student->branch_id,
            severity: 'WARNING'
        );

        return response()->json(['success' => true, 'message' => 'تم فك اعتماد البيانات.']);
    }

    public function verifyData(Student $student): JsonResponse
    {
        // التحقق من اكتمال البيانات والمستندات الإلزامية بحسب جنسية الطالب
        $docService = app(\App\Services\StudentDocumentService::class);
        $blockMessage = $docService->approvalBlockMessage($student, 'verify-data');
        if ($blockMessage !== null) {
            return response()->json([
                'success' => false,
                'message' => $blockMessage,
                'blockers' => $docService->approvalBlockers($student),
                'redirect_student_id' => $student->id,
            ], 422);
        }

        $student->update([
            'data_verified_by' => Auth::id(),
            'data_verified_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'تم توثيق بيانات الطالب بنجاح.']);
    }

    // ===================================================================
    // TRANSFER — نقل الطالب
    // ===================================================================

    /**
     * The numbered decision as the direct-change responses return it (additive field; the screens ignore unknown keys).
     */
    private function decisionSummary($decision): ?array
    {
        if (! $decision) {
            return null;
        }

        return [
            'id' => $decision->id,
            'decision_number' => $decision->decision_number,
            'decision_type' => $decision->decision_type,
            'outcome' => $decision->outcome,
            'issued_at' => $decision->issued_at?->toIso8601String(),
        ];
    }

    public function transferStudent(Request $request, Student $student): JsonResponse
    {
        // feature 005 US7 (FR-036): no movement before the previous year's record is rolled over (inert while the module is closed)
        app(\App\Services\Rollover\RolloverGate::class)->assertStudentMovable($student, Auth::user());

        $request->validate([
            'to_branch_id' => 'required|exists:branches,id|different:from_branch_id',
            'reason'       => 'required|string|min:5',
        ]);

        if ($student->branch_id == $request->to_branch_id) {
            return response()->json(['success' => false, 'message' => 'الطالب مسجل في هذا الفرع بالفعل.'], 422);
        }

        // Branch users never move a student directly. Their request goes through the transfer handshake:
        // the receiving branch accepts, then HQ approves and the student moves.
        $user = Auth::user();
        if ($user && !$user->hasGlobalAccessScope()) {
            $transfer = app(\App\Services\StudentTransferWorkflow::class)->initiateTransfer(
                $student,
                (int) $request->to_branch_id,
                (string) $request->reason,
                $user
            );

            return response()->json([
                'success' => true,
                'message' => 'تم رفع طلب النقل. ينتقل الطالب بعد قبول الفرع المستقبل واعتماد الإدارة العامة.',
                'transfer_id' => $transfer->id,
            ], 202);
        }

        $docPath   = null;
        $oldBranch = $student->branch_id;

        if ($request->hasFile('document')) {
            $stored = app(SecureFileVaultService::class)->storeSecure($request->file('document'), 'students/transfers', $student->branch_id);
            if (!$stored['success']) {
                return $this->fileRejected($stored['error'], 'document');
            }
            $docPath = $stored['path'];
        }

        $decision = null;
        try {
        DB::transaction(function () use ($student, $request, $oldBranch, $docPath, &$decision) {
            // تسجيل سجل النقل
            $transfer = \App\Models\StudentTransfer::create([
                'student_id'    => $student->id,
                'from_branch_id'=> $oldBranch,
                'to_branch_id'  => $request->to_branch_id,
                'reason'        => $request->reason,
                'status'        => 'APPROVED',
                'requested_by'  => Auth::id(),
                'approved_by'   => Auth::id(),
                'approved_at'   => now(),
            ]);

            // تحديث فرع الطالب
            $student->update(['branch_id' => $request->to_branch_id]);
            app(\App\Services\Academic\EnrollmentLedger::class)->moveToBranch($student, (int) $request->to_branch_id, 'نقل الطالب إلى فرع آخر: ' . $request->reason, Auth::id());

            // تسجيل في السجل الموحد
            $this->logEvent($student, 'TRANSFER', (string)$oldBranch, (string)$request->to_branch_id, $request->reason, $docPath, [
                'from_branch_id' => $oldBranch,
                'to_branch_id'   => $request->to_branch_id,
            ]);
            // US4.1 decision-only hook: the direct transfer carries its numbered TRANSFER decision in the same transaction.
            $decision = app(\App\Services\AdminRequests\DecisionIssuer::class)->issue('TRANSFER', [
                'type' => 'student_transfers',
                'id' => (int) $transfer->id,
                'student' => $student,
                'branch_id' => $oldBranch,
                'summary' => "نقل الطالب من الفرع #{$oldBranch} إلى الفرع #{$request->to_branch_id}: {$request->reason}",
                // R-5: the receiving branch sees the decision as well, as in StudentTransferWorkflow
                'payload' => ['counterparty_branch_id' => (int) $request->to_branch_id],
            ], 'APPROVED', Auth::user(), (string) $request->reason);
        });
        } catch (\App\Exceptions\Academic\EnrollmentLedgerException $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage() . ' لم يُحفظ شيء.'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم نقل الطالب بنجاح وتوثيق العملية في السجل.',
            'student' => $student->fresh(['branch'])->only(['id', 'branch_id', 'branch']),
            'decision' => $this->decisionSummary($decision),
        ]);
    }

    // ===================================================================
    // ACADEMIC PLACEMENT — تحديث التنسيب الأكاديمي (المرحلة والقسم)
    // ===================================================================

    public function changeAcademicPlacement(Request $request, Student $student): JsonResponse
    {
        $request->validate([
            'current_study_year_id' => 'required|exists:study_years,id',
            'department_id'         => 'required|exists:departments,id',
            'reason'                => 'required|string|min:3',
        ], [
            'current_study_year_id.required' => 'المرحلة الدراسية مطلوبة.',
            'department_id.required'         => 'القسم التخصصي مطلوب.',
            'reason.required'                => 'سبب التعديل والتنسيب مطلوب.',
        ]);

        $oldStudyYear = $student->currentStudyYear?->name ?? 'غير محدد';
        $oldDept = $student->department?->name ?? 'غير محدد';

        $oldSyId = $student->current_study_year_id;
        $oldDepId = $student->department_id;

        $student->update([
            'current_study_year_id' => $request->current_study_year_id,
            'department_id'         => $request->department_id,
        ]);

        $newStudent = $student->fresh(['currentStudyYear', 'department', 'branch']);
        $newStudyYear = $newStudent->currentStudyYear?->name ?? 'غير محدد';
        $newDept = $newStudent->department?->name ?? 'غير محدد';

        // تسجيل في السجل الموحد
        $this->logEvent(
            $student,
            'ACADEMIC_PLACEMENT_CHANGE',
            "{$oldStudyYear} / {$oldDept}",
            "{$newStudyYear} / {$newDept}",
            $request->reason,
            null,
            [
                'old_study_year_id' => $oldSyId,
                'new_study_year_id' => $request->current_study_year_id,
                'old_department_id' => $oldDepId,
                'new_department_id' => $request->department_id,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث التنسيب الأكاديمي (المرحلة والقسم) بنجاح وتوثيقه في سجل الطالب.',
            'student' => $newStudent,
        ]);
    }

    // ===================================================================
    // SMS — إرسال بيانات ولي الأمر (Placeholder)
    // ===================================================================

    public function sendGuardianCredentials(Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && !$user->hasGlobalAccessScope() && !empty($user->branch_id)
            && (int) $student->branch_id !== (int) $user->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'لا تملك صلاحية التعامل مع طالب من فرع آخر.',
            ], 404);
        }

        // No SMS provider is connected yet, so nothing is sent and the answer must not claim it was.
        return response()->json([
            'success' => false,
            'code' => 'NOT_AVAILABLE',
            'message' => 'إرسال الرسائل النصية غير متاح بعد. لم يُرسل شيء.',
        ], 501);
    }

    // ===================================================================
    // Private Helper — تسجيل الأحداث في السجل الموحد
    // ===================================================================

    private function logEvent(
        Student $student,
        string $eventType,
        ?string $oldValue,
        ?string $newValue,
        ?string $reason,
        ?string $docPath,
        array $meta = []
    ): void {
        StudentStatusHistory::create([
            'student_id'    => $student->id,
            'event_type'    => $eventType,
            'old_status'    => $oldValue,
            'new_status'    => $newValue,
            'reason'        => $reason,
            'document_path' => $docPath,
            'meta'          => $meta ?: null,
            'changed_by'    => Auth::id(),
            'event_date'    => now(),
        ]);
    }
}
