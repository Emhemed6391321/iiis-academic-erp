<?php

namespace App\Http\Controllers\Api\Academic;

use App\Domain\Rules\Validation\Violation;
use App\Exceptions\Academic\RuleSetException;
use App\Exceptions\AuditWriteFailedException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Marks\MarkSheet;
use App\Models\RuleSet;
use App\Models\RuleSetVersion;
use App\Models\Subject;
use App\Models\SubjectYearName;
use App\Services\Academic\RuleSetComparer;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RulesFormImporter;
use App\Services\Academic\RuleSetSnapshotBuilder;
use App\Services\Academic\RuleSetVersionService;
use App\Services\Academic\RuleVersionRollout;
use App\Services\Marks\SheetReviewPrintBuilder;
use App\Support\AcademicLabels;
use App\Support\InstituteClock;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * contracts/api.md "حزم القواعد": rule sets and their versions. Reads need rules.view, creating a draft rules.edit,
 * publish / withdraw rules.publish (route middleware, so edit without publish can never publish). There is no freeze
 * route: freezing happens only on the CentralResultsApproved event.
 */
class RuleSetController extends Controller
{
    /** state conflicts that are a 409 rather than a 422 */
    private const CENTRAL_ONLY = 'استيراد نموذج المقررات متاح للإدارة العامة المركزية فقط.';

    private const CONFLICT_CODES = ['STALE_ROW_VERSION', 'FROZEN_IMMUTABLE', 'VERSION_NOT_EDITABLE', 'NOT_DRAFT', 'NOT_PUBLISHED'];

    public function __construct(
        private readonly RuleSetVersionService $versions,
        private readonly RuleSetSnapshotBuilder $builder,
        private readonly RuleSetComparer $comparer,
        private readonly RuleSetResolver $resolver,
        private readonly RuleVersionRollout $rollout,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $sets = RuleSet::query()
            ->when($request->filled('year_id'), fn ($q) => $q->where('academic_year_id', (int) $request->input('year_id')))
            ->with('versions')
            ->orderBy('academic_year_id')
            ->get();

        $names = Subject::query()->pluck('default_name', 'id')->all();

        return $this->ok('', $sets->map(function (RuleSet $set) use ($names): array {
            $inForce = $this->resolver->effectiveVersion((int) $set->academic_year_id)?->id;

            return [
                'id' => $set->id,
                'academic_year_id' => $set->academic_year_id,
                'subjects' => (object) (SubjectYearName::where('academic_year_id', $set->academic_year_id)->pluck('name', 'subject_id')->all() + $names),
                'versions' => $set->versions->map(fn (RuleSetVersion $v) => $this->summary($v) + ['in_force' => $v->id === $inForce])->values()->all(),
            ];
        })->values()->all());
    }

    /** GET rule-sets/{yearId}/sheets: the year's mark sheets against the version in force, with the ones that hold refused marks. */
    public function sheets(int $yearId): JsonResponse
    {
        AcademicYear::findOrFail($yearId);
        $inForce = $this->resolver->effectiveVersion($yearId);

        return $this->ok('', [
            'outdated' => $inForce === null ? 0 : $this->rollout->sheetsOnOtherVersions($yearId, (int) $inForce->id),
            'to_correct' => $this->rollout->sheetsToCorrect($yearId)->map(fn (MarkSheet $s) => [
                'id' => $s->id, 'branch' => $s->branch?->name, 'level' => $s->level?->name, 'subject' => $s->subject?->nameIn($yearId),
                'period' => AcademicLabels::PERIODS[$s->period_key] ?? $s->period_key, 'status' => SheetReviewPrintBuilder::STATUSES[$s->status] ?? $s->status, 'marks' => (int) $s->marks_count,
            ])->values()->all(),
        ]);
    }

    /** GET rule-versions/{id}/publish-impact: what publishing the draft would do to sheets and results; writes nothing. */
    public function publishImpact(int $id): JsonResponse
    {
        return $this->ok('', $this->versions->publishImpact(RuleSetVersion::findOrFail($id)));
    }

    /** POST rule-versions/{id}/apply: moves sheets opened on older versions to the version in force. */
    public function apply(int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);

