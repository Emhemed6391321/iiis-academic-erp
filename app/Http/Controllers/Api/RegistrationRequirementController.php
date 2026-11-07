<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\Registration\RegistrationRequirementResolver;
use App\Services\Registration\RegistrationRequirementsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Registration requirements as data (US2, FR-011..014): read by the wizard, edited from Admin Settings.
 */
class RegistrationRequirementController extends Controller
{
    public function __construct(
        private RegistrationRequirementsRepository $repository,
        private RegistrationRequirementResolver $resolver,
    ) {
    }

    /** GET /students/registration-requirements */
    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'requirements' => $this->repository->load(),
            'document_types' => StudentDocument::DOCUMENT_TYPES,
            'blind_labels' => Student::BLIND_DISABILITY_LABELS,
            'field_catalog' => collect(RegistrationRequirementsRepository::FIELD_CATALOG)->map(fn ($v) => ['label' => $v[0], 'step' => $v[1]]),
            'core_catalog' => RegistrationRequirementsRepository::CORE_CATALOG,
            // US9: whether the caller may finalise a registration (students.approve_branch when the flag is on).
            'approval' => [
                'enforced' => \App\Services\Registration\RegistrationSubmissionService::approvalEnforced(),
                'can_approve' => \App\Services\Registration\RegistrationSubmissionService::canApprove(Auth::user()),
            ],
        ]);
    }

    /** POST /students/registration-requirements/resolve */
    public function resolve(Request $request): JsonResponse
    {
        $user = Auth::user();
        $branchId = $request->input('branch_id');

        // The requirements are institute-wide, but a branch user may only ask on behalf of his own branch.
        if ($branchId !== null && $user && ! $user->hasGlobalAccessScope() && (int) $branchId !== (int) $user->branch_id) {
            abort(404);
        }

        $data = $request->validate([
            'nationality_category' => 'nullable|in:' . implode(',', RegistrationRequirementResolver::CATEGORIES),
            'study_type' => 'nullable|in:REGULAR,INTISAB',
            'current_study_year_id' => 'nullable|integer',
            'has_disability' => 'nullable|boolean',
            'disability_type' => 'nullable|string|max:100',
            'studied_abroad' => 'nullable|boolean',
        ]);

        return response()->json(['success' => true] + $this->resolver->resolve($data));
    }

    /** GET /settings/registration-requirements */
    public function settingsShow(): JsonResponse
    {
        $req = $this->repository->load();

        return response()->json(['success' => true, 'requirements' => $req, 'version' => (int) ($req['version'] ?? 1)]);
    }

    /** PUT /settings/registration-requirements */
    public function settingsUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'requirements' => 'required|array',
            'reason' => 'required|string|min:5|max:500',
        ]);

        $errors = $this->repository->validate($data['requirements']);
        if ($errors) {
            return response()->json(['success' => false, 'message' => 'متطلبات التسجيل غير صالحة.', 'errors' => $errors], 422);
        }

        $saved = $this->repository->save($data['requirements'], trim($data['reason']), Auth::user());

        return response()->json(['success' => true, 'message' => 'تم حفظ متطلبات التسجيل.', 'requirements' => $saved, 'version' => $saved['version']]);
    }

    /** GET /settings/registration-core-fields */
    public function coreFieldsShow(): JsonResponse
    {
        return response()->json(['success' => true, 'fields' => $this->repository->coreFields(), 'catalog' => RegistrationRequirementsRepository::CORE_CATALOG]);
    }

    /** PUT /settings/registration-core-fields */
    public function coreFieldsUpdate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fields' => 'required|array|min:1',
            'fields.*' => 'string',
            'reason' => 'required|string|min:5|max:500',
        ]);

        $errors = $this->repository->validateCoreFields($data['fields']);
        if ($errors) {
            return response()->json(['success' => false, 'message' => $errors[0], 'errors' => ['fields' => $errors]], 422);
        }

        $saved = $this->repository->saveCoreFields($data['fields'], trim($data['reason']), Auth::user());

        return response()->json(['success' => true, 'message' => 'تم حفظ قائمة الحقول الأساسية.', 'fields' => $saved]);
    }
}
