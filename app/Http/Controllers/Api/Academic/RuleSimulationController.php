<?php

namespace App\Http\Controllers\Api\Academic;

use App\Domain\Rules\Input\EvaluationContext;
use App\Exceptions\Academic\RuleSetException;
use App\Exceptions\AuditWriteFailedException;
use App\Http\Controllers\Controller;
use App\Models\RuleSetVersion;
use App\Models\RuleSimulationCase;
use App\Services\Academic\AcademicAudit;
use App\Services\Academic\AcademicAuditEvent;
use App\Services\Academic\RuleImpactPreviewService;
use App\Services\Academic\RuleSetIntegrityException;
use App\Services\Academic\SimulationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * contracts/api.md "المعاينة والمحاكاة". Simulation and impact preview write nothing; only saving or deleting a named
 * case writes (the case row plus its audit entry, in one transaction). Route middleware carries the permissions:
 * rules.view to simulate and read cases, rules.edit to write cases, rules.impact_preview for the impact preview.
 */
class RuleSimulationController extends Controller
{
    public function __construct(
        private readonly SimulationService $simulation,
        private readonly RuleImpactPreviewService $impact,
        private readonly AcademicAudit $audit,
    ) {}

    /** POST rule-versions/{id}/simulate[?compare_with=] */
    public function simulate(Request $request, int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);
        $validator = Validator::make($request->all() + ['compare_with' => $request->query('compare_with')], $this->inputRules() + $this->compareRule());
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(fn () => $this->ok('', $this->runOn($request, $version, $this->input($request->all()))));
    }

    public function cases(): JsonResponse
    {
        $levels = DB::table('study_years')->pluck('level_order', 'id');

        return $this->ok('', RuleSimulationCase::query()->orderByDesc('is_golden')->orderBy('name')->get()
            ->map(fn (RuleSimulationCase $c) => $this->caseView($c, (int) $levels[$c->study_year_id]))->values()->all());
    }

    /** POST simulation-cases */
    public function storeCase(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->inputRules() + [
            'name' => 'required|string|max:150',
            'expected' => 'nullable|array',
        ], ['name.required' => 'اسم الحالة مطلوب.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        if (RuleSimulationCase::where('name', $request->input('name'))->exists()) {
            return $this->fail('يوجد حالة بهذا الاسم؛ اختر اسماً آخر.', 422, 'DUPLICATE_NAME');
        }

        return $this->guarded(function () use ($request): JsonResponse {
            $input = $this->input($request->all());
            SimulationService::checkMarks($input['marks']);
            $studyYearId = DB::table('study_years')->where('level_order', $input['level'])->value('id');
            if ($studyYearId === null) {
                throw new RuleSetException('UNKNOWN_LEVEL', 'مستوى غير معروف.');
            }

            $case = DB::transaction(function () use ($request, $input, $studyYearId): RuleSimulationCase {
                $case = RuleSimulationCase::create([
                    'name' => trim((string) $request->input('name')),
                    'study_year_id' => $studyYearId,
                    'enrollment_type' => $input['enrollment_type'],
                    'round' => $input['round'],
                    'marks' => $input['marks'],
                    'flags' => $input['flags'],
                    'expected' => $request->input('expected'),
                    'is_golden' => false,
                    'created_by' => $request->user()?->id,
                ]);
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'SIMULATION_CASE_SAVED', entityType: 'rule_simulation_case', entityId: $case->id,
                    new: ['name' => $case->name, 'level' => $input['level'], 'enrollment_type' => $case->enrollment_type, 'round' => $case->round],
                ));

                return $case;
            });

            return $this->ok('تم حفظ الحالة.', $this->caseView($case, (int) $input['level']), 201);
        });
    }

    /** DELETE simulation-cases/{id}: any case except the golden one. */
    public function destroyCase(int $id): JsonResponse
    {
        $case = RuleSimulationCase::findOrFail($id);
        if ($case->is_golden) {
            return $this->fail('حالة الاختبار المرجعية لا تُحذف.', 409, 'GOLDEN_UNDELETABLE');
        }

        return $this->guarded(function () use ($case): JsonResponse {
            DB::transaction(function () use ($case): void {
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'SIMULATION_CASE_DELETED', entityType: 'rule_simulation_case', entityId: $case->id,
                    old: ['name' => $case->name, 'enrollment_type' => $case->enrollment_type, 'round' => $case->round],
                ));
                $case->delete();
            });

            return $this->ok('تم حذف الحالة.');
        });
    }

    /** POST simulation-cases/{id}/run {version_id}[?compare_with=] */
    public function runCase(Request $request, int $id): JsonResponse
    {
        $case = RuleSimulationCase::findOrFail($id);
        $validator = Validator::make($request->all() + ['compare_with' => $request->query('compare_with')], [
            'version_id' => 'required|integer|exists:rule_set_versions,id',
        ] + $this->compareRule(), ['version_id.required' => 'اختر الإصدار المراد التشغيل عليه.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $case): JsonResponse {
            $version = RuleSetVersion::findOrFail((int) $request->input('version_id'));
            $level = (int) DB::table('study_years')->where('id', $case->study_year_id)->value('level_order');
            $input = [
                'level' => $level, 'enrollment_type' => $case->enrollment_type, 'round' => $case->round,
                'marks' => $case->marks ?? [], 'flags' => $case->flags ?? [],
            ];
            $data = $this->runOn($request, $version, $input);
            $mismatches = $this->simulation->mismatches($data['result'], $case->expected);

            return $this->ok('', $data + ['case' => $this->caseView($case, $level), 'matches_expected' => $mismatches === [], 'mismatches' => $mismatches]);
        });
    }

    /** POST rule-versions/{id}/impact-preview {against_version_id, level?}: 501 until a mark source is bound (005). */
    public function impactPreview(Request $request, int $id): JsonResponse
    {
        $proposed = RuleSetVersion::findOrFail($id);
        if (! $this->impact->isAvailable()) {
            return $this->fail('معاينة الأثر تحتاج إلى مصدر الدرجات المخزنة وسيتوفر مع ميزة الدرجات.', 501, 'NOT_AVAILABLE_YET');
        }
        $validator = Validator::make($request->all(), [
            'against_version_id' => 'required|integer|exists:rule_set_versions,id',
            'level' => 'nullable|integer|min:1',
        ], ['against_version_id.required' => 'حدد الإصدار المرجعي (against_version_id).']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(fn () => $this->ok('', $this->impact->preview(
            $proposed,
            RuleSetVersion::findOrFail((int) $request->input('against_version_id')),
            $request->filled('level') ? (int) $request->input('level') : null,
        )));
    }

    /** @return array<string, mixed> */
    private function runOn(Request $request, RuleSetVersion $version, array $input): array
    {
        if ($request->query('compare_with') !== null && $request->query('compare_with') !== '') {
            return $this->simulation->compare($version, RuleSetVersion::findOrFail((int) $request->query('compare_with')), $input);
        }

        return $this->simulation->simulate($version, $input);
    }

    /** @return array<string, mixed> */
    private function inputRules(): array
    {
        return [
            'level' => 'required|integer|min:1',
            'enrollment_type' => 'required|in:REGULAR,INTISAB',
            'round' => 'required|in:' . implode(',', EvaluationContext::ROUNDS),
            'marks' => 'required|array|min:1',
            'flags' => 'nullable|array',
            'flags.medical_report' => 'nullable|boolean',
        ];
    }

    /** @return array<string, mixed> */
    private function compareRule(): array
    {
        return ['compare_with' => 'nullable|integer|exists:rule_set_versions,id'];
    }

    /** @return array{level: int, enrollment_type: string, round: string, marks: array, flags: array} */
    private function input(array $data): array
    {
        return [
            'level' => (int) $data['level'],
            'enrollment_type' => (string) $data['enrollment_type'],
            'round' => (string) $data['round'],
            'marks' => (array) $data['marks'],
            'flags' => (array) ($data['flags'] ?? []),
        ];
    }

    /** @return array<string, mixed> */
    private function caseView(RuleSimulationCase $case, int $level): array
    {
        return [
            'id' => $case->id, 'name' => $case->name, 'level' => $level, 'enrollment_type' => $case->enrollment_type,
            'round' => $case->round, 'marks' => $case->marks, 'flags' => $case->flags, 'expected' => $case->expected,
            'is_golden' => $case->is_golden,
        ];
    }

    private function guarded(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (RuleSetException $e) {
            return $this->fail($e->getMessage(), 422, $e->codeName, $e->errors);
        } catch (RuleSetIntegrityException $e) {
            return $this->fail($e->getMessage(), 409, 'SNAPSHOT_INTEGRITY');
        } catch (AuditWriteFailedException) {
            return $this->fail('تعذّر توثيق العملية في سجل التدقيق؛ لم يُحفظ أي تغيير.', 500, 'AUDIT_FAILED');
        }
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    /** @param array<int, array<string, string>> $errors */
    private function fail(string $message, int $status, ?string $code = null, array $errors = []): JsonResponse
    {
        return response()->json(array_filter(
            ['success' => false, 'status' => 'error', 'message' => $message, 'code' => $code, 'errors' => $errors ?: null],
            fn ($v) => $v !== null,
        ), $status);
    }
}
