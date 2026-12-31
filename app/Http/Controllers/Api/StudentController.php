<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Exceptions\DeletionBlockedException;
use App\Http\Concerns\RespondsToBlockedDeletion;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\DeletionGuard;
use App\Models\BranchNotice;
use App\Models\Nationality;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\AdministrativeRequest;
use App\Models\SystemAuditTrail;
use App\Rules\AdmissionAgeRule;
use App\Services\AcademicNumberGeneratorService;
use App\Services\AdministrativeRequestService;
use App\Services\Registration\RegistrationRequirementResolver;
use App\Services\Registration\RegistrationRoutingService;
use App\Services\Registration\RegistrationSubmissionService;
use App\Services\SecureFileVaultService;
use App\Services\StudentDocumentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class StudentController extends Controller
{
    use RespondsToBlockedDeletion;

    /** These text columns are NOT NULL in the database: an optional blank is stored as ''. */
    private const BLANK_TEXT_COLUMNS = ['mother_name', 'phone', 'guardian_phone'];

    protected AcademicNumberGeneratorService $numberGenerator;

    public function __construct(AcademicNumberGeneratorService $numberGenerator)
    {
        $this->numberGenerator = $numberGenerator;
    }

    /**
     * خيارات نموذج القبول الموحد (الفروع، الشُعب، المراحل، الأعوام) في طلب خفيف واحد.
     * الفروع محصورة بفرع المستخدم لغير المستويات المركزية.
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = Auth::user();

        $branches = Branch::where('is_active', true)->orderBy('name');
        if ($user && !$user->hasGlobalAccessScope() && $user->branch_id) {
            $branches->where('id', $user->branch_id);
        }

        return response()->json([
            'success' => true,
            'branches' => $branches->get(['id', 'name', 'code', 'gender_type']),
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'study_years' => StudyYear::orderBy('level_order')->get(['id', 'name', 'level_order']),
            'academic_years' => AcademicYear::selectable()->orderBy('id', 'desc')->get(['id', 'name', 'code', 'is_current']),
            'current_academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
        ]);
    }

    /**
     * List students with filtering. Branch users are automatically restricted via BranchScope.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Student::with(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear']);

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('first_name', 'like', "%{$s}%")
                  ->orWhere('family_name', 'like', "%{$s}%")
                  ->orWhere(fn ($n) => $n->whereNameMatches((string) $s))
                  ->orWhere('national_id', 'like', "%{$s}%")
                  ->orWhere('academic_number', 'like', "%{$s}%")
                  ->orWhere('ministry_student_id', 'like', "%{$s}%")
                  // the permanent legacy study number (feature 007): prefix match, so the main search box finds it
                  ->orWhereIn('id', DB::table('legacy_study_numbers')->whereNull('import_voided_at')->where('number', 'like', str_replace(['%', '_'], ['', ''], $s) . '%')->select('student_id'));
            });
        }

        if ($request->filled('legacy_number')) {
            // prefix match on the permanent legacy study number (feature 007); BranchScope still applies to the students
            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->legacy_number)) . '%';
            $query->whereIn('id', DB::table('legacy_study_numbers')->whereNull('import_voided_at')->whereRaw("number like ? escape '\\'", [$like])->select('student_id'));
        }

        if ($request->filled('academic_status')) {
            $query->where('academic_status', $request->academic_status);
        }

        if ($request->filled('study_year_id')) {
            $query->where('current_study_year_id', $request->study_year_id);
        }

        if ($request->filled('branch_id') && $request->branch_id !== 'all') {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('is_archived') && $request->is_archived !== 'all') {
            $query->where('is_archived', filter_var($request->is_archived, FILTER_VALIDATE_BOOLEAN));
        } elseif ($request->get('tab') === 'archived') {
            $query->where('is_archived', true);
        } elseif (!$request->filled('is_archived') && !$request->filled('search')) {
            $query->where('is_archived', false);
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('id', 'desc')->paginate(25),
        ]);
    }

    /**
     * Get single student details (used by Student File & Card Print module).
     */
    public function show(Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('view', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك الاطلاع على بيانات طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'student' => $student->load([
                'branch',
                'department',
                'currentStudyYear',
                'enrolledAcademicYear',
                'approver',
                'documents',
                'legacyNumbers',
            ]),
        ]);
    }

    /**
     * Registers a new student and automatically creates their official enrollment number.
     */
    public function store(Request $request): JsonResponse
    {
        return $this->register($request, false);
    }

    /**
     * One pipeline for both entry points: POST /students (direct enrolment, or 409 EXCEPTIONAL_REQUIRED when the case
     * needs central approval) and POST /students/exceptional-registration (saves the file as PENDING_HQ + one request).
     */
    public function register(Request $request, bool $exceptional): JsonResponse
    {
        $user = Auth::user();

        // US9 / FR-036: with the flag on, a user without students.approve_branch saves drafts only (release default: off).
        if (! RegistrationSubmissionService::canApprove($user)) {
            return response()->json([
                'success' => false,
                'code' => 'APPROVAL_NOT_ALLOWED',
                'message' => 'لا تملك صلاحية اعتماد التسجيل من الفرع (students.approve_branch). يمكنك حفظ الملف كمسودة فقط.',
            ], 403);
        }

        $submission = app(RegistrationSubmissionService::class);
        $routing = app(RegistrationRoutingService::class);
        $windowBranch = (int) ($this->ruleBranchId($request, $user) ?? 1);

        // The REGISTRATION window is no longer a 403 (FR-023): a closed window routes an ordinary file to the exceptional path.
        // Every refusal of the window is still written to the audit trail, and a super_admin override is audited too.
        $windowStatus = $routing->windowStatus($user, $windowBranch);
        if ($windowStatus !== null) {
            SystemAuditTrail::log(
                eventType: 'UNAUTHORIZED_ACCESS_ATTEMPT',
                description: 'فترة التسجيل غير مفتوحة لهذا الفرع (' . $windowStatus . ')؛ أُحيل الطلب إلى مسار الاستثناء.',
                payload: ['window_type' => 'REGISTRATION', 'window_status' => $windowStatus, 'path' => $request->path()],
                userId: $user?->id,
                branchId: $windowBranch,
                severity: 'WARNING',
            );
        } elseif ($user && $user->isSuperAdmin() && $routing->rawWindowStatus($windowBranch) !== null) {
            SystemAuditTrail::log(
                eventType: 'OPERATIONAL_WINDOW_OVERRIDE',
                description: 'تجاوز طارئ لفترة التسجيل بواسطة المدير العام',
                payload: ['window_type' => 'REGISTRATION', 'window_status' => $routing->rawWindowStatus($windowBranch), 'path' => $request->path()],
                userId: $user->id,
                branchId: $windowBranch,
                severity: 'WARNING',
            );
        }

        // The Libyan category fixes the nationality and, with a national ID, the gender. Done before validation so the age rule sees the gender.
        $this->applyLibyanNationalityAndGender($request);

        // The exceptional path answers 409 for an identity that already has a student or a pending request.
        if ($exceptional) {
            $duplicate = $submission->findDuplicateIdentity(AdministrativeRequestService::normalizeIdentity($request->all()));
            if ($duplicate) {
                return response()->json([
                    'success' => false,
                    'code' => 'DUPLICATE_IDENTITY',
                    'message' => $duplicate['type'] === 'student'
                        ? 'يوجد طالب مسجل بالهوية نفسها (' . $duplicate['ref'] . ')، ولا يُسمح بتكرار القيد. إن كان ملفه مرفوضاً فأعد رفعه من ملفه.'
                        : 'يوجد طلب معلق بالهوية نفسها (' . $duplicate['ref'] . ')، ولا يُرفع طلب مكرر.',
                    'existing' => $duplicate,
                ], 409);
            }
        }

        // Approved legacy HQ requests that may waive a rule. Each one is only honoured for the identity it was issued for.
        $ageExemption = $this->approvedExceptionFor($request, AdministrativeRequest::TYPE_AGE_EXCEPTION, null);

        // A form that never sends the health status gets the form's own default (the column has none); a BLANK value still fails.
        if (!$request->has('health_status')) {
            $request->merge(['health_status' => 'سليم ومعافى']);
        }

        // The registration requirements (which fields/documents are mandatory) are settings: the rules below keep the
        // formats; "is it filled?" for the configurable fields is enforced by RegistrationSubmissionService after them.
        $rules = [
            'admission_request_id' => 'nullable|integer',
            'draft_id' => 'nullable|integer',
            'studied_abroad' => 'nullable|boolean',
            'nationality_category' => 'required|in:LIBYAN,LIBYAN_NO_NATIONAL_ID,OTHER',
            'national_id' => 'nullable|string|max:20',
            'administrative_number' => 'nullable|string|max:50',
            'passport_number' => 'nullable|string|max:50',
            'first_name' => 'required|string|max:50',
            'father_name' => 'required|string|max:50',
            'grandfather_name' => 'required|string|max:50',
            'family_name' => 'required|string|max:50',
            'mother_name' => 'nullable|string|max:100',
            'gender' => 'required|in:MALE,FEMALE',
            'birth_date' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01', new AdmissionAgeRule($request->input('study_type'), $request->input('gender'), $this->ruleBranchId($request, $user), $ageExemption !== null, true)],
            'birth_place' => 'required|string|max:100',
            'nationality' => $this->nationalityRules($request),
            'phone' => 'nullable|string|max:30',
            'guardian_phone' => 'nullable|string|max:30',
            'religion' => 'nullable|string|max:50',
            'guardian_name' => 'nullable|string|max:100',
            'guardian_relationship' => 'nullable|string|max:50',
            'emergency_contact' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:100',
            'allergies' => 'nullable|string|max:255',
            'department_id' => 'required|exists:departments,id',
            'current_study_year_id' => 'required|exists:study_years,id',
            'study_type' => 'required|in:REGULAR,INTISAB',
            'branch_id' => 'nullable|exists:branches,id',
            'notes' => 'nullable|string',

            // New Enhanced Admissions Fields
            'ministry_student_id' => 'nullable|string|max:50',
            'has_disability' => 'nullable|boolean',
            'disability_type' => 'nullable|string|max:100',
            'disability_details' => 'nullable|string',
            'health_status' => 'nullable|string|max:50',
            'blood_type' => 'nullable|string|max:10',
            'chronic_diseases' => 'nullable|string',
            'chronic_diseases_list' => 'nullable|array',
            'profile_photo_base64' => 'nullable|string',
            'signature_base64' => 'nullable|string',
            'medical_report_base64' => 'nullable|string',
        ];

        // One pass over every step: hard rules, identity, then the configurable mandatory fields. All errors come back
        // together, grouped by wizard step, so the UI can show them next to the fields (FR-007, FR-010).
        $errors = [];
        $validated = null;
        try {
            $validated = $request->validate($rules);
            $validated = array_merge($validated, $this->validatedIdentity($request, $validated['nationality_category'], null));
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }

        $context = $submission->contextFor($request);
        $fieldCheck = $submission->validateFields($request, $context);
        foreach ($fieldCheck['errors'] as $field => $messages) {
            $errors[$field] ??= $messages;
        }
        if ($errors) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات التسجيل غير مكتملة أو غير صالحة. راجع الخطوات المعلّمة.',
                'errors' => $errors,
                'errors_by_step' => $submission->groupByStep($errors, $fieldCheck['steps']),
                'window_status' => $windowStatus,
            ], 422);
        }

        foreach (self::BLANK_TEXT_COLUMNS as $textColumn) {
            $validated[$textColumn] = $validated[$textColumn] ?? '';
        }

        $draft = $submission->draftFor($request);
        if ($request->filled('draft_id') && !$draft) {
            return response()->json(['success' => false, 'message' => 'المسودة غير موجودة أو لم تعد مفتوحة.', 'errors' => ['draft_id' => ['المسودة غير موجودة أو لم تعد مفتوحة.']]], 422);
        }

        // A legacy approved request (typed number, flag-controlled) may waive the grade-level reason for that study year.
        $entryStudyYear = StudyYear::find($validated['current_study_year_id']);
        $gradeExemption = null;
        if ($entryStudyYear && (int) $entryStudyYear->level_order >= 2) {
            $gradeExemption = $this->approvedExceptionFor($request, AdministrativeRequest::TYPE_GRADE_LEVEL, (int) $entryStudyYear->id);
        }

        // Routing comes before the document check: a case that needs central approval is answered with its reasons, not with missing documents.
        // Does this case need central approval? (US3) Nothing has been stored yet.
        $routingBranch = $windowBranch;
        $waived = array_values(array_filter([
            $ageExemption ? AdministrativeRequest::TYPE_AGE_EXCEPTION : null,
            $gradeExemption ? AdministrativeRequest::TYPE_GRADE_LEVEL : null,
        ]));
        $described = $routing->describe($request->all(), $user, $routingBranch, $waived);

        if (!$exceptional && $described) {
            SystemAuditTrail::log(
                eventType: 'REGISTRATION_ROUTING_REFUSED_DIRECT',
                description: 'تعذر القيد المباشر لحالة تتطلب اعتماداً مركزياً: ' . implode('، ', array_column($described, 'type')),
                payload: ['reasons' => array_column($described, 'type')],
                userId: $user?->id,
                branchId: $routingBranch,
            );

            return response()->json([
                'success' => false,
                'code' => 'EXCEPTIONAL_REQUIRED',
                'reasons' => $described,
                'message' => 'تعذر تسجيل الطالب مباشرة: ' . implode(' ', array_column($described, 'detail')) . ' يمكنك رفع طلب تسجيل استثنائي للإدارة العامة.',
                'window_status' => $windowStatus,
            ], 409);
        }

        $justification = (string) $request->input('justification', '');
        if ($exceptional) {
            if (!$described) {
                return response()->json(['success' => false, 'code' => 'NOT_EXCEPTIONAL', 'message' => 'هذه الحالة لا تتطلب اعتماداً مركزياً؛ استخدم الاعتماد المباشر.'], 422);
            }
            if (!$submission->hasGuardianRequest($request, $draft)) {
                return response()->json(['success' => false, 'code' => 'MISSING_GUARDIAN_REQUEST', 'message' => 'يجب رفع طلب ولي الأمر لتقديم طلب التسجيل الاستثنائي.', 'errors' => ['guardian_request' => ['طلب ولي الأمر إلزامي.']]], 422);
            }
            if (!RegistrationSubmissionService::justificationOk($justification)) {
                return response()->json(['success' => false, 'code' => 'MISSING_JUSTIFICATION', 'message' => 'يجب كتابة سبب الطلب الاستثنائي (10 أحرف على الأقل).', 'errors' => ['justification' => ['السبب إلزامي (10 أحرف على الأقل).']]], 422);
            }
        }

        // No student is created unless every mandatory document for the nationality category comes with the request.
        // The mandatory list is data (settings), resolved for this student's category/study origin/health; draft files count.
        $missingAtEntry = $submission->missingDocuments($context, $this->incomingDocumentTypes($request), $draft);
        if (!empty($missingAtEntry)) {
            return response()->json(
                $submission->missingDocumentsResponse($missingAtEntry, $context, $user?->id, $validated['branch_id'] ?? $user?->branch_id),
                422
            );
        }

        $currentYear = AcademicYear::where('is_current', true)->first() ?? AcademicYear::selectable()->latest('id')->first();
        $validated['enrolled_academic_year_id'] = $currentYear ? $currentYear->id : 1;

        // An exceptional file waits for HQ without a number; an ordinary one is enrolled by the creating user.
        $pending = $exceptional;
        $validated['academic_status'] = $pending ? 'PENDING_HQ' : 'ENROLLED_ACTIVE';
        $validated['approved_by'] = $pending || !$user ? null : $user->id;
        $validated['approved_at'] = $pending ? null : Carbon::now();

        // Auto assign branch if not provided or if non-HQ
        if (!$user || !$user->hasGlobalAccessScope() || empty($validated['branch_id'])) {
            $validated['branch_id'] = $user ? ($user->branch_id ?? 1) : ($validated['branch_id'] ?? 1);
        }

        // Format chronic diseases if array given
        if (!empty($validated['chronic_diseases_list']) && is_array($validated['chronic_diseases_list'])) {
            $validated['chronic_diseases'] = implode('، ', $validated['chronic_diseases_list']);
        }

        // 1-3. Photo, signature and medical report go to the encrypted vault (never the public disk).
        [$vaultFiles, $rejected] = $this->storeSensitiveUploads($request, $validated['branch_id'] ?? null);
        if ($rejected) {
            return $rejected;
        }
        $validated = array_merge($validated, $vaultFiles);
        if ($draft) {
            $validated = array_merge($submission->draftMediaColumns($draft), $validated);
        }

        $guardian = null;
        if ($exceptional) {
            $guardian = $submission->storeGuardianRequest($request, $draft, $validated['branch_id'] ?? null);
            if (is_string($guardian)) {
                app(SecureFileVaultService::class)->discard($vaultFiles);

                return response()->json(['success' => false, 'code' => 'FILE_REJECTED', 'message' => $guardian, 'field' => 'guardian_request'], 422);
            }
            if ($guardian['fresh']) {
                $vaultFiles['guardian_request'] = $guardian['path'];
            }
        }
        $exceptionalRequest = null;

        // 4. Create Student and Auto-Generate Enrollment Number in Transaction
        try {
            $student = DB::transaction(function () use ($validated, $currentYear, $ageExemption, $gradeExemption, $pending, $request, $user, $draft, $submission, $described, $guardian, $justification, &$exceptionalRequest) {
                // Each approved request is spent exactly once, in the same transaction as the enrollment.
                $service = app(AdministrativeRequestService::class);
                foreach (array_filter([$ageExemption, $gradeExemption]) as $approvedRequest) {
                    if (!$service->consume($approvedRequest)) {
                        throw ValidationException::withMessages([
                            'admission_request_id' => 'الطلب المعتمد مستهلك أو لم يعد صالحاً لهذا القيد.',
                        ]);
                    }
                }

                if (!$pending) {
                    // Instantiate temporary model to calculate number
                    $tempStudent = new Student($validated);
                    if ($currentYear) {
                        $tempStudent->setRelation('enrolledAcademicYear', $currentYear);
                    }

                    // Sequential number [Gender(1)][Year(26)][Seq(0001)], issued with a retry on an academic_number collision.
                    $created = $this->numberGenerator->issueFor($tempStudent, fn (string $number) => Student::create($validated + ['academic_number' => $number]));
                } else {
                    $created = Student::create($validated);
                }

                // The documents are saved in the same transaction: if one cannot be stored, no student is created.
                $this->handleAttachedDocuments($request, $created, $user);

                // Files saved in the draft join the student's file and the draft is closed, in the same transaction.
                if ($draft) {
                    $submission->convertDraft($draft, $created, $user?->id);
                }

                // US9.3: an ordinary enrolment is audited with the registering user and the time (ledger row, same transaction).
                if (! $pending) {
                    app(\App\Services\Audit\AuditLedger::class)->record(new \App\Services\Audit\AuditRecord(
                        eventType: 'STUDENT_REGISTERED',
                        entityType: 'student',
                        entityId: $created->id,
                        new: ['academic_status' => $created->academic_status, 'academic_number' => $created->academic_number],
                        actorId: $user?->id,
                        branchId: $created->branch_id !== null ? (int) $created->branch_id : null,
                        description: 'قيد طالب مباشرة من الفرع (رقم القيد ' . $created->academic_number . ')',
                        payload: ['student_id' => $created->id, 'route' => 'DIRECT'],
                    ));

                    // A direct enrolment gets the same follow-up as an approved file: computer exemption and the yearly ledger row.
                    app(\App\Services\Registration\RegistrationEnrollmentService::class)->afterEnrollment($created->fresh(), $user, null);
                }

                if ($pending) {
                    $exceptionalRequest = $submission->createExceptionalRequest(
                        $created, array_column($described, 'type'), $justification, $guardian, $user, ['details' => array_column($described, 'detail', 'type')], $draft?->id
                    );
                }

                return $created;
            });
        } catch (QueryException $e) {
            // Nothing was saved: do not leave encrypted files behind.
            app(SecureFileVaultService::class)->discard($vaultFiles);
            // The unique indexes are the final guard against two concurrent registrations of one identity.
            if ($this->isUniqueViolation($e)) {
                return $this->duplicateIdentityResponse();
            }
            throw $e;
        } catch (\Throwable $e) {
            app(SecureFileVaultService::class)->discard($vaultFiles);
            throw $e;
        }

        if ($pending) {
            return response()->json([
                'success' => true,
                'message' => 'تم حفظ بيانات الطالب ورفع طلب التسجيل الاستثنائي (' . $exceptionalRequest->request_no . ') إلى الإدارة العامة. لا يُولَّد رقم القيد قبل الموافقة.',
                'student' => $student->fresh(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear', 'documents']),
                'request' => [
                    'id' => $exceptionalRequest->id, 'request_no' => $exceptionalRequest->request_no,
                    'request_type' => $exceptionalRequest->request_type, 'reasons' => $exceptionalRequest->reasons, 'status' => $exceptionalRequest->status,
                ],
            ], 201);
        }

        $message = 'تم تسجيل وقيد الطالب وتوليد رقم القيد (' . $student->academic_number . ') بنجاح.';

        return response()->json([
            'success' => true,
            'message' => $message,
            'student' => $student->fresh(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear', 'documents']),
            'data'    => $student->fresh(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear', 'documents']),
        ], 201);
    }

    /**
     * Update an existing student's personal, civil, academic, and health details with permission checks.
     */
    public function update(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();

        // 1. Branch Data Isolation Check
        if ($user && !$user->hasGlobalAccessScope() && $user->branch_id && $student->branch_id !== $user->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: لا يمكنك تعديل بيانات طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        // feature 005 US7 (FR-036): changing the level or the enrollment type is a movement; refused until the previous year is rolled over
        if (($request->filled('study_type') && $request->input('study_type') !== $student->study_type)
            || ($request->filled('current_study_year_id') && (int) $request->input('current_study_year_id') !== (int) $student->current_study_year_id)) {
            app(\App\Services\Rollover\RolloverGate::class)->assertStudentMovable($student, $user);
        }

        // 2. Validation. The category falls back to the stored one, and the same Libyan rules as registration apply before the rules are built.
        if (!$request->filled('nationality_category')) {
            $request->merge(['nationality_category' => $student->nationality_category ?: 'LIBYAN']);
        }
        $this->applyLibyanNationalityAndGender($request);

        $rules = [
            'nationality_category' => 'nullable|in:LIBYAN,LIBYAN_NO_NATIONAL_ID,OTHER',
            'national_id' => 'nullable|string|max:20',
            'administrative_number' => 'nullable|string|max:50',
            'passport_number' => 'nullable|string|max:50',
            'first_name' => 'required|string|max:50',
            'father_name' => 'required|string|max:50',
            'grandfather_name' => 'required|string|max:50',
            'family_name' => 'required|string|max:50',
            'mother_name' => 'nullable|string|max:100',
            'gender' => 'required|in:MALE,FEMALE',
            'birth_date' => ['required', 'date'],
            'birth_place' => 'required|string|max:100',
            'nationality' => $this->nationalityRules($request, $student->nationality),
            'religion' => 'nullable|string|max:50',
            'phone' => 'nullable|string|max:30',
            'guardian_phone' => 'nullable|string|max:30',
            'guardian_name' => 'nullable|string|max:100',
            'guardian_relationship' => 'nullable|string|max:50',
            'emergency_contact' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:100',
            'department_id' => 'required|exists:departments,id',
            'current_study_year_id' => 'required|exists:study_years,id',
            'study_type' => 'required|in:REGULAR,INTISAB',
            'notes' => 'nullable|string',

            // Civil & Ministry Integration
            'ministry_student_id' => 'nullable|string|max:50',

            // Health & Special Needs
            'has_disability' => 'nullable|boolean',
            'disability_type' => 'nullable|string|max:100',
            'disability_details' => 'nullable|string',
            'health_status' => 'nullable|string|max:50',
            'blood_type' => 'nullable|string|max:10',
            'chronic_diseases' => 'nullable|string',
            'chronic_diseases_list' => 'nullable|array',
            'allergies' => 'nullable|string|max:255',

            // Media & Files
            'profile_photo_base64' => 'nullable|string',
            'signature_base64' => 'nullable|string',
            'medical_report_base64' => 'nullable|string',
        ];

        // If birth date is updated, validate the admission age rules.
        // Study-type and gender changes are governed by the HQ approval workflow, not by this check.
        if ($request->filled('birth_date') && $request->birth_date !== ($student->birth_date ? $student->birth_date->format('Y-m-d') : null)
            && !$this->isPreviousStudent($student) && !$this->admittedByAgeException($student)) {
            $rules['birth_date'][] = new AdmissionAgeRule(
                $request->input('study_type', $student->study_type),
                $request->input('gender', $student->gender),
                $student->branch_id,
                false,
                false,
                $student->enrolled_academic_year_id ? (int) $student->enrolled_academic_year_id : null
            );
        }

        // HQ-only field rules
        if ($user && $user->hasGlobalAccessScope()) {
            $rules['branch_id'] = 'nullable|exists:branches,id';
            $rules['academic_number'] = 'nullable|string|max:50|unique:students,academic_number,' . $student->id;
            // Only a known status code is accepted; the value already stored stays accepted so an untouched legacy value never blocks a save.
            $rules['academic_status'] = ['nullable', 'string', 'max:50', \Illuminate\Validation\Rule::in(array_values(array_unique(array_filter(array_merge(array_keys(Student::ENROLLMENT_STATUS_LABELS), [$student->academic_status])))))];
        }

        $validated = $request->validate($rules);
        $validated = array_merge($validated, $this->validatedIdentity(
            $request,
            $request->input('nationality_category', $student->nationality_category ?: 'LIBYAN'),
            $student->id
        ));
        foreach (array_intersect(self::BLANK_TEXT_COLUMNS, array_keys($validated)) as $textColumn) {
            $validated[$textColumn] ??= '';
        }

        // 3. Permission Guarding: Filter out HQ-only fields if not authorized
        if (!$user || !$user->hasGlobalAccessScope()) {
            unset($validated['branch_id'], $validated['academic_number'], $validated['academic_status']);
        }

        // 3b. US7 / FR-039: core data of an approved student changes only through HQ. A branch is refused (use a request);
        // HQ changes it with a reason, and a numbered decision is issued in the same transaction below. Nothing is stored yet.
        if (!$user) {
            abort(401);
        }
        $reason = trim((string) $request->input('reason', ''));
        $guard = app(\App\Services\Registration\CoreDataGuard::class);
        $coreChanges = [];
        $branchCoreChanges = [];
        if (!$user->hasGlobalAccessScope() && $guard->isApproved($student)) {
            // R-6 (client decision): a branch edit of an approved student saves the NON-core fields now and files ONE
            // CORE_DATA_CHANGE request for the core fields, in the same action. Refusals happen before anything is written.
            $branchCoreChanges = $guard->changedCore($student, $validated);
            if ($branchCoreChanges !== []) {
                if ($refusal = $this->refuseBranchCoreEdit($student, $branchCoreChanges, $reason)) {
                    return $refusal;
                }
                $validated = array_diff_key($validated, array_flip($guard->coreFields()));
            }
        } else {
            try {
                $coreChanges = $guard->assertEditable($student, $validated, $user, $reason);
            } catch (\App\Exceptions\CoreDataLockedException $e) {
                return response()->json([
                    'success' => false,
                    'code' => $e->errorCode,
                    'fields' => $e->fields,
                    'request_endpoint' => "/api/v1/students/{$student->id}/core-change-requests",
                    'message' => $e->getMessage(),
                ], 422);
            }
        }

        // Format chronic diseases list
        if (!empty($validated['chronic_diseases_list']) && is_array($validated['chronic_diseases_list'])) {
            $validated['chronic_diseases'] = implode('، ', $validated['chronic_diseases_list']);
        }

        // 4. Handle Media Updates (vault only; a rejected file aborts the whole request before any write)
        [$vaultFiles, $rejected] = $this->storeSensitiveUploads($request, $student->branch_id);
        if ($rejected) {
            return $rejected;
        }
        $validated = array_merge($validated, $vaultFiles);

        // 5. Update Student in Transaction
        $dirtyKeys = [];
        $decision = null;
        $coreRequest = null;
        $corrected = null;
        try {
        DB::transaction(function () use ($student, $validated, &$dirtyKeys, $user, $coreChanges, $reason, &$decision, $branchCoreChanges, &$coreRequest, &$corrected) {
            $student->fill($validated);
            $dirtyKeys = array_keys($student->getDirty());
            $student->save();

            // a branch corrected on the record moves the year's enrollment too, as a transfer does
            if (in_array('branch_id', $dirtyKeys, true) && $student->branch_id) {
                app(\App\Services\Academic\EnrollmentLedger::class)->moveToBranch($student, (int) $student->branch_id, 'تغيير فرع الطالب من سجله' . ($reason !== '' ? ': ' . $reason : '.'), $user->id);
            }

            // owner decision 2026-12-09: a new level or enrollment type on the record moves this year's enrollment with it
            // (void + corrected row); refused, with nothing saved, when the year already has a final status
            if (array_intersect(['current_study_year_id', 'study_type'], $dirtyKeys) !== []) {
                $corrected = app(\App\Services\Academic\EnrollmentLedger::class)->followStudent(
                    $student,
                    'تصحيح قيد العام بعد تعديل السنة الدراسية أو صفة القيد في سجل الطالب' . ($reason !== '' ? ': ' . $reason : '.'),
                    $user->id
                );
            }

            // Record in timeline history
            \App\Models\StudentStatusHistory::create([
                'student_id' => $student->id,
                'old_status' => $student->academic_status,
                'new_status' => $student->academic_status,
                'event_type' => 'DATA_UPDATE',
                'reason' => 'تم تحديث وتعديل البيانات الشخصية والمدنية للطالب عبر النظام.',
                'changed_by' => $user ? $user->id : null,
                'event_date' => Carbon::now(),
                'meta' => [
                    'updated_fields' => $dirtyKeys,
                    'editor_name' => $user ? $user->name : 'النظام',
                ],
            ]);

            // US7.5: a central change of core data is a numbered decision plus a CORE_DATA_CHANGED entry (old, new, reason).
            if ($coreChanges !== []) {
                $decision = $this->issueCoreDataDecision($student, $coreChanges, $reason, $user);
            }

            // R-6: the branch's core part is filed in the same transaction as the non-core save (all or nothing).
            if ($branchCoreChanges !== []) {
                $coreRequest = $this->fileBranchCoreRequest($student, $branchCoreChanges, $reason, $user);
            }
        });
        } catch (\App\Exceptions\Academic\EnrollmentLedgerException $e) {
            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage() . ' لم يُحفظ شيء.'], 422);
        }

        // 6. Handle New Attached Documents if provided
        $this->handleAttachedDocuments($request, $student, $user);

        // 7. US8 (HQ and branch): the computer exemption follows the health status and the signed report.
        app(\App\Services\Registration\ComputerExemptionService::class)->sync($student);

        $payload = [
            'success' => true,
            'message' => $decision
                ? 'تم حفظ البيانات الأساسية بقرار مباشر رقم ' . $decision->decision_number . '.'
                : 'تم حفظ وتحديث بيانات الطالب بنجاح.',
            'student' => $student->fresh(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear', 'documents', 'approver']),
            'data'    => $student->fresh(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear', 'documents', 'approver']),
            'updated_fields' => $dirtyKeys,
            'decision' => $decision ? ['id' => $decision->id, 'decision_number' => $decision->decision_number] : null,
            'enrollment_corrected' => $corrected ? ['id' => $corrected->id, 'study_year_id' => $corrected->study_year_id, 'enrollment_type' => $corrected->enrollment_type] : null,
        ];
        if ($corrected) {
            $payload['message'] .= ' وصُحّح قيد الطالب لهذا العام ليطابق السنة الدراسية وصفة القيد الجديدتين؛ يخرج من كشوف الرصد السابقة وينضم إلى كشوف سنته الجديدة عند مزامنتها، والدرجات المرصودة له في الكشوف السابقة تبقى في سجل التدقيق ولا تُنقل.';
        }

        if ($coreRequest) {
            // R-6: one message for the whole action (saved + request number). Core fields stay unchanged until HQ approves.
            $payload['message'] = $dirtyKeys !== []
                ? 'تم حفظ البيانات غير الأساسية مباشرة، ورُفع طلب تعديل البيانات الأساسية (' . $coreRequest->request_no . ') إلى الإدارة العامة. لم يُطبَّق أي تعديل أساسي قبل الاعتماد.'
                : 'رُفع طلب تعديل البيانات (' . $coreRequest->request_no . ') إلى الإدارة العامة. لم يُطبَّق أي تعديل قبل الاعتماد.';
            $payload['core_request'] = [
                'id' => $coreRequest->id,
                'request_no' => $coreRequest->request_no,
                'status' => $coreRequest->status,
                'fields' => array_keys($branchCoreChanges),
            ];
        }

        return response()->json($payload);
    }

    /**
     * R-6: refusals of a branch core edit, checked BEFORE anything is saved. Null = the core part can be filed.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function refuseBranchCoreEdit(Student $student, array $changes, string $reason): ?JsonResponse
    {
        $fields = array_keys($changes);
        if (mb_strlen($reason) < 10) {
            return response()->json([
                'success' => false,
                'code' => 'REASON_REQUIRED',
                'request_flow' => true,
                'fields' => $fields,
                'message' => 'البيانات الأساسية لطالب معتمد تُعدَّل بطلب إلى الإدارة العامة: اكتب سبب التعديل (10 أحرف على الأقل). لم يُحفظ شيء بعد.',
                'errors' => ['reason' => ['سبب التعديل إلزامي (10 أحرف على الأقل).']],
            ], 422);
        }

        $pending = AdministrativeRequest::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->where('request_type', AdministrativeRequest::TYPE_CORE_DATA_CHANGE)
            ->where('status', AdministrativeRequest::STATUS_PENDING)
            ->exists();
        if ($pending) {
            return response()->json([
                'success' => false,
                'code' => 'PENDING_REQUEST_EXISTS',
                'message' => 'يوجد طلب تعديل بيانات أساسية معلّق لهذا الطالب؛ انتظر قراره. لم يُحفظ شيء من هذا التعديل.',
            ], 409);
        }

        foreach (['national_id', 'administrative_number', 'passport_number'] as $identity) {
            if (isset($changes[$identity]) && filled($changes[$identity]['new'])
                && Student::withoutGlobalScopes()->where('id', '!=', $student->id)->where($identity, $changes[$identity]['new'])->exists()) {
                return response()->json([
                    'success' => false,
                    'code' => 'DUPLICATE_IDENTITY',
                    'message' => 'الهوية المدخلة مسجّلة لطالب آخر؛ لم يُحفظ شيء من هذا التعديل.',
                ], 409);
            }
        }

        return null;
    }

    /** R-6: the CORE_DATA_CHANGE request of a branch edit (the request the core-change endpoint files, without proofs). */
    private function fileBranchCoreRequest(Student $student, array $changes, string $reason, \App\Models\User $user): AdministrativeRequest
    {
        return app(AdministrativeRequestService::class)->submit([
            'request_type' => AdministrativeRequest::TYPE_CORE_DATA_CHANGE,
            'subject_name' => (string) $student->full_name,
            'national_id' => $student->national_id,
            'passport_number' => $student->passport_number,
            'administrative_number' => $student->administrative_number,
            'justification' => $reason,
            'student_id' => $student->id,
            'payload' => ['changes' => $changes, 'reason' => $reason, 'proof_file_ids' => []],
        ], (int) $student->branch_id, $user);
    }

    /** US7.5: the numbered direct decision and the ledger entry (old/new values, reason, request number, approver). */
    private function issueCoreDataDecision(Student $student, array $changes, string $reason, \App\Models\User $user): \App\Models\AdministrativeDecision
    {
        $decision = app(AdministrativeRequestService::class)->issueDirectDecision(
            AdministrativeRequest::TYPE_CORE_DATA_CHANGE, $student, AdministrativeRequestService::OUTCOME_APPROVED, $user, $reason,
            ['justification' => $reason, 'payload' => ['changes' => $changes, 'reason' => $reason, 'direct' => true]]
        );
        $requestNo = AdministrativeRequest::withoutGlobalScopes()->whereKey($decision->request_id)->value('request_no');

        app(\App\Services\Audit\AuditLedger::class)->record(new \App\Services\Audit\AuditRecord(
            eventType: 'CORE_DATA_CHANGED',
            entityType: 'student',
            entityId: $student->id,
            old: collect($changes)->map(fn ($c) => $c['old'])->all(),
            new: collect($changes)->map(fn ($c) => $c['new'])->all(),
            reason: $reason,
            requestNo: $requestNo,
            approverId: $user->id,
            actorId: $user->id,
            branchId: $student->branch_id !== null ? (int) $student->branch_id : null,
            description: "تعديل مباشر للبيانات الأساسية من الإدارة العامة ({$requestNo})",
            payload: ['student_id' => $student->id, 'decision_number' => $decision->decision_number, 'direct' => true],
        ));

        return $decision;
    }

    /**
    /**
     * Batch import students via Excel (.xlsx/.xls), CSV, or JSON payload.
     * Fully aligned with the Unified Admission Form & Official Academic Number Generator.
     */
    public function importBatch(Request $request): JsonResponse
    {
        try {
            $request->validate(['file' => 'nullable|file|mimes:xlsx,xls,csv,txt|max:5120']);

            $user = Auth::user();
            if (!$user || !$user->hasGlobalAccessScope()) {
                return response()->json([
                    'success' => false,
                    'message' => 'استيراد الطلاب بالدفعة متاح للإدارة العامة فقط.',
                ], 403);
            }
            $currentYear = AcademicYear::where('is_current', true)->first() ?? AcademicYear::selectable()->latest('id')->first();
            $yearId = $currentYear ? $currentYear->id : 1;

            $rows = [];
            $headerMap = $this->getStudentHeaderMap();

            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $path = $file->getRealPath();
                $ext = strtolower($file->getClientOriginalExtension());

                if ($ext === 'xlsx' || $ext === 'xls') {
                    if (!class_exists(\Shuchkin\SimpleXLSX::class)) {
                        $fallback = app_path('Support/SimpleXLSX.php');
                        if (file_exists($fallback)) {
                            require_once $fallback;
                        }
                    }

                    $xlsx = null;
                    if (class_exists(\Shuchkin\SimpleXLSX::class)) {
                        $xlsx = \Shuchkin\SimpleXLSX::parse($path);
                    }

                    if ($xlsx) {
                        $sheetRows = $xlsx->rows();
                        if (count($sheetRows) < 2) {
                            return response()->json([
                                'success' => false,
                                'message' => 'ملف Excel فارغ أو لا يحتوي على صفوف بيانات.',
                            ], 422);
                        }
                        $headers = array_shift($sheetRows);
                        $headers = array_map(function($h) {
                            return trim(strtolower(preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', (string)$h)));
                        }, $headers);

                        foreach ($sheetRows as $lineIndex => $rowValues) {
                            if (empty(array_filter($rowValues, fn($v) => trim((string)$v) !== ''))) {
                                continue;
                            }
                            $rowData = [];
                            foreach ($headers as $idx => $headerName) {
                                $key = $headerMap[$headerName] ?? $headerName;
                                $rowData[$key] = trim((string)($rowValues[$idx] ?? ''));
                            }
                            $rowData['_row_number'] = $lineIndex + 2;
                            $rows[] = $rowData;
                        }
                    } else {
                        // Fallback: file might be CSV/TSV or HTML table saved with .xlsx extension
                        $rawContent = @file_get_contents($path);
                        if ($rawContent && !str_starts_with($rawContent, "PK\x03\x04")) {
                            $bom = pack('H*','EFBBBF');
                            $rawContent = preg_replace("/^$bom/", '', $rawContent);
                            $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $rawContent));
                            $lines = array_filter(array_map('trim', $lines));

                            if (count($lines) >= 2) {
                                $delimiter = str_contains($lines[0], ';') ? ';' : (str_contains($lines[0], "\t") ? "\t" : ',');
                                $headers = str_getcsv(array_shift($lines), $delimiter);
                                $headers = array_map(function($h) {
                                    return trim(strtolower(preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $h)));
                                }, $headers);

                                foreach ($lines as $lineIndex => $line) {
                                    if (empty(trim($line))) continue;
                                    $rowValues = str_getcsv($line, $delimiter);
                                    $rowData = [];
                                    foreach ($headers as $idx => $headerName) {
                                        $key = $headerMap[$headerName] ?? $headerName;
                                        $rowData[$key] = trim($rowValues[$idx] ?? '');
                                    }
                                    $rowData['_row_number'] = $lineIndex + 2;
                                    $rows[] = $rowData;
                                }
                            }
                        }

                        if (empty($rows)) {
                            $errorMsg = class_exists(\Shuchkin\SimpleXLSX::class) ? \Shuchkin\SimpleXLSX::parseError() : 'محرك قراءة ملفات Excel غير متاح.';
                            return response()->json([
                                'success' => false,
                                'message' => 'تعذر قراءة ملف Excel: ' . ($errorMsg ?: 'يرجى التأكد من حفظ الملف بصيغة Excel الحديثة (.xlsx) أو استخدام صيغة CSV المعتمدة.'),
                            ], 422);
                        }
                    }
                } else {
                // CSV Parsing
                $content = file_get_contents($path);
                $bom = pack('H*','EFBBBF');
                $content = preg_replace("/^$bom/", '', $content);
                $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $content));
                $lines = array_filter(array_map('trim', $lines));

                if (count($lines) < 2) {
                    return response()->json([
                        'success' => false,
                        'message' => 'ملف البيانات فارغ أو لا يحتوي على صفوف بيانات.',
                    ], 422);
                }

                $delimiter = str_contains($lines[0], ';') ? ';' : (str_contains($lines[0], "\t") ? "\t" : ',');
                $headers = str_getcsv(array_shift($lines), $delimiter);
                $headers = array_map(function($h) {
                    return trim(strtolower(preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $h)));
                }, $headers);

                foreach ($lines as $lineIndex => $line) {
                    if (empty(trim($line))) continue;
                    $rowValues = str_getcsv($line, $delimiter);
                    $rowData = [];
                    foreach ($headers as $idx => $headerName) {
                        $key = $headerMap[$headerName] ?? $headerName;
                        $rowData[$key] = trim($rowValues[$idx] ?? '');
                    }
                    $rowData['_row_number'] = $lineIndex + 2;
                    $rows[] = $rowData;
                }
            }
        } elseif ($request->has('students') && is_array($request->students)) {
            $request->validate([
                'students'   => 'array|max:1000',
                'students.*' => 'array',
            ]);
            $rows = $request->students;
        } else {
            return response()->json([
                'success' => false,
                'message' => 'يرجى إرفاق ملف Excel (.xlsx) أو CSV أو إرسال مصفوفة بيانات الطلاب.',
            ], 422);
        }

        if (empty($rows)) {
            return response()->json([
                'success' => false,
                'message' => 'لم يتم العثور على أي صفوف بيانات صالحة للمعالجة.',
            ], 422);
        }

        if (count($rows) > 1000) {
            return response()->json([
                'success' => false,
                'message' => 'تجاوز الملف الحد الأقصى المسموح (1000 صف في الدفعة الواحدة). يرجى تقسيمه.',
            ], 422);
        }

        $defaultBranchId = $request->input('default_branch_id');
        $defaultDeptId = $request->input('default_department_id');
        $defaultStudyYearId = $request->input('default_study_year_id');
        $defaultStudyType = $request->input('default_study_type', 'REGULAR');

        $imported = [];
        $errors = [];
        $createdBranches = [];
        $seenNationalIdsInFile = [];

        // Cache branches and departments for fast lookup
        $existingBranches = Branch::all();
        $existingDepts = Department::all();
        $existingYears = StudyYear::all();

        foreach ($rows as $index => $row) {
            $rowNum = $row['_row_number'] ?? ($index + 1);

            // 1. National ID validation & cleaning
            $nationalId = preg_replace('/[^0-9]/', '', (string)($row['national_id'] ?? ''));
            $firstName = trim((string)($row['first_name'] ?? ''));
            $fatherName = trim((string)($row['father_name'] ?? ''));
            $grandfatherName = trim((string)($row['grandfather_name'] ?? ''));
            $familyName = trim((string)($row['family_name'] ?? ''));
            $motherName = trim((string)($row['mother_name'] ?? ''));
            $rawBirthDate = trim((string)($row['birth_date'] ?? ''));
            $birthPlace = trim((string)($row['birth_place'] ?? ''));
            $phone = trim((string)($row['phone'] ?? ''));
            $guardianPhone = trim((string)($row['guardian_phone'] ?? ''));
            $guardianName = trim((string)($row['guardian_name'] ?? ''));
            $guardianRel = trim((string)($row['guardian_relationship'] ?? ''));
            $emergencyContact = trim((string)($row['emergency_contact'] ?? ''));
            $address = trim((string)($row['address'] ?? ''));
            $bloodType = trim((string)($row['blood_type'] ?? ''));
            $ministryId = trim((string)($row['ministry_student_id'] ?? ''));
            $nationality = trim((string)($row['nationality'] ?? ''));
            if ($nationality === '' && strlen($nationalId) === 12) {
                $nationality = 'ليبي';
            }
            $religion = trim((string)($row['religion'] ?? ''));
            $notes = trim((string)($row['notes'] ?? ''));

            $rowError = function (string $message) use (&$errors, $rowNum, $nationalId, $firstName, $familyName) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => $message,
                ];
            };

            // 2. Gender Clean & Map (a blank or unknown value rejects the row)
            $rawGender = strtoupper(trim((string)($row['gender'] ?? '')));
            $gender = null;
            if (in_array($rawGender, ['ذكر', 'MALE', '1', 'M', 'BOY'])) {
                $gender = 'MALE';
            } elseif (in_array($rawGender, ['أنثى', 'انثى', 'FEMALE', '2', 'F', 'GIRL'])) {
                $gender = 'FEMALE';
            }

            // 3. Study Type Clean & Map
            $rawStudyType = strtoupper(trim((string)($row['study_type'] ?? '')));
            if ($rawStudyType === '') {
                $rawStudyType = strtoupper(trim((string)$defaultStudyType));
            }
            if (in_array($rawStudyType, ['انتساب', 'INTISAB', 'EXTERNAL', 'منتسب'])) {
                $studyType = 'INTISAB';
            } elseif (in_array($rawStudyType, ['نظامي', 'REGULAR'])) {
                $studyType = 'REGULAR';
            } else {
                $rowError('نظام القيد غير معروف. اكتب نظامي أو انتساب.');
                continue;
            }

            // 4. Resolve Branch (From Directory of Branches or Auto-Create via Excel)
            $rawBranch = trim((string)($row['branch'] ?? $row['branch_name'] ?? $row['branch_code'] ?? $row['branch_id'] ?? ''));
            $branchId = null;

            if (!$user || $user->hasGlobalAccessScope()) {
                if (!empty($rawBranch)) {
                    // Check if numeric ID
                    if (is_numeric($rawBranch)) {
                        $found = $existingBranches->firstWhere('id', intval($rawBranch));
                        if ($found) $branchId = $found->id;
                    }
                    // Check code
                    if (!$branchId) {
                        $found = $existingBranches->first(fn($b) => strtoupper($b->code) === strtoupper($rawBranch));
                        if ($found) $branchId = $found->id;
                    }
                    // Check exact or partial name
                    if (!$branchId) {
                        $cleanRaw = preg_replace('/[\x{064B}-\x{065F}]/u', '', $rawBranch);
                        $found = $existingBranches->first(function($b) use ($cleanRaw) {
                            $cleanName = preg_replace('/[\x{064B}-\x{065F}]/u', '', $b->name);
                            return $cleanName === $cleanRaw || mb_stripos($cleanName, $cleanRaw) !== false || $b->short_name === $cleanRaw;
                        });
                        if ($found) $branchId = $found->id;
                    }

                    if (!$branchId) {
                        $rowError("الفرع «{$rawBranch}» غير موجود في دليل الفروع. صحّح اسم الفرع في الملف.");
                        continue;
                    }
                }
                if (!$branchId && $defaultBranchId) {
                    $branchId = $existingBranches->firstWhere('id', (int)$defaultBranchId)?->id;
                }
                if (!$branchId) {
                    $rowError('الفرع غير محدد. اكتب الفرع في الملف أو اختر فرعاً افتراضياً.');
                    continue;
                }
            } else {
                $rowError('استيراد الطلاب بالدفعة متاح للإدارة العامة فقط.');
                continue;
            }

            // 5. Resolve Department
            $rawDept = trim((string)($row['department'] ?? $row['department_name'] ?? $row['department_code'] ?? $row['department_id'] ?? ''));
            $departmentId = null;
            if (!empty($rawDept)) {
                if (is_numeric($rawDept)) {
                    $foundDept = $existingDepts->firstWhere('id', intval($rawDept));
                    if ($foundDept) $departmentId = $foundDept->id;
                }
                if (!$departmentId) {
                    $foundDept = $existingDepts->first(function($d) use ($rawDept) {
                        return mb_stripos($d->name, $rawDept) !== false || strtoupper($d->code) === strtoupper($rawDept);
                    });
                    if ($foundDept) $departmentId = $foundDept->id;
                }
            }
            if (!$departmentId && empty($rawDept) && $defaultDeptId) {
                $departmentId = $existingDepts->firstWhere('id', (int)$defaultDeptId)?->id;
            }
            if (!$departmentId) {
                $rowError(empty($rawDept) ? 'القسم غير محدد. اكتب القسم في الملف أو اختر قسماً افتراضياً.' : "القسم «{$rawDept}» غير موجود. صحّح اسم القسم في الملف.");
                continue;
            }

            // 6. Resolve Study Year
            $rawStudyYear = trim((string)($row['current_study_year_id'] ?? $row['study_year'] ?? ''));
            $studyYearId = null;
            if (!empty($rawStudyYear)) {
                if (is_numeric($rawStudyYear)) {
                    $foundYear = $existingYears->firstWhere('id', intval($rawStudyYear)) ?? $existingYears->firstWhere('year_number', intval($rawStudyYear));
                    if ($foundYear) $studyYearId = $foundYear->id;
                } else {
                    $ordinals = ['أولى' => 1, 'اولى' => 1, 'ثانية' => 2, 'ثالثة' => 3, 'رابعة' => 4];
                    $foundYear = $existingYears->first(fn($y) => trim((string)$y->name) === $rawStudyYear);
                    if (!$foundYear) {
                        foreach ($ordinals as $word => $num) {
                            if (mb_strpos($rawStudyYear, $word) !== false) {
                                $foundYear = $existingYears->firstWhere('year_number', $num);
                                break;
                            }
                        }
                    }
                    if ($foundYear) $studyYearId = $foundYear->id;
                }
            }
            if (!$studyYearId && empty($rawStudyYear) && $defaultStudyYearId) {
                $studyYearId = $existingYears->firstWhere('id', (int)$defaultStudyYearId)?->id;
            }
            if (!$studyYearId) {
                $rowError(empty($rawStudyYear) ? 'السنة الدراسية غير محددة. اكتبها في الملف أو اختر سنة افتراضية.' : "السنة الدراسية «{$rawStudyYear}» غير معروفة. صحّح الملف.");
                continue;
            }

            // 7. Parse & Normalize Birth Date (handle Excel serial numbers & string formats)
            $birthDate = $this->normalizeDate($rawBirthDate);

            // Validations: a Libyan row needs a 12-digit national ID. A non-Libyan row needs a passport number
            // and a nationality from the list HQ manages; it is then saved as a draft for central approval.
            $passportInput = strtoupper(trim((string)($row['passport_number'] ?? '')));
            if (strlen($nationalId) !== 12
                && ($passportInput === '' || !in_array($nationality, Nationality::activeNames(), true))) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => "الرقم الوطني يجب أن يتكون من 12 خانة رقمية دقيقة، أو يُدخل الطالب غير الليبي رقم جوازه وجنسيته من القائمة المعتمدة (المدخل: {$nationalId})",
                ];
                continue;
            }

            // Check duplicate national ID in the same file
            if (isset($seenNationalIdsInFile[$nationalId])) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => "الرقم الوطني {$nationalId} مكرر داخل نفس الملف المرفوع في السطر رقم ({$seenNationalIdsInFile[$nationalId]}) والسطر رقم ({$rowNum}).",
                ];
                continue;
            }
            $seenNationalIdsInFile[$nationalId] = $rowNum;

            // Check duplicate national ID in DB
            if (Student::withoutGlobalScopes()->where('national_id', $nationalId)->exists()) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => "الرقم الوطني {$nationalId} مسجل مسبقاً بالنظام لطالب آخر.",
                ];
                continue;
            }

            if (empty($firstName) || empty($fatherName) || empty($familyName) || empty($motherName)) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => "الاسم الرباعي واسم الأم بالكامل حقول إلزامية لا يمكن تركها فارغة.",
                ];
                continue;
            }

            // Birth place and the two phones are mandatory only when the registration requirements say so.
            $resolver = app(RegistrationRequirementResolver::class);
            $required = collect($resolver->resolveForContext($resolver->context([
                'nationality_category' => strlen($nationalId) === 12 ? 'LIBYAN' : 'OTHER',
                'study_type' => $studyType,
                'current_study_year_id' => $studyYearId,
            ]))['fields'])->where('required', true)->pluck('key')->all();
            $missing = [];
            if ($gender === null) $missing[] = 'الجنس';
            if ($birthPlace === '' && in_array('birth_place', $required, true)) $missing[] = 'مكان الميلاد';
            if ($phone === '' && in_array('phone', $required, true)) $missing[] = 'رقم الهاتف';
            if ($guardianPhone === '' && in_array('guardian_phone', $required, true)) $missing[] = 'هاتف ولي الأمر';
            if ($missing) {
                $rowError('بيانات ناقصة في هذا السطر: ' . implode('، ', $missing) . '.');
                continue;
            }

            if (empty($birthDate) || !strtotime($birthDate)) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => "تاريخ الميلاد غير صالح أو فارغ (صيغة YYYY-MM-DD مطلوبة).",
                ];
                continue;
            }

            // Same central admission rules as the registration form
            $admissionRules = app(\App\Services\AdmissionRulesService::class);
            $admissionCity = Branch::whereKey($branchId ?: $user?->branch_id)->value('city');
            $admissionCheck = $admissionRules->evaluate(
                $studyType,
                $gender,
                $admissionCity,
                Carbon::parse($birthDate)->startOfDay(),
                $admissionRules->referenceDate(),
                $yearId ? (int) $yearId : null
            );
            if (!$admissionCheck['allowed']) {
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => $admissionCheck['message'],
                ];
                continue;
            }

            // Health & Disability mapping
            $hasDisability = !empty($row['has_disability']) && in_array(mb_strtolower($row['has_disability']), ['1', 'true', 'نعم', 'yes']);
            $disabilityType = trim((string)($row['disability_type'] ?? ''));
            $healthStatus = trim((string)($row['health_status'] ?? ''));
            $chronicDiseases = trim((string)($row['chronic_diseases'] ?? ''));

            // A row without a 12-digit national ID is a non-Libyan file: it is saved as a draft and goes through central approval.
            $nonLibyan = strlen($nationalId) !== 12;

            try {
                $studentData = [
                    'national_id' => $nationalId,
                    'first_name' => $firstName,
                    'father_name' => $fatherName,
                    'grandfather_name' => $grandfatherName ?: '—',
                    'family_name' => $familyName,
                    'mother_name' => $motherName,
                    'gender' => $gender,
                    'birth_date' => $birthDate,
                    'birth_place' => $birthPlace,
                    'nationality' => $nationality,
                    'religion' => $religion ?: null,
                    'phone' => $phone,
                    'guardian_phone' => $guardianPhone,
                    'guardian_name' => $guardianName ?: null,
                    'guardian_relationship' => $guardianRel ?: null,
                    'emergency_contact' => $emergencyContact ?: null,
                    'address' => $address ?: null,
                    'blood_type' => $bloodType ?: null,
                    'ministry_student_id' => $ministryId ?: null,
                    'branch_id' => $branchId,
                    'department_id' => $departmentId,
                    'current_study_year_id' => $studyYearId,
                    'study_type' => $studyType,
                    'enrolled_academic_year_id' => $yearId,
                    'academic_status' => $nonLibyan ? 'NEW_DRAFT' : 'ENROLLED_ACTIVE',
                    'has_disability' => $hasDisability,
                    'disability_type' => $disabilityType ?: null,
                    'health_status' => $healthStatus ?: null,
                    'chronic_diseases' => $chronicDiseases ?: null,
                    'email' => trim((string)($row['email'] ?? '')) ?: null,
                    // Empty identifiers are stored as NULL so the unique indexes accept many rows without one.
                    'nationality_category' => strlen($nationalId) === 12 ? 'LIBYAN' : 'OTHER',
                    'passport_number' => ($passportNumber = strtoupper(trim((string)($row['passport_number'] ?? '')))) !== '' ? $passportNumber : null,
                    'approved_by' => $nonLibyan ? null : $user?->id,
                    'approved_at' => $nonLibyan ? null : Carbon::now(),
                    'notes' => $nonLibyan
                        ? 'حُفظ كمسودة لطالب غير ليبي عبر استيراد إكسل، بانتظار الاعتماد المركزي'
                        : ($notes ?: 'تم القيد وتوليد رقم القيد الرسمي عبر استيراد إكسل للدفعة'),
                ];

                $student = DB::transaction(function () use ($studentData, $currentYear, $user, $nonLibyan) {
                    // The number is issued only for a Libyan row; a non-Libyan draft gets it at central approval.
                    if (!$nonLibyan) {
                        $tempStudent = new Student($studentData);
                        if ($currentYear) {
                            $tempStudent->setRelation('enrolledAcademicYear', $currentYear);
                        }
                        $studentData['academic_number'] = $this->numberGenerator->generate($tempStudent);
                    }
                    $newStudent = Student::create($studentData);

                    \App\Models\StudentStatusHistory::create([
                        'student_id' => $newStudent->id,
                        'old_status' => null,
                        'new_status' => $newStudent->academic_status,
                        'event_type' => $nonLibyan ? 'STATUS_CHANGE' : 'RENEWAL',
                        'reason' => $nonLibyan
                            ? 'حفظ طالب غير ليبي كمسودة عبر استيراد الدفعة بانتظار الاعتماد المركزي'
                            : 'قيد جديد وتوليد رقم قيد أكاديمي رسمي عبر استيراد الدفعة',
                        'changed_by' => $user?->id,
                        'event_date' => Carbon::now(),
                        'meta' => [
                            'academic_number' => $newStudent->academic_number,
                            'branch_id' => $newStudent->branch_id,
                        ],
                    ]);

                    return $newStudent;
                });

                $imported[] = [
                    'id' => $student->id,
                    'academic_number' => $student->academic_number,
                    'full_name' => $student->full_name,
                    'national_id' => $student->national_id,
                    'branch_name' => $student->branch?->name ?? '—',
                    'study_year_name' => $student->currentStudyYear?->name ?? '—',
                ];

            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Batch import row failed: ' . $e->getMessage(), ['row' => $rowNum]);
                $errors[] = [
                    'row' => $rowNum,
                    'national_id' => $nationalId,
                    'name' => "{$firstName} {$familyName}",
                    'error' => 'تعذر حفظ هذا السطر. راجع بياناته وأعد المحاولة.',
                ];
            }
        }

        $importedCount = count($imported);
        $failedCount = count($errors);
        $createdBranchesUnique = array_values(array_unique($createdBranches));

        $branchNotice = !empty($createdBranchesUnique)
            ? ' (تم إنشاء وإضافة ' . count($createdBranchesUnique) . ' فرعاً جديداً لدليل الفروع تلقائياً: ' . implode('، ', $createdBranchesUnique) . ')'
            : '';

        return response()->json([
            'success' => $importedCount > 0,
            'message' => "اكتملت عملية الاستيراد: تم قيد وتوليد أرقام القيد لـ {$importedCount} طالباً بنجاح، وفشل {$failedCount} صفوف{$branchNotice}.",
            'imported_count' => $importedCount,
            'failed_count' => $failedCount,
            'imported_students' => $imported,
            'created_branches' => $createdBranchesUnique,
            'errors' => $errors,
        ], $importedCount > 0 ? 200 : 422);
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('Batch student import critical failure: ' . $e->getMessage(), [
            'trace' => $e->getTraceAsString(),
            'user_id' => \Illuminate\Support\Facades\Auth::id(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'حدث خطأ أثناء معالجة ملف استيراد الطلاب: ' . $e->getMessage(),
            'error'   => $e->getMessage(),
        ], 422);
    }
}

    /**
     * Unified Sample Template Downloader (Supports ?format=xlsx or ?format=csv).
     */
    public function downloadSampleTemplate(Request $request)
    {
        $format = strtolower($request->query('format', 'csv'));
        if ($format === 'xlsx' || $format === 'excel') {
            return $this->downloadSampleXlsx();
        }
        return $this->downloadSampleCsv();
    }

    /**
     * Download official Excel (.xlsx) template for bulk student registration.
     */
    public function downloadSampleXlsx()
    {
        try {
            if (!class_exists(\Shuchkin\SimpleXLSXGen::class)) {
                $fallback = app_path('Support/SimpleXLSXGen.php');
                if (file_exists($fallback)) {
                    require_once $fallback;
                }
            }

            $headers = [
                'الرقم الوطني', 'الاسم الأول', 'اسم الأب', 'اسم الجد', 'اللقب (اسم العائلة)',
                'اسم الأم', 'الجنس', 'تاريخ الميلاد', 'مكان الميلاد', 'الجنسية', 'الديانة',
                'رقم الهاتف', 'هاتف ولي الأمر', 'اسم ولي الأمر', 'صلة القرابة', 'رقم الطوارئ',
                'العنوان ومحل الإقامة', 'فصيلة الدم', 'الفرع التعليمي', 'القسم العلمي',
                'السنة الدراسية', 'نظام القيد', 'رقم القيد الوزاري', 'ملاحظات'
            ];

            $sampleBranch = Branch::where('is_active', true)->first()?->name ?? 'فرع طرابلس المركزي';
            $sampleBranch2 = Branch::where('is_active', true)->skip(1)->first()?->name ?? 'فرع بنغازي التعليمي';
            $sampleBranch3 = Branch::where('is_active', true)->skip(2)->first()?->name ?? 'فرع مصراتة التعليمي';

            $sampleRows = [
                $headers,
                [
                    '120050012345', 'عبدالرحمن', 'علي', 'محمد', 'الورفلي',
                    'عائشة سالم المبروك', 'ذكر', '2005-04-12', 'طرابلس', 'ليبي', 'مسلم',
                    '091-2345678', '092-3456789', 'علي محمد الورفلي', 'أب', '091-2345678',
                    'طرابلس - حي الأندلس', 'O+', $sampleBranch, 'قسم الشريعة والقانون',
                    'السنة الأولى', 'نظامي', 'MIN-2026-001', 'مستوفي كافة مسوغات القبول'
                ],
                [
                    '220060098765', 'فاطمة', 'عمر', 'إبراهيم', 'المصراتي',
                    'خديجة أحمد التاجوري', 'أنثى', '2006-08-20', 'مصراتة', 'ليبي', 'مسلم',
                    '091-8765432', '092-7654321', 'عمر إبراهيم المصراتي', 'أب', '092-7654321',
                    'مصراتة - شارع طرابلس', 'A+', $sampleBranch3, 'قسم أصول الدين',
                    'السنة الأولى', 'انتساب', 'MIN-2026-002', 'طالبة انتساب'
                ],
                [
                    '120040055443', 'إبراهيم', 'مصطفى', 'عبدالسلام', 'البرغثي',
                    'فاطمة عبد القادر', 'ذكر', '2004-11-05', 'بنغازي', 'ليبي', 'مسلم',
                    '091-5544332', '092-6655443', 'مصطفى عبدالسلام البرغثي', 'أب', '091-5544332',
                    'بنغازي - الحدائق', 'B+', $sampleBranch2, 'قسم الدراسات الإسلامية',
                    'السنة الثانية', 'نظامي', 'MIN-2026-003', 'منقول من السنة التمهيدية'
                ],
            ];

            if (class_exists(\Shuchkin\SimpleXLSXGen::class)) {
                $xlsx = \Shuchkin\SimpleXLSXGen::fromArray($sampleRows);
                $filename = 'استمارة_القبول_الموحدة_نموذج_الاستيراد_الجماعي.xlsx';

                return response()->streamDownload(function () use ($xlsx) {
                    echo (string) $xlsx;
                }, $filename, [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]);
            }

            return $this->downloadSampleCsv();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('downloadSampleXlsx failed: ' . $e->getMessage(), [
                'exception' => $e
            ]);
            return $this->downloadSampleCsv();
        }
    }

    /**
     * Download sample CSV template for bulk student registration.
     */
    public function downloadSampleCsv()
    {
        $filename = 'استمارة_القبول_الموحدة_نموذج_الاستيراد.csv';

        $columns = [
            'الرقم الوطني', 'الاسم الأول', 'اسم الأب', 'اسم الجد', 'اللقب',
            'اسم الأم', 'الجنس', 'تاريخ الميلاد', 'مكان الميلاد', 'الجنسية',
            'الديانة', 'الهاتف', 'هاتف ولي الأمر', 'اسم ولي الأمر', 'صلة القرابة',
            'رقم الطوارئ', 'العنوان', 'فصيلة الدم', 'الفرع', 'القسم', 'السنة الدراسية',
            'صفة القيد', 'رقم المنظومة', 'الملاحظات'
        ];

        $sampleBranch = Branch::where('is_active', true)->first()?->name ?? 'فرع طرابلس المركزي';

        $sampleRow1 = [
            '120050012345', 'عبدالرحمن', 'علي', 'محمد', 'الورفلي',
            'عائشة سالم المبروك', 'ذكر', '2005-04-12', 'طرابلس', 'ليبي',
            'مسلم', '091-2345678', '092-3456789', 'علي محمد الورفلي', 'أب',
            '091-2345678', 'طرابلس - حي الأندلس', 'O+', $sampleBranch, '1', '1',
            'نظامي', 'MIN-2026-001', 'مستوفي مسوغات القبول'
        ];

        $sampleRow2 = [
            '220060098765', 'فاطمة', 'عمر', 'إبراهيم', 'المصراتي',
            'خديجة أحمد', 'أنثى', '2006-08-20', 'مصراتة', 'ليبي',
            'مسلم', '091-8765432', '092-7654321', 'عمر إبراهيم المصراتي', 'أب',
            '092-7654321', 'مصراتة - شارع طرابلس', 'A+', $sampleBranch, '1', '1',
            'انتساب', 'MIN-2026-002', 'طالبة انتساب'
        ];

        $callback = function () use ($columns, $sampleRow1, $sampleRow2) {
            $file = fopen('php://output', 'w');
            fputs($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns);
            fputcsv($file, $sampleRow1);
            fputcsv($file, $sampleRow2);
            fclose($file);
        };

        return response()->streamDownload($callback, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function getStudentHeaderMap(): array
    {
        return [
            'national_id' => 'national_id',
            'الرقم الوطني' => 'national_id',
            'رقم القيد الوطني' => 'national_id',
            'الرقم_الوطني' => 'national_id',
            'رقم الهوية' => 'national_id',
            'national id' => 'national_id',
            'nid' => 'national_id',

            'first_name' => 'first_name',
            'الاسم الأول' => 'first_name',
            'الاسم الاول' => 'first_name',
            'اسم الطالب' => 'first_name',
            'الاسم' => 'first_name',
            'first name' => 'first_name',

            'father_name' => 'father_name',
            'اسم الأب' => 'father_name',
            'اسم الاب' => 'father_name',
            'father name' => 'father_name',

            'grandfather_name' => 'grandfather_name',
            'اسم الجد' => 'grandfather_name',
            'grandfather name' => 'grandfather_name',

            'family_name' => 'family_name',
            'اللقب' => 'family_name',
            'اسم العائلة' => 'family_name',
            'القب' => 'family_name',
            'اللقب (اسم العائلة)' => 'family_name',
            'family name' => 'family_name',
            'last name' => 'family_name',

            'mother_name' => 'mother_name',
            'اسم الأم' => 'mother_name',
            'اسم الام' => 'mother_name',
            'mother name' => 'mother_name',

            'gender' => 'gender',
            'الجنس' => 'gender',
            'الجنس (ذكر/أنثى)' => 'gender',
            'النوع' => 'gender',

            'birth_date' => 'birth_date',
            'تاريخ الميلاد' => 'birth_date',
            'تاريخ الميلاد (yyyy-mm-dd)' => 'birth_date',
            'تاريخ الولادة' => 'birth_date',
            'birth date' => 'birth_date',
            'dob' => 'birth_date',

            'birth_place' => 'birth_place',
            'مكان الميلاد' => 'birth_place',
            'مكان الولادة' => 'birth_place',
            'محل الميلاد' => 'birth_place',
            'birth place' => 'birth_place',

            'nationality' => 'nationality',
            'الجنسية' => 'nationality',

            'religion' => 'religion',
            'الديانة' => 'religion',
            'الدين' => 'religion',

            'phone' => 'phone',
            'الهاتف' => 'phone',
            'رقم الهاتف' => 'phone',
            'هاتف الطالب' => 'phone',
            'رقم هاتف الطالب' => 'phone',

            'guardian_phone' => 'guardian_phone',
            'هاتف ولي الأمر' => 'guardian_phone',
            'هاتف ولي الامر' => 'guardian_phone',
            'رقم ولي الأمر' => 'guardian_phone',

            'guardian_name' => 'guardian_name',
            'اسم ولي الأمر' => 'guardian_name',
            'اسم ولي الامر' => 'guardian_name',
            'ولي الأمر' => 'guardian_name',

            'guardian_relationship' => 'guardian_relationship',
            'صلة القرابة' => 'guardian_relationship',
            'صلة ولي الأمر' => 'guardian_relationship',

            'emergency_contact' => 'emergency_contact',
            'رقم الطوارئ' => 'emergency_contact',
            'هاتف الطوارئ' => 'emergency_contact',
            'طوارئ' => 'emergency_contact',

            'study_type' => 'study_type',
            'صفة القيد' => 'study_type',
            'نظام القيد' => 'study_type',
            'نظام القيد (نظامي/انتساب)' => 'study_type',
            'نوع الدراسة' => 'study_type',

            'branch_id' => 'branch_id',
            'branch' => 'branch',
            'الفرع' => 'branch',
            'اسم الفرع' => 'branch',
            'رمز الفرع' => 'branch',
            'كود الفرع' => 'branch',
            'الفرع التعليمي' => 'branch',
            'الفرع التعليمي (الاسم أو الرمز)' => 'branch',

            'department_id' => 'department_id',
            'department' => 'department',
            'القسم' => 'department',
            'اسم القسم' => 'department',
            'التخصص' => 'department',
            'القسم العلمي' => 'department',

            'current_study_year_id' => 'current_study_year_id',
            'study_year' => 'study_year',
            'السنة الدراسية' => 'study_year',
            'المرحلة الدراسية' => 'study_year',
            'المرحلة' => 'study_year',

            'blood_type' => 'blood_type',
            'فصيلة الدم' => 'blood_type',
            'فصيلة_الدم' => 'blood_type',

            'address' => 'address',
            'العنوان' => 'address',
            'محل الإقامة' => 'address',
            'العنوان ومحل الإقامة' => 'address',

            'ministry_student_id' => 'ministry_student_id',
            'رقم المنظومة' => 'ministry_student_id',
            'رقم القيد الوزاري' => 'ministry_student_id',
            'رقم منظومة الوزارة' => 'ministry_student_id',

            'has_disability' => 'has_disability',
            'ذوي الاحتياجات الخاصة' => 'has_disability',
            'إعاقة' => 'has_disability',

            'disability_type' => 'disability_type',
            'نوع الإعاقة' => 'disability_type',

            'health_status' => 'health_status',
            'الحالة الصحية' => 'health_status',

            'chronic_diseases' => 'chronic_diseases',
            'الأمراض المزمنة' => 'chronic_diseases',

            'email' => 'email',
            'البريد الإلكتروني' => 'email',
            'البريد الالكتروني' => 'email',

            'passport_number' => 'passport_number',
            'جواز السفر' => 'passport_number',
            'رقم جواز السفر' => 'passport_number',

            'notes' => 'notes',
            'ملاحظات' => 'notes',
            'الملاحظات' => 'notes',
        ];
    }

    private function normalizeDate(string $rawDate): string
    {
        $rawDate = trim($rawDate);
        if (empty($rawDate)) {
            return '';
        }

        // Check if numeric Excel timestamp (e.g. 38500 = ~2005)
        if (is_numeric($rawDate) && floatval($rawDate) > 10000 && floatval($rawDate) < 60000) {
            $unixTime = (intval($rawDate) - 25569) * 86400;
            return gmdate('Y-m-d', $unixTime);
        }

        // Format slashes DD/MM/YYYY or YYYY/MM/DD
        if (str_contains($rawDate, '/')) {
            $parts = explode('/', $rawDate);
            if (count($parts) === 3) {
                if (strlen($parts[0]) === 4) {
                    // YYYY/MM/DD
                    return sprintf('%04d-%02d-%02d', $parts[0], $parts[1], $parts[2]);
                } else {
                    // DD/MM/YYYY
                    return sprintf('%04d-%02d-%02d', $parts[2], $parts[1], $parts[0]);
                }
            }
        }

        try {
            return Carbon::parse($rawDate)->format('Y-m-d');
        } catch (\Exception $e) {
            return $rawDate;
        }
    }

    private function detectLibyanCity(string $text): string
    {
        $cities = [
            'طرابلس', 'بنغازي', 'مصراتة', 'الزاوية', 'سبها', 'زليتن', 'طبرق', 'البيضاء',
            'غريان', 'سرت', 'درنة', 'الخمس', 'ترهونة', 'صبراتة', 'اجدابيا', 'الكفرة',
            'يفرن', 'غدامس', 'نالوت', 'بني وليد', 'تاجوراء', 'جنزور'
        ];
        foreach ($cities as $c) {
            if (mb_strpos($text, $c) !== false) {
                return $c;
            }
        }
        return 'طرابلس';
    }

    /**
     * Get Student ID Card Data for printing.
     */
    public function getCard(Student $student): JsonResponse
    {
        $student->load(['branch', 'department', 'currentStudyYear', 'enrolledAcademicYear']);

        // QR is built server-side (feature 001 US5): no national ID, nothing sent to a third party.
        // If QR is disabled/unavailable the card degrades to the printed academic number.
        $qrPayload = 'IIIS:STU:' . $student->academic_number;
        try {
            $qrSvg = app(\App\Services\Qr\LocalQrService::class)->dataUri($qrPayload, 140);
        } catch (\RuntimeException) {
            $qrSvg = null;
        }

        return response()->json([
            'success' => true,
            'card' => [
                'student_id' => $student->id,
                'full_name' => $student->full_name,
                'academic_number' => $student->academic_number,
                'ministry_student_id' => $student->ministry_student_id,
                'national_id' => $student->national_id,
                'gender' => $student->gender,
                'gender_label' => $student->gender === 'FEMALE' ? 'طالبة' : 'طالب',
                'birth_date' => $student->birth_date ? $student->birth_date->format('Y-m-d') : null,
                'birth_date_formatted' => $student->birth_date_formatted,
                'age' => $student->age,
                'birth_place' => $student->birth_place,
                'branch_name' => $student->branch ? $student->branch->name : 'الفرع الرئيسي',
                'branch_code' => $student->branch ? $student->branch->code : '01',
                'department_name' => $student->department ? $student->department->name : 'الشريعة الإسلامية',
                'study_year_name' => $student->currentStudyYear ? $student->currentStudyYear->name : 'السنة الأولى',
                'academic_year' => $student->enrolledAcademicYear ? $student->enrolledAcademicYear->name : '2026-2027',
                'study_type_label' => $student->study_type === 'INTISAB' ? 'انتساب' : 'نظامي',
                'blood_type' => $student->blood_type ?? '—',
                'profile_photo_url' => $student->profile_photo_url,
                'signature_url' => $student->signature_url,
                'barcode_code' => $student->academic_number,
                'qr_payload' => $qrPayload,
                'qr_svg' => $qrSvg,
                'issued_date' => \App\Support\InstituteClock::now()->format('Y-m-d'),
                'expiry_date' => \App\Support\InstituteClock::now()->addYear()->format('Y-m-d'),
            ],
        ]);
    }

    /**
     * Branch submits student file to HQ for final approval.
     */
    public function submitToHq(Student $student): JsonResponse
    {
        if ($student->nationality_category === 'OTHER') {
            return $this->submitNonLibyanToHq($student);
        }

        if ($student->academic_status !== 'NEW_DRAFT' && $student->academic_status !== 'REJECTED_REVISION') {
            return response()->json([
                'success' => false,
                'message' => 'الملف مرفوع مسبقاً أو معتمد بالفعل.',
            ], 422);
        }

        $missing = app(StudentDocumentService::class)->missingRequiredTypes($student);
        if (!empty($missing)) {
            $labels = array_map(fn ($type) => StudentDocument::DOCUMENT_TYPES[$type] ?? $type, $missing);

            return response()->json([
                'success' => false,
                'message' => 'لا يُرفع الطلب قبل إرفاق المستندات الإلزامية: ' . implode('، ', $labels) . '.',
                'missing_documents' => $missing,
            ], 422);
        }

        $previousStatus = $student->academic_status;
        $student->academic_status = 'PENDING_HQ';
        $student->save();

        SystemAuditTrail::log(
            eventType: 'ENROLLMENT_SUBMITTED',
            description: "رُفع طلب تسجيل الطالب (المرجع {$student->id}) إلى الإدارة العامة",
            payload: ['student_id' => $student->id, 'branch_id' => $student->branch_id],
            userId: Auth::id(),
            branchId: $student->branch_id,
            modelType: 'Student',
            modelId: $student->id,
            oldValues: ['academic_status' => $previousStatus],
            newValues: ['academic_status' => 'PENDING_HQ'],
        );

        return response()->json([
            'success' => true,
            'message' => 'تم رفع ملف الطالب بنجاح إلى الإدارة العامة للمراجعة والاعتماد.',
            'student' => $student,
        ]);
    }

    /**
     * HQ approves student and generates official Academic Number.
     */
    public function approveByHq(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && !$user->hasGlobalAccessScope()) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: الاعتماد النهائي للطلاب محصور في مسؤولي الإدارة العامة فقط.',
            ], 403);
        }

        // Only a file that actually reached HQ is decided through its open request; a draft keeps the guards below.
        if ($student->academic_status === 'PENDING_HQ' && ($open = $this->openRegistrationRequest($student))) {
            return $this->decideOpenRequestFromLegacyButton($open, AdministrativeRequestService::OUTCOME_APPROVED, $request->input('notes'));
        }

        // A non-Libyan file reaches HQ only through its submission step, after all its documents are attached.
        if ($student->nationality_category === 'OTHER' && $student->academic_status !== 'PENDING_HQ') {
            return response()->json([
                'success' => false,
                'message' => 'لا يُعتمد طلب الطالب غير الليبي قبل رفعه من الفرع للاعتماد المركزي.',
            ], 422);
        }

        // Final approval is refused while a mandatory document for the student's nationality category is missing.
        // Also refused while a mandatory field is empty or an attached file is no longer readable in the vault.
        $docService = app(\App\Services\StudentDocumentService::class);
        $blockMessage = $docService->approvalBlockMessage($student, 'approve-hq');
        if ($blockMessage !== null) {
            return response()->json([
                'success' => false,
                'message' => $blockMessage,
                'missing_documents' => $docService->missingRequiredTypes($student),
                'blockers' => $docService->approvalBlockers($student),
                'redirect_student_id' => $student->id,
            ], 422);
        }

        // The enrollment itself (blockers re-check, number with collision retry, status, approver) lives in one service.
        try {
            app(\App\Services\Registration\RegistrationEnrollmentService::class)->enroll($student, $user, null);
        } catch (\App\Exceptions\RegistrationBlockedException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'blockers' => $e->blockers,
                'redirect_student_id' => $student->id,
            ], 422);
        }

        if ($student->nationality_category === 'OTHER') {
            SystemAuditTrail::log(
                eventType: 'NON_LIBYAN_ENROLLMENT_APPROVED',
                description: "اعتمدت الإدارة العامة طلب تسجيل طالب غير ليبي (المرجع {$student->id}) وصدر رقم القيد {$student->academic_number}",
                payload: ['student_id' => $student->id, 'branch_id' => $student->branch_id, 'academic_number' => $student->academic_number],
                userId: $user?->id,
                branchId: $student->branch_id,
                modelType: 'Student',
                modelId: $student->id,
                oldValues: ['academic_status' => 'PENDING_HQ'],
                newValues: ['academic_status' => 'ENROLLED_ACTIVE', 'academic_number' => $student->academic_number],
            );

            BranchNotice::notify(
                (int) $student->branch_id,
                'اعتماد طالب غير ليبي',
                "اعتمدت الإدارة العامة تسجيل الطالب {$student->full_name} وصدر رقم القيد {$student->academic_number}."
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'تم اعتماد الطالب رسمياً وتثبيت الرقم الأكاديمي الموحد بنجاح.',
            'student' => $student->fresh(['branch', 'department', 'approver']),
        ]);
    }

    /**
     * HQ rejects student file and returns it to branch with notes.
     */
    public function rejectByHq(Request $request, Student $student): JsonResponse
    {
        // MED-6: Must be HQ to reject — mirrors approveByHq guard
        $user = Auth::user();
        if ($user && !$user->hasGlobalAccessScope()) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: إعادة الملفات محصورة في مسؤولي الإدارة العامة فقط.',
            ], 403);
        }

        if ($student->academic_status === 'PENDING_HQ' && ($open = $this->openRegistrationRequest($student))) {
            return $this->decideOpenRequestFromLegacyButton($open, AdministrativeRequestService::OUTCOME_REJECTED, $request->input('rejection_reason'));
        }

        $request->validate([
            'rejection_reason' => 'required|string|min:5',
        ]);

        // A rejected non-Libyan file is KEPT (rows and files) with status REJECTED_REVISION and a numbered decision (client decision C-6).
        if ($student->nationality_category === 'OTHER') {
            return $this->rejectNonLibyanRetained($student, $request->input('rejection_reason'), $user);
        }

        $student->update([
            'academic_status' => 'REJECTED_REVISION',
            'notes' => "سبب إعادة الملف من الإدارة العامة: " . $request->rejection_reason,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تمت إعادة الملف للفرع للتصحيح واستيفاء النواقص.',
            'student' => $student,
        ]);
    }

    /**
     * الطالب غير الليبي يُرفع للإدارة العامة فقط بعد إرفاق كامل مستنداته الإلزامية.
     */
    private function submitNonLibyanToHq(Student $student): JsonResponse
    {
        if (!in_array($student->academic_status, ['NEW_DRAFT', 'REJECTED_REVISION'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'الملف مرفوع مسبقاً أو معتمد بالفعل.',
            ], 422);
        }

        $missing = app(StudentDocumentService::class)->missingRequiredTypes($student);
        if (!empty($missing)) {
            $labels = array_map(fn ($type) => StudentDocument::DOCUMENT_TYPES[$type] ?? $type, $missing);

            return response()->json([
                'success' => false,
                'message' => 'لا يُرفع الطلب قبل إرفاق المستندات الإلزامية: ' . implode('، ', $labels) . '.',
                'missing_documents' => $missing,
            ], 422);
        }

        $previousStatus = $student->academic_status;
        $registrationRequest = DB::transaction(function () use ($student) {
            $student->update(['academic_status' => 'PENDING_HQ']);

            // Idempotent: one open NON_LIBYAN_REGISTRATION request per file, shared with the exceptional path.
            return $this->openRegistrationRequest($student) ?? app(RegistrationSubmissionService::class)->createExceptionalRequest(
                $student, [AdministrativeRequest::TYPE_NON_LIBYAN], 'رُفع ملف الطالب غير الليبي من الفرع بعد استيفاء مستنداته الإلزامية.', null, Auth::user(), []
            );
        });

        SystemAuditTrail::log(
            eventType: 'NON_LIBYAN_ENROLLMENT_SUBMITTED',
            description: "رُفع طلب تسجيل طالب غير ليبي (المرجع {$student->id}) إلى الإدارة العامة",
            payload: ['student_id' => $student->id, 'branch_id' => $student->branch_id],
            userId: Auth::id(),
            branchId: $student->branch_id,
            modelType: 'Student',
            modelId: $student->id,
            oldValues: ['academic_status' => $previousStatus],
            newValues: ['academic_status' => 'PENDING_HQ'],
        );

        return response()->json([
            'success' => true,
            'message' => 'تم رفع طلب تسجيل الطالب غير الليبي إلى الإدارة العامة للاعتماد.',
            'student' => $student->fresh(),
            'request' => $registrationRequest,
        ]);
    }

    /** The open (pending) registration request of a student, if any. */
    private function openRegistrationRequest(Student $student): ?AdministrativeRequest
    {
        return AdministrativeRequest::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->where('status', AdministrativeRequest::STATUS_PENDING)
            ->latest('id')
            ->first();
    }

    /**
     * The HQ "pending registrations" screen still calls approve-hq / reject-hq, and migration 000007 opened a
     * request for every PENDING_HQ file. Instead of refusing (which would freeze HQ approvals after the deploy),
     * the legacy button decides that open request through the same service, permission rule and numbered decision.
     */
    private function decideOpenRequestFromLegacyButton(AdministrativeRequest $open, string $outcome, ?string $notes): JsonResponse
    {
        $user = Auth::user();
        if (!AdministrativeRequestService::canDecide($open, $user)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: البت في هذا الطلب يتطلب صلاحية الاعتماد المركزي لنوعه.',
            ], 403);
        }

        if ($outcome === AdministrativeRequestService::OUTCOME_REJECTED && mb_strlen(trim((string) $notes)) < 5) {
            return response()->json(['success' => false, 'message' => 'يرجى كتابة سبب الرفض (5 أحرف على الأقل).'], 422);
        }

        $decision = app(AdministrativeRequestService::class)->decide($open, $user, $outcome, $notes);

        return response()->json([
            'success' => true,
            'request_id' => $open->id,
            'decision_number' => $decision->decision_number,
            'message' => ($outcome === AdministrativeRequestService::OUTCOME_APPROVED
                ? 'تم اعتماد الطلب وقيد الطالب. رقم القرار: '
                : 'تم رفض الطلب، ويبقى ملف الطالب محفوظاً بحالة «مرفوض». رقم القرار: ') . $decision->decision_number,
        ]);
    }

    /**
     * رفض ملف الطالب غير الليبي (قرار العميل C-6): لا يُحذف ولا يُخفى. يبقى الصف ومستنداته وملفاته المشفرة،
     * وتصبح حالته «مرفوض» (REJECTED_REVISION) مع قرار برقم تسلسلي وإشعار للفرع بالسبب.
     */
    private function rejectNonLibyanRetained(Student $student, string $reason, $user): JsonResponse
    {
        if ($student->academic_status !== 'PENDING_HQ') {
            return response()->json([
                'success' => false,
                'message' => 'لا يُرفض إلا طلب بانتظار قرار الإدارة العامة.',
            ], 422);
        }

        $decision = DB::transaction(function () use ($student, $reason, $user) {
            $decision = app(AdministrativeRequestService::class)->issueDirectDecision(
                AdministrativeRequest::TYPE_NON_LIBYAN,
                $student,
                AdministrativeRequestService::OUTCOME_REJECTED,
                $user,
                $reason,
                ['reasons' => [AdministrativeRequest::TYPE_NON_LIBYAN], 'justification' => 'رفض مباشر لملف تسجيل بانتظار الإدارة العامة بلا طلب مفتوح.', 'payload' => ['direct_rejection' => true]]
            );

            $student->update(['academic_status' => 'REJECTED_REVISION', 'notes' => 'سبب رفض الإدارة العامة: ' . $reason]);

            SystemAuditTrail::log(
                eventType: 'NON_LIBYAN_ENROLLMENT_REJECTED',
                description: "رفضت الإدارة العامة طلب تسجيل طالب غير ليبي (المرجع {$student->id}) وبقي ملفه محفوظاً بحالة مرفوض. السبب: {$reason}",
                payload: ['request_ref' => $student->id, 'branch_id' => $student->branch_id, 'decision_number' => $decision->decision_number, 'reason' => $reason],
                userId: $user?->id,
                branchId: $student->branch_id,
                modelType: 'Student',
                modelId: $student->id,
                oldValues: ['academic_status' => 'PENDING_HQ'],
                newValues: ['academic_status' => 'REJECTED_REVISION'],
            );

            return $decision;
        });

        return response()->json([
            'success' => true,
            'message' => 'تم رفض طلب تسجيل الطالب غير الليبي بالقرار ' . $decision->decision_number . '. يبقى الملف محفوظاً بحالة «مرفوض» ولم يُولَّد رقم قيد.',
            'decision' => $decision,
            'student' => $student->fresh(),
        ]);
    }

    /**
     * طلبات تسجيل الطلاب غير الليبيين بانتظار قرار الإدارة العامة، مع مستنداتها للمعاينة.
     */
    public function nonLibyanPending(): JsonResponse
    {
        return $this->pendingRegistrations(request()->merge(['nationality_group' => 'OTHER']));
    }

    /**
     * كل طلبات اعتماد التسجيل بانتظار قرار الإدارة العامة (ليبيون وغير ليبيين).
     * المصدر نفسه الذي يعدّه مؤشر الإحصائيات (academic_status = PENDING_HQ)، فلا يختلف العدد عن القائمة.
     * nationality_group: LIBYAN | OTHER | (فارغ = الكل). فرع المستخدم يحدده BranchScope تلقائياً.
     */
    public function pendingRegistrations(Request $request): JsonResponse
    {
        $group = $request->input('nationality_group');
        $docService = app(StudentDocumentService::class);

        $students = Student::query()
            ->where('academic_status', 'PENDING_HQ')
            ->when($group === 'OTHER', fn ($q) => $q->where('nationality_category', 'OTHER'))
            ->when($group === 'LIBYAN', fn ($q) => $q->where(fn ($w) => $w->where('nationality_category', '!=', 'OTHER')->orWhereNull('nationality_category')))
            ->with(['branch:id,name', 'department:id,name', 'documents'])
            ->orderBy('updated_at')
            ->get()
            ->map(fn (Student $student) => [
                'id' => $student->id,
                'nationality_category' => $student->nationality_category,
                'is_libyan' => $student->nationality_category !== 'OTHER',
                'national_id' => $student->national_id,
                'academic_number' => $student->academic_number,
                'blockers' => $docService->approvalBlockers($student),
                'full_name' => $student->full_name,
                'nationality' => $student->nationality,
                'passport_number' => $student->passport_number,
                'birth_date' => $student->birth_date,
                'phone' => $student->phone,
                'guardian_phone' => $student->guardian_phone,
                'branch' => $student->branch?->name,
                'department' => $student->department?->name,
                'submitted_at' => $student->updated_at,
                'documents' => $student->documents->map(fn (StudentDocument $document) => [
                    'id' => $document->id,
                    'label' => StudentDocument::DOCUMENT_TYPES[$document->document_type] ?? $document->document_type,
                    'original_name' => $document->original_name,
                    'file_url' => $document->file_url,
                ])->values(),
            ])
            ->values();

        return response()->json(['success' => true, 'students' => $students]);
    }

    /**
     * الطلب المعتمد الذي يقدمه الفرع مع القيد، إن كان معتمداً وغير مستهلك ويطابق هوية الطالب المدخلة.
     */
    private function approvedExceptionFor(Request $request, string $type, ?int $studyYearId): ?AdministrativeRequest
    {
        // Honoured only while the release flag is on (FR-020). The form has no number field, so the approved request is
        // found by the identity it was issued for; a number that is still sent must be that request's.
        if ((string) \App\Services\AdminSettingsService::getSetting('registration.legacy_request_number_enabled', '1') !== '1') {
            return null;
        }

        $service = app(AdministrativeRequestService::class);
        $identity = AdministrativeRequestService::normalizeIdentity($request->all());
        $found = $service->findApproved($type, $identity, $studyYearId);
        if (!$found) {
            return null;
        }
        if ($request->filled('admission_request_id') && (int) $found->id !== (int) $request->input('admission_request_id')) {
            return null;
        }

        return $found;
    }

    /** A student past the first year, or one brought over with an old study number, was admitted before: no age rule (decision of 2026-12-18). */
    private function isPreviousStudent(Student $student): bool
    {
        return (int) $student->currentStudyYear?->level_order > 1 || $student->legacyNumbers()->exists();
    }

    /**
     * طالب قُبل باستثناء عمر معتمد: تصحيح تاريخ ميلاده لا يُعاد فحصه بشرط العمر.
     */
    private function admittedByAgeException(Student $student): bool
    {
        $approved = AdministrativeRequest::withoutGlobalScopes()->where('status', AdministrativeRequest::STATUS_APPROVED);

        $own = (clone $approved)->where('student_id', $student->id)->get()
            ->contains(fn (AdministrativeRequest $r) => in_array(AdministrativeRequest::TYPE_AGE_EXCEPTION, $r->reasonTypes(), true));
        if ($own) {
            return true;
        }

        // A request filed before the student file existed carries the identity only, and is spent at enrolment.
        $identity = array_filter(AdministrativeRequestService::normalizeIdentity($student->only(['national_id', 'passport_number', 'administrative_number'])));
        if ($identity === []) {
            return false;
        }

        return (clone $approved)
            ->where('request_type', AdministrativeRequest::TYPE_AGE_EXCEPTION)
            ->whereNull('student_id')
            ->whereNotNull('consumed_at')
            ->where(function ($q) use ($identity) {
                foreach ($identity as $field => $value) {
                    $q->orWhere($field, $value);
                }
            })
            ->exists();
    }

    /** الرقم الأول من الرقم الوطني يحدد الجنس: 1 ذكر، 2 أنثى. */
    private const GENDER_BY_NATIONAL_ID_DIGIT = ['1' => 'MALE', '2' => 'FEMALE'];

    /**
     * الليبي: الجنسية «ليبي» فقط. غيره: جنسية أجنبية من القائمة الثابتة (ليبي مرفوضة).
     */
    private function nationalityRules(Request $request, ?string $currentNationality = null): array
    {
        if (in_array($request->input('nationality_category'), Student::LIBYAN_CATEGORIES, true)) {
            return ['required', Rule::in([Student::LIBYAN_NATIONALITY])];
        }

        // The list is managed by HQ. A student already recorded with a since-deactivated nationality keeps it until changed.
        $allowed = Nationality::activeNames();
        if ($currentNationality && $currentNationality !== Student::LIBYAN_NATIONALITY) {
            $allowed[] = $currentNationality;
        }

        return ['required', 'string', Rule::in($allowed)];
    }

    /**
     * للطالب الليبي: تُفرض الجنسية «ليبي»، ويُستخرج الجنس من أول رقم في الرقم الوطني.
     * الخادم هو المرجع، فيُستبدل الجنس الذي أرسلته الواجهة بالمستخرج من الرقم الوطني.
     */
    private function applyLibyanNationalityAndGender(Request $request): void
    {
        $category = (string) $request->input('nationality_category', '');
        if (!in_array($category, Student::LIBYAN_CATEGORIES, true)) {
            return;
        }

        $request->merge(['nationality' => Student::LIBYAN_NATIONALITY]);

        $national = preg_replace('/\s+/', '', (string) $request->input('national_id', ''));
        if ($category !== 'LIBYAN' || $national === '') {
            return;
        }

        $gender = self::GENDER_BY_NATIONAL_ID_DIGIT[substr($national, 0, 1)] ?? null;
        if ($gender === null) {
            throw ValidationException::withMessages([
                'national_id' => 'الرقم الوطني يجب أن يبدأ بالرقم 1 (ذكر) أو 2 (أنثى) لتحديد الجنس.',
            ]);
        }

        $request->merge(['gender' => $gender]);
    }

    /**
     * يطبّق قواعد الهوية وفق تصنيف الجنسية، ويطبّع القيم، ويعيد الحقول المسموح حفظها.
     * الخادم هو المرجع: إخفاء الحقول في الواجهة لا يُغني عن هذا التحقق.
     */
    private function validatedIdentity(Request $request, string $category, ?int $ignoreStudentId): array
    {
        $national = preg_replace('/\s+/', '', (string) $request->input('national_id', ''));
        $administrative = trim((string) $request->input('administrative_number', ''));
        $passport = strtoupper(trim((string) $request->input('passport_number', '')));

        $ignore = $ignoreStudentId ? ',' . $ignoreStudentId : '';

        // Any identifier that is provided must be well-formed and unique; the category decides which one is required.
        $rules = ['national_id' => [], 'administrative_number' => [], 'passport_number' => []];

        if ($national !== '') {
            $rules['national_id'][] = 'regex:/^[0-9]{12}$/';
        }
        if ($administrative !== '') {
            $rules['administrative_number'][] = 'max:50';
            $rules['administrative_number'][] = 'regex:/^[A-Za-z0-9\/\-]+$/';
        }
        if ($passport !== '') {
            $rules['passport_number'][] = 'max:50';
            $rules['passport_number'][] = 'regex:/^[A-Z0-9]+$/';
        }

        match ($category) {
            'LIBYAN' => $rules['national_id'][] = 'required',
            'LIBYAN_NO_NATIONAL_ID' => $rules['administrative_number'][] = 'required',
            default => $rules['passport_number'][] = 'required',
        };

        foreach (['national_id' => $national, 'administrative_number' => $administrative, 'passport_number' => $passport] as $field => $value) {
            if ($value !== '') {
                $rules[$field][] = 'unique:students,' . $field . $ignore;
            }
        }

        $validator = Validator::make([
            'national_id' => $national,
            'administrative_number' => $administrative,
            'passport_number' => $passport,
        ], array_filter($rules), [
            'national_id.required' => 'الرقم الوطني إلزامي للطالب الليبي.',
            'national_id.regex' => 'الرقم الوطني يجب أن يتكون من 12 رقماً بالضبط.',
            'national_id.unique' => 'الرقم الوطني مسجل لطالب آخر.',
            'administrative_number.required' => 'الرقم الإداري إلزامي للطالب الليبي بدون رقم وطني.',
            'administrative_number.regex' => 'الرقم الإداري يجب أن يحتوي على أحرف لاتينية وأرقام و(-) أو (/) فقط.',
            'administrative_number.unique' => 'الرقم الإداري مسجل لطالب آخر.',
            'passport_number.required' => 'رقم جواز السفر إلزامي لباقي الجنسيات.',
            'passport_number.regex' => 'رقم الجواز يجب أن يحتوي على أحرف لاتينية وأرقام فقط.',
            'passport_number.unique' => 'رقم الجواز مسجل لطالب آخر.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return [
            'nationality_category' => $category,
            'national_id' => $national !== '' ? $national : null,
            'administrative_number' => $administrative !== '' ? $administrative : null,
            'passport_number' => $passport !== '' ? $passport : null,
        ];
    }

    /**
     * الفرع الذي سيُحفظ القيد تحته، لتطبيق شروط العمر على المدينة الصحيحة.
     */
    private function ruleBranchId(Request $request, $user): ?int
    {
        $requested = $request->input('branch_id');

        if ($user && $user->hasGlobalAccessScope() && !empty($requested)) {
            return (int) $requested;
        }

        if ($user) {
            return $user->branch_id ?? 1;
        }

        return (int) ($requested ?: 1);
    }

    /**
     * يتعرف على خطأ التفرد في قاعدة البيانات (SQLite وMySQL).
     */
    private function isUniqueViolation(QueryException $e): bool
    {
        // An academic_number collision is NOT a duplicate identity (it is retried by the number generator);
        // every other unique violation keeps the pre-002 meaning.
        return \App\Support\UniqueViolation::kind($e) !== \App\Support\UniqueViolation::ACADEMIC_NUMBER
            && (str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry'));
    }

    private function duplicateIdentityResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'يوجد قيد سابق لطالب بالهوية نفسها (الرقم الوطني أو الإداري أو الجواز)، ولا يُسمح بتكرار القيد.',
        ], 422);
    }

    /**
     * Store the three sensitive student files in the encrypted vault (multipart or *_base64 data URI).
     * The declared MIME is ignored: SecureFileVaultService sniffs magic bytes, size and malware heuristics.
     * All-or-nothing: on the first rejected file the ones already stored are removed and a 422 is returned.
     *
     * @return array{0: array<string,string>, 1: ?JsonResponse} [column => vault path, error response]
     */
    private function storeSensitiveUploads(Request $request, ?int $branchId): array
    {
        $map = [
            'profile_photo' => ['profile_photo_path', 'students/photos'],
            'signature' => ['digital_signature_path', 'students/signatures'],
            'medical_report' => ['medical_report_path', 'students/medical'],
        ];

        $items = [];
        foreach ($map as $field => [$column, $category]) {
            if ($request->hasFile($field)) {
                $items[$field] = ['file' => $request->file($field), 'category' => $category];
            } elseif (!empty($request->input("{$field}_base64"))) {
                $items[$field] = ['file' => (string) $request->input("{$field}_base64"), 'category' => $category];
            }
        }
        if ($items === []) {
            return [[], null];
        }

        $result = app(SecureFileVaultService::class)->storeMany($items, $branchId);
        if (!$result['success']) {
            return [[], response()->json([
                'success' => false,
                'code' => 'FILE_REJECTED',
                'message' => $result['error'],
                'field' => $result['field'],
            ], 422)];
        }

        $columns = [];
        foreach ($result['paths'] as $field => $path) {
            $columns[$map[$field][0]] = $path;
        }

        return [$columns, null];
    }

    /**
     * Helper to attach various registration documents.
     */
    private const DOC_FILE_INPUTS = [
        'doc_basic_education' => ['BASIC_EDUCATION_CERT', null],
        'doc_birth_certificate' => ['BIRTH_CERT', null],
        'doc_medical_report' => ['DISABILITY_MEDICAL_REP', null],
        'doc_family_book' => ['OTHER', 'صورة كتيب العائلة'],
        'doc_good_conduct' => ['OTHER', 'شهادة حسن سيرة وسلوك'],
        'doc_guardian_pledge' => ['OTHER', 'إقرار وتعهد ولي الأمر'],
    ];

    /**
     * أنواع المستندات المرسلة فعلياً مع الطلب (ملفات، أو documents[TYPE]، أو Base64 في attached_documents).
     *
     * @return string[]
     */
    private function incomingDocumentTypes(Request $request): array
    {
        $types = [];

        foreach (self::DOC_FILE_INPUTS as $inputKey => [$docType]) {
            if ($request->hasFile($inputKey)) {
                $types[] = $docType;
            }
        }

        foreach ((array) $request->file('documents', []) as $docType => $file) {
            if ($file instanceof \Illuminate\Http\UploadedFile && $file->isValid() && array_key_exists($docType, StudentDocument::DOCUMENT_TYPES)) {
                $types[] = $docType;
            }
        }

        foreach ((array) $request->input('attached_documents', []) as $item) {
            if (is_array($item) && !empty($item['base64']) && is_string($item['base64'])) {
                $types[] = StudentDocumentService::resolveType($item['type'] ?? '')[0];
            }
        }

        return array_values(array_unique($types));
    }

    private function handleAttachedDocuments(Request $request, Student $student, $user): void
    {
        $service = app(StudentDocumentService::class);
        $uploadedBy = $user ? $user->id : 1;

        // A document that cannot be stored aborts the whole operation (the caller runs inside a transaction on creation).
        $save = function (string $docType, $input, string $name, ?string $notes) use ($service, $student, $uploadedBy) {
            $result = $service->store($student, $docType, $input, $name, $notes, $uploadedBy);
            if (!($result['success'] ?? false)) {
                throw ValidationException::withMessages([
                    'documents' => (StudentDocument::DOCUMENT_TYPES[$docType] ?? $docType) . ': ' . ($result['message'] ?? 'تعذر حفظ المستند.'),
                ]);
            }
        };

        // ملفات مرفوعة مباشرة بأسماء الحقول المعتمدة
        foreach (self::DOC_FILE_INPUTS as $inputKey => [$docType, $notes]) {
            if ($request->hasFile($inputKey)) {
                $file = $request->file($inputKey);
                $save($docType, $file, $file->getClientOriginalName(), $notes);
            }
        }

        // documents[TYPE] = ملف (نموذج القيد في الواجهة)
        foreach ((array) $request->file('documents', []) as $docType => $file) {
            if ($file instanceof \Illuminate\Http\UploadedFile && array_key_exists($docType, StudentDocument::DOCUMENT_TYPES)) {
                $save($docType, $file, $file->getClientOriginalName(), null);
            }
        }

        // مستندات مرسلة كمصفوفة Base64: attached_documents[] = {type, base64, name}
        // النوع قد يكون مفتاحاً معتمداً أو عنواناً عربياً، ويُحوَّل إلى المفتاح المناسب
        $items = $request->input('attached_documents');
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if (!is_array($item) || empty($item['base64']) || !is_string($item['base64'])) {
                continue;
            }
            [$docType, $notes] = StudentDocumentService::resolveType($item['type'] ?? '');
            $name = is_string($item['name'] ?? null) && $item['name'] !== '' ? $item['name'] : 'document_' . time();
            $save($docType, $item['base64'], $name, $notes);
        }
    }

    /**
     * أرشفة ملف الطالب (مسموحة لمدير الفرع لطلابه وللمدير العام لكافة الطلاب)
     */
    public function archive(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('archive', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: ليس لديك صلاحية أرشفة طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $reason = $request->input('reason', 'أرشفة السجل الأكاديمي للطالب');

        $student->update([
            'is_archived'    => true,
            'archived_at'    => Carbon::now(),
            'archived_by'    => $user?->id,
            'archive_reason' => $reason,
        ]);

        // تسجيل في سجل التدقيق الأمني
        SystemAuditTrail::log(
            eventType: 'STUDENT_ARCHIVED',
            description: "تمت أرشفة ملف الطالب [{$student->full_name}] (رقم القيد: {$student->academic_number}) بواسطة المستخدم [{$user?->name}] - سبب الأرشفة: {$reason}",
            payload: [
                'student_id'      => $student->id,
                'full_name'       => $student->full_name,
                'academic_number' => $student->academic_number,
                'national_id'     => $student->national_id,
                'branch_id'       => $student->branch_id,
                'reason'          => $reason,
            ],
            userId: $user?->id,
            branchId: $student->branch_id,
            modelType: 'Student',
            modelId: $student->id,
            oldValues: ['is_archived' => false],
            newValues: ['is_archived' => true, 'archive_reason' => $reason]
        );

        return response()->json([
            'success' => true,
            'message' => "تمت أرشفة ملف الطالب «{$student->full_name}» بنجاح.",
            'student' => $student->fresh(['branch', 'department', 'currentStudyYear']),
        ]);
    }

    /**
     * استعادة الطالب من الأرشيف إلى السجل الفعال
     */
    public function restore(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if ($user && $user->cannot('restore', $student)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: ليس لديك صلاحية استرجاع طالب يتبع فرعاً تعليمياً آخر.',
            ], 403);
        }

        $student->update([
            'is_archived'    => false,
            'archived_at'    => null,
            'archived_by'    => null,
            'archive_reason' => null,
        ]);

        // تسجيل في سجل التدقيق الأمني
        SystemAuditTrail::log(
            eventType: 'STUDENT_RESTORED',
            description: "تم استرجاع ملف الطالب [{$student->full_name}] (رقم القيد: {$student->academic_number}) من الأرشيف بواسطة المستخدم [{$user?->name}]",
            payload: [
                'student_id'      => $student->id,
                'full_name'       => $student->full_name,
                'academic_number' => $student->academic_number,
                'national_id'     => $student->national_id,
                'branch_id'       => $student->branch_id,
            ],
            userId: $user?->id,
            branchId: $student->branch_id,
            modelType: 'Student',
            modelId: $student->id,
            oldValues: ['is_archived' => true],
            newValues: ['is_archived' => false]
        );

        return response()->json([
            'success' => true,
            'message' => "تم استرجاع ملف الطالب «{$student->full_name}» من الأرشيف بنجاح.",
            'student' => $student->fresh(['branch', 'department', 'currentStudyYear']),
        ]);
    }

    /**
     * حذف الطالب نهائياً من المنظومة (صلاحية حصرية للمدير العام فقط لا غير)
     */
    public function destroy(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح: صلاحية حذف الطالب نهائياً مقتصرة حصراً على المدير العام للمعهد التخصصي للعلوم الشرعية.',
            ], 403);
        }

        $snapshot = [
            'student_id'      => $student->id,
            'full_name'       => $student->full_name,
            'academic_number' => $student->academic_number,
            'national_id'     => $student->national_id,
            'branch_id'       => $student->branch_id,
            'branch_name'     => $student->branch?->name,
            'stage'           => $student->currentStudyYear?->name,
            'department'      => $student->department?->name,
        ];

        $guard = app(DeletionGuard::class);
        try {
            // Refuse before touching the database; re-checked inside the transaction (race with a concurrent insert).
            $guard->assertDeletable('students', $student->id, $snapshot['full_name']);

            DB::transaction(function () use ($student, $snapshot, $user, $request, $guard) {
                $guard->assertDeletable('students', $student->id, $snapshot['full_name']);

                $reason = trim((string) $request->input('reason'));
                if (mb_strlen($reason) < 5) {
                    $reason = 'حذف نهائي لملف طالب غير مكتمل لا يحمل رقم قيد ولا سجلات أكاديمية';
                }

                // سجل التدقيق الملزِم (يفشل صراحةً) ضمن نفس المعاملة، بالقيم القديمة
                app(AuditLedger::class)->record(new AuditRecord(
                    eventType: 'STUDENT_DELETED_PERMANENTLY',
                    entityType: 'student',
                    entityId: $student->id,
                    old: $snapshot,
                    reason: $reason,
                    actorId: $user->id,
                    branchId: $snapshot['branch_id'],
                    description: "تم حذف ملف الطالب [{$snapshot['full_name']}] (رقم القيد: {$snapshot['academic_number']} / الرقم الوطني: {$snapshot['national_id']}) نهائياً من قاعدة البيانات بقرار من المدير العام [{$user->name}]",
                    payload: $snapshot,
                ));

                // تنظيف الملحقات المسودّة فقط (لا درجات ولا حضور ولا طلبات: الحارس منعها)
                $student->documents()->delete();
                $student->notes()->delete();
                $student->behaviors()->delete();
                $student->excuses()->delete();
                $student->statusHistory()->delete();

                $student->delete();
            });
        } catch (DeletionBlockedException $e) {
            return $this->blockedDeletionResponse($e);
        } catch (\Throwable $e) {
            // نُسجِّل السبب الحقيقي ونعيده للمدير العام ليظهر في الواجهة بدلاً من رسالة عامة
            \Illuminate\Support\Facades\Log::error('Student permanent deletion failed', [
                'student_id' => $student->id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'code' => 'STUDENT_DELETE_FAILED',
                'message' => 'تعذر حذف الطالب: ' . class_basename($e) . ' — ' . \Illuminate\Support\Str::limit($e->getMessage(), 240),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "تم حذف ملف الطالب «{$snapshot['full_name']}» نهائياً من المنظومة بنجاح.",
        ]);
    }
}
