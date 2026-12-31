<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdministrativeDecision;
use App\Models\Student;
use App\Services\AdminRequests\RequestTypeRegistry;
use App\Services\AdminSettingsService;
use App\Support\DocumentLogo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Numbered administrative decisions, read side (US4.9 / US4.10, FR-026, FR-028).
 * Branch isolation comes from the read-only BranchScope on AdministrativeDecision: a foreign decision is 404 (or absent from a list).
 * Signatures on the print come from the server directory (AdminSettingsService), never from the request.
 */
class AdministrativeDecisionController extends Controller
{
    public function __construct(private readonly RequestTypeRegistry $registry)
    {
    }

    /**
     * بحث القرارات: بالرقم أو النص أو الطالب أو النوع. يعيد القرار مع الطلب والطالب.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'number' => 'nullable|string|max:20',
            'q' => 'nullable|string|max:100',
            'student_id' => 'nullable|integer|min:1',
            'type' => 'nullable|string|max:40',
        ]);

        $query = AdministrativeDecision::query()
            ->with(['request:id,request_no,request_type,student_id,subject_name', 'issuer:id,name', 'branch:id,name', 'counterpartyBranch:id,name'])
            ->latest('id');

        if (! empty($validated['number'])) {
            $query->where('decision_number', $validated['number']);
        }
        if (! empty($validated['student_id'])) {
            $query->where('student_id', (int) $validated['student_id']);
        }
        if (! empty($validated['type'])) {
            $query->where('decision_type', $validated['type']);
        }
        if (! empty($validated['q'])) {
            $q = trim($validated['q']);
            $query->where(function ($w) use ($q) {
                $w->where('decision_number', 'like', "%{$q}%")
                    ->orWhereHas('request', fn ($r) => $r->withoutGlobalScopes()->where('request_no', 'like', "%{$q}%"));
            });
        }

        $decisions = $query->limit(100)->get();
        $students = $this->studentNames($decisions->pluck('student_id')->filter()->unique()->all());

        return response()->json([
            'success' => true,
            'decisions' => $decisions->map(fn (AdministrativeDecision $d) => $this->summary($d, $students))->values(),
        ]);
    }

    /**
     * قرار واحد برقمه: نصه المطبوع والجهة المصدرة والتوقيعات من الدليل الرسمي للخادم.
     */
    public function show(string $number): JsonResponse
    {
        $decision = AdministrativeDecision::with(['request', 'issuer:id,name', 'branch:id,name', 'counterpartyBranch:id,name'])
            ->where('decision_number', $number)
            ->firstOrFail();

        $students = $this->studentNames($decision->student_id ? [(int) $decision->student_id] : []);
        $student = $decision->student_id ? ($students[(int) $decision->student_id] ?? null) : null;

        return response()->json([
            'success' => true,
            'decision' => $this->summary($decision, $students) + [
                'outcome' => $decision->outcome,
                'notes' => $decision->notes,
                'supersedes_decision_id' => $decision->supersedes_decision_id,
            ],
            'request' => $decision->request ? [
                'id' => $decision->request->id,
                'request_no' => $decision->request->request_no,
                'request_type' => $decision->request->request_type,
                'reasons' => $decision->request->reasons,
            ] : null,
            'student' => $student,
            'branch' => $decision->branch ? ['id' => $decision->branch->id, 'name' => $decision->branch->name] : null,
            'issuer' => $decision->issuer ? ['id' => $decision->issuer->id, 'name' => $decision->issuer->name] : null,
            'text' => $this->renderText($decision, $student),
            'letterhead' => array_intersect_key(AdminSettingsService::getInstituteProfile(), array_flip(['state_name', 'supervising_body', 'supervising_department', 'institute_name']))
                + ['logo_url' => DocumentLogo::dataUri()],
            'signatories' => AdminSettingsService::getSignatoriesFor('administrative_decision', $decision->branch_id ? (int) $decision->branch_id : null),
        ]);
    }

    /** Names of students by id, read without the branch scope: the decision itself was already scoped. */
    private function studentNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Student::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'academic_number', 'first_name', 'father_name', 'grandfather_name', 'family_name'])
            ->mapWithKeys(fn (Student $s) => [(int) $s->id => [
                'id' => (int) $s->id,
                'name' => (string) $s->full_name,
                'academic_number' => $s->academic_number,
            ]])
            ->all();
    }

    private function summary(AdministrativeDecision $d, array $students): array
    {
        return [
            'id' => $d->id,
            'decision_number' => $d->decision_number,
            'decision_type' => $d->decision_type,
            'type_label' => $this->registry->label((string) $d->decision_type),
            'outcome' => $d->outcome,
            'issued_at' => $d->issued_at?->toIso8601String(),
            'issuer' => $d->issuer?->name,
            'request_no' => $d->request?->request_no,
            'student' => $d->student_id ? ($students[(int) $d->student_id] ?? ['id' => (int) $d->student_id, 'name' => null, 'academic_number' => null]) : null,
            'branch' => $d->branch ? ['id' => $d->branch->id, 'name' => $d->branch->name] : null,
            // R-5: the receiving branch of a transfer, shown next to the owner.
            'counterparty_branch' => $d->counterpartyBranch ? ['id' => $d->counterpartyBranch->id, 'name' => $d->counterpartyBranch->name] : null,
        ];
    }

    /** The printable Arabic body of the decision (contracts/admin-request-types.md, «Decision text (print)»). */
    private function renderText(AdministrativeDecision $d, ?array $student): string
    {
        $verdict = $d->outcome === 'APPROVED' ? 'الموافقة على' : 'عدم الموافقة على';
        $label = $this->registry->label((string) $d->decision_type);
        $date = \App\Support\InstituteClock::show($d->issued_at, 'Y-m-d') ?? '';
        $name = $student['name'] ?? '';
        $requestNo = $d->request?->request_no ?? '';
        $text = "قرار رقم {$d->decision_number} بتاريخ {$date} — {$d->issuer?->name}: {$verdict} {$label} للطالب {$name} ({$requestNo})";

        return $d->notes ? $text . '، السبب: ' . $d->notes . '.' : $text . '.';
    }
}