        return $this->guarded(fn (): JsonResponse => $this->ok('طُبّق الإصدار الساري على كشوف العام.', $this->versions->applyToSheets($version)));
    }

    public function store(Request $request, int $yearId): JsonResponse
    {
        $year = AcademicYear::findOrFail($yearId);
        $validator = Validator::make($request->all(), [
            'mode' => 'required|in:blank,copy',
            'source_version_id' => 'required_if:mode,copy|nullable|integer|exists:rule_set_versions,id',
            'reason' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $year): JsonResponse {
            $source = $request->input('mode') === 'copy' ? RuleSetVersion::findOrFail((int) $request->input('source_version_id')) : null;
            $version = $this->versions->createVersion($year, (string) $request->input('mode'), $source, $request->input('reason'));

            $warnings = $source === null ? [] : $this->versions->deactivatedSubjectWarnings($version);

            return $this->ok('تم إنشاء إصدار جديد كمسودة.', $this->summary($version) + ['warnings' => $warnings], 201);
        });
    }

    /** The default rules of a year that has none yet, as an editable DRAFT. */
    public function installDefault(int $yearId): JsonResponse
    {
        $year = AcademicYear::findOrFail($yearId);

        return $this->guarded(function () use ($year): JsonResponse {
            if (\App\Services\Academic\ClosedYearGuard::isClosed((int) $year->id)) {
                throw new RuleSetException(\App\Services\Academic\ClosedYearGuard::CODE, \App\Services\Academic\ClosedYearGuard::MESSAGE);
            }
            $done = app(\App\Services\Academic\RulePackSeeder::class)->seedForYear((int) $year->id);

            return $this->ok('تم تنزيل القواعد كمسودة. راجعها وعدّلها ثم انشرها.', $this->summary(RuleSetVersion::findOrFail($done['version_id'])) + ['rules' => $done['rules']], 201);
        });
    }

    public function show(int $id): JsonResponse
    {
        $version = RuleSetVersion::with('ruleSet')->findOrFail($id);
        $content = $this->builder->content($version);

        $levels = [];
        foreach ($content['levels'] as $level) {
            $levels[$level] = [];
        }
        // id + row_version come from the rows, not from the snapshot content (they must never reach the content hash)
        $meta = [];
        foreach (DB::table('subject_rules as r')->join('study_years as y', 'y.id', '=', 'r.study_year_id')
            ->where('r.rule_set_version_id', $version->id)->get(['r.id', 'r.row_version', 'r.subject_id', 'r.enrollment_type', 'y.level_order']) as $row) {
            $meta[$row->level_order . '.' . $row->subject_id . '.' . $row->enrollment_type] = ['id' => (int) $row->id, 'row_version' => (int) $row->row_version];
        }
        foreach ($content['rules'] as $rule) {
            $levels[$rule['level']][] = $rule + ($meta[$rule['level'] . '.' . $rule['subject_id'] . '.' . $rule['enrollment_type']] ?? []);
        }

        return $this->ok('', $this->summary($version) + [
            'academic_year_id' => $version->ruleSet->academic_year_id,
            'policy' => $version->policy,
            'levels' => $levels,
            'validation' => $this->validation($version),
        ]);
    }

    /** PUT rule-versions/{id}/policy: replaces the policy of a DRAFT (row_version guards a concurrent save). */
    public function updatePolicy(Request $request, int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'policy' => 'required|array',
            'row_version' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:500',
        ], ['policy.required' => 'سياسة العام مطلوبة.', 'policy.array' => 'سياسة العام يجب أن تكون كائناً.', 'row_version.required' => 'رقم الإصدار (row_version) مطلوب.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $version): JsonResponse {
            $updated = $this->versions->updatePolicy($version, (array) $request->input('policy'), (int) $request->input('row_version'), $request->input('reason'));

            return $this->ok('تم حفظ سياسة العام.', $this->summary($updated) + ['validation' => $this->validation($updated)]);
        });
    }

    /** PUT rule-versions/{id}/rules: batch of at most 100 rules, all or nothing. */
    public function saveRules(Request $request, int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);
        if (! is_array($request->input('rules'))) {
            return $this->fail('أرسل مصفوفة rules تحتوي قاعدة واحدة على الأقل.', 422, 'BATCH_EMPTY');
        }

        return $this->guarded(function () use ($request, $version): JsonResponse {
            $saved = $this->versions->saveRules($version, $request->input('rules'));
            $levels = DB::table('study_years')->pluck('level_order', 'id');

            return $this->ok('تم حفظ القواعد.', [
                'saved' => count($saved),
                'rules' => array_map(fn ($rule) => [
                    'id' => $rule->id, 'level' => (int) $levels[$rule->study_year_id], 'subject_id' => (int) $rule->subject_id,
                    'enrollment_type' => $rule->enrollment_type, 'row_version' => $rule->row_version,
                ], $saved),
                'validation' => $this->validation($version),
            ]);
        });
    }

    /** GET rule-versions/{id}/import-template: the courses and rules form, filled with the version's current rules. */
    public function importTemplate(Request $request, int $id, RulesFormImporter $form)
    {
        $version = RuleSetVersion::findOrFail($id);
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->fail(self::CENTRAL_ONLY, 403);
        }
        $name = $form->fileName($version);
        $ascii = 'rules-form-' . (trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', substr($name, 0, -5)), '-') ?: $version->id) . '.xlsx';

        return response($form->template($version), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, str_replace('%', '', $ascii)),
        ]);
    }

    /** POST rule-versions/{id}/import (multipart file): adds the year's missing courses and writes the rules into the DRAFT. */
    public function importForm(Request $request, int $id, RulesFormImporter $form): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->fail(self::CENTRAL_ONLY, 403);
        }
        $validator = Validator::make($request->all(), ['file' => 'required|file|extensions:xlsx|mimetypes:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip|max:2048'], [
            'file.required' => 'اختر ملف النموذج.', 'file.file' => 'الملف المرفوع غير صالح.',
            'file.extensions' => 'الملف يجب أن يكون بصيغة xlsx.', 'file.mimetypes' => 'الملف يجب أن يكون بصيغة xlsx.', 'file.max' => 'حجم الملف أكبر من 2 ميغابايت.',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $version, $form): JsonResponse {
            $file = $request->file('file');
            $done = $form->import($version, $file->getRealPath(), $file->getClientOriginalName());

            return $this->ok('تم الاستيراد. راجع القواعد ثم انشرها.', $done + ['validation' => $this->validation($version)]);
        });
    }

    /** DELETE rule-versions/{id}/rules/{ruleId}: a DRAFT only. */
    public function deleteRule(int $id, int $ruleId): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);

        return $this->guarded(function () use ($version, $ruleId): JsonResponse {
            $this->versions->deleteRule($version, $ruleId);

            return $this->ok('تم حذف القاعدة من المسودة.');
        });
    }

    public function validateVersion(int $id): JsonResponse
    {
        return $this->ok('', $this->validation(RuleSetVersion::findOrFail($id)));
    }

    public function publish(int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);

        return $this->guarded(function () use ($version): JsonResponse {
            $published = $this->versions->publish($version);

            return $this->ok('تم نشر الإصدار.', $this->summary($published) + ['warnings' => $this->validation($published)['warnings']]);
        });
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $version = RuleSetVersion::findOrFail($id);
        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:5|max:500'], ['reason.required' => 'يجب إدخال سبب السحب لتوثيقه في سجل التدقيق.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $version): JsonResponse {
            $draft = $this->versions->withdraw($version, (string) $request->input('reason'));

            return $this->ok('تم سحب الإصدار إلى مسودة.', $this->summary($draft));
        });
    }

    /** Printable overview of every level (FR-048). */
    public function print(int $id): View
    {
        $version = RuleSetVersion::with('ruleSet.academicYear')->findOrFail($id);
        $content = $this->builder->content($version);
        $policy = (array) $content['policy'];

        $levels = [];
        foreach ($content['levels'] as $level) {
            $levels[$level] = [];
        }
        foreach ($content['rules'] as $rule) {
            $levels[$rule['level']][] = $rule;
        }

        return view('academic.rule_version_print', [
            'version' => $version,
            'year' => $version->ruleSet->academicYear,
            'p' => [
                'title' => 'قواعد التقويم - العام الدراسي ' . $version->ruleSet->academicYear->name, 'landscape' => false, 'signatories' => [],
                'header' => \App\Services\AdminSettingsService::letterhead(),
                'printed_by' => auth()->user()->name, 'printed_at' => InstituteClock::show(now()),
            ],
            'bands' => \App\Support\AcademicLabels::bands((array) ($policy['grade_bands'] ?? [])),
            'expectedTotals' => \App\Support\AcademicLabels::expectedTotals((array) ($policy['expected_totals'] ?? [])),
            'policySections' => \App\Support\AcademicLabels::policySections($policy),
            'levels' => $levels,
            'validation' => $this->validation($version),
        ]);
    }

    public function compare(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['a' => 'required|integer', 'b' => 'required|integer']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }
        $a = RuleSetVersion::findOrFail((int) $request->input('a'));
        $b = RuleSetVersion::findOrFail((int) $request->input('b'));

        return $this->ok('', ['a' => $this->summary($a), 'b' => $this->summary($b), 'differences' => $this->comparer->compare($a, $b)]);
    }

    /** @return array<string, mixed> */
    private function summary(RuleSetVersion $v): array
    {
        return [
            'id' => $v->id,
            'rule_set_id' => $v->rule_set_id,
            'version_no' => $v->version_no,
            'status' => $v->status,
            'row_version' => $v->row_version,
            'content_hash' => $v->content_hash,
            'change_reason' => $v->change_reason,
            'copied_from_version_id' => $v->copied_from_version_id,
            'published_at' => $v->published_at?->toIso8601String(),
            'frozen_at' => $v->frozen_at?->toIso8601String(),
            'first_used_at' => $v->first_used_at?->toIso8601String(),
        ];
    }

    /** @return array{errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>} */
    private function validation(RuleSetVersion $version): array
    {
        $errors = [];
        $warnings = [];
        foreach ($this->versions->validate($version) as $violation) {
            $row = ['path' => $violation->path, 'code' => $violation->code, 'message' => $violation->messageAr];
            if ($violation->severity === Violation::ERROR) {
                $errors[] = $row;
            } else {
                $warnings[] = $row;
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    private function guarded(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (RuleSetException $e) {
            $status = in_array($e->codeName, self::CONFLICT_CODES, true) ? 409 : 422;

            return $this->fail($e->getMessage(), $status, $e->codeName, $e->errors);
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
