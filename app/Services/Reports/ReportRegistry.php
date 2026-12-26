<?php

namespace App\Services\Reports;

use App\Exceptions\Reports\ReportException;
use App\Models\User;
use App\Services\Reports\Queries\AbsenceReport;
use App\Services\Reports\Queries\BranchMarksReport;
use App\Services\Reports\Queries\CompletionReport;
use App\Services\Reports\Queries\ComparisonReport;
use App\Services\Reports\Queries\DropoutRiskReport;
use App\Services\Reports\Queries\EnrollmentListReport;
use App\Services\Reports\Queries\GeneralResultReport;
use App\Services\Reports\Queries\GenderReport;
use App\Services\Reports\Queries\GradeBandReport;
use App\Services\Reports\Queries\OutlierReport;
use App\Services\Reports\Queries\PassFailListReport;
use App\Services\Reports\Queries\PeriodicReportQuery;
use App\Services\Reports\Queries\PostPromotionReconciliation;
use App\Services\Reports\Queries\ExhaustedYearsReport;
use App\Services\Reports\Queries\StrugglingReport;
use App\Services\Reports\Queries\StudentCountReport;
use App\Services\Reports\Queries\SubjectReport;
use App\Services\Reports\Queries\TopStudentsReport;
use App\Services\Reports\Queries\ZeroMarksReport;
use Illuminate\Support\Facades\Cache;

/**
 * The catalog of report definitions (contracts/catalog.md): code, the permission that opens it, whether it is central only,
 * whether a named list / a central-approval gate applies, and the executable query. There are no early-warning
 * notices (FR-016); admin.dropout-risk is the dropout prediction of contract item 2, asked for by the owner on 2026-12-26. Aggregate reports are cached under a key that carries the slices' generation (R6): any rebuild
 * invalidates them with no manual delete; named lists are never cached (freshness and safety).
 */
final class ReportRegistry
{
    /** Holding any one of these opens the reports screen (the server still decides each report). */
    public const VIEW_PERMISSIONS = 'reports.stats.comparison|reports.stats.gender|reports.stats.subjects|reports.stats.grades|reports.stats.top_students|reports.stats.lists|reports.stats.admin|reports.stats.periodic';

    /** @var array<string, array<string, mixed>> */
    private const DEFINITIONS = [
        'comparison.branches' => ['title' => 'مقارنة النجاح والرسوب بين الفروع', 'permission' => 'reports.stats.comparison', 'central_only' => true, 'class' => ComparisonReport::class, 'variant' => 'branches', 'cache' => true],
        'comparison.years' => ['title' => 'مقارنة النجاح والرسوب بين الأعوام', 'permission' => 'reports.stats.comparison', 'central_only' => true, 'class' => ComparisonReport::class, 'variant' => 'years', 'cache' => true],
        'comparison.subjects' => ['title' => 'مقارنة النجاح بين المقررات', 'permission' => 'reports.stats.comparison', 'central_only' => true, 'class' => SubjectReport::class, 'variant' => 'comparison', 'cache' => true],
        'gender' => ['title' => 'نسب النجاح حسب الجنس', 'permission' => 'reports.stats.gender', 'central_only' => false, 'class' => GenderReport::class, 'cache' => true],
        'subjects' => ['title' => 'نسب النجاح في المقررات', 'permission' => 'reports.stats.subjects', 'central_only' => false, 'class' => SubjectReport::class, 'variant' => 'subjects', 'cache' => true],
        'lists.passed' => ['title' => 'قائمة الناجحين', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => PassFailListReport::class, 'variant' => 'passed', 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'lists.failed' => ['title' => 'قائمة الراسبين', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => PassFailListReport::class, 'variant' => 'failed', 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'lists.general-result' => ['title' => 'الكشف العام للنتيجة', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => GeneralResultReport::class, 'gate' => 'GENERAL_SHEET', 'named_list' => false, 'per_student' => true],
        'lists.branch-marks' => ['title' => 'كشف درجات الفرع', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => BranchMarksReport::class, 'named_list' => true],
        'lists.suspended' => ['title' => 'الطلبة الموقوفون', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => EnrollmentListReport::class, 'variant' => 'suspended', 'named_list' => true],
        'lists.exceptional-year' => ['title' => 'طلبة السنة الاستثنائية', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => EnrollmentListReport::class, 'variant' => 'exceptional', 'named_list' => true],
        'lists.failed-subjects' => ['title' => 'كشف الرسوب في المقررات', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => StrugglingReport::class, 'variant' => 'subjects', 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'lists.exhausted-years' => ['title' => 'الطلبة المستنفذون للسنوات الدراسية', 'permission' => 'reports.stats.lists', 'central_only' => false, 'class' => ExhaustedYearsReport::class, 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'grade-bands' => ['title' => 'توزيع التقديرات', 'permission' => 'reports.stats.grades', 'central_only' => false, 'class' => GradeBandReport::class],
        'top-students' => ['title' => 'قائمة الأوائل', 'permission' => 'reports.stats.top_students', 'central_only' => false, 'class' => TopStudentsReport::class, 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'admin.absence' => ['title' => 'تقرير الغياب', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => AbsenceReport::class, 'named_list' => 'with_names'],
        'admin.zeros' => ['title' => 'تقرير الدرجات الصفرية', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => ZeroMarksReport::class, 'named_list' => true],
        'admin.completion' => ['title' => 'اكتمال رصد الدرجات', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => CompletionReport::class],
        'admin.outliers' => ['title' => 'الدرجات الشاذة', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => OutlierReport::class, 'named_list' => true],
        'admin.student-counts' => ['title' => 'أعداد الطلبة', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => StudentCountReport::class],
        'admin.struggling' => ['title' => 'الطلبة المتعثرون', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => StrugglingReport::class, 'gate' => 'PASS_FAIL_LISTS', 'named_list' => true],
        'admin.dropout-risk' => ['title' => 'الطلبة المعرضون للتسرب', 'permission' => 'reports.stats.admin', 'central_only' => false, 'class' => DropoutRiskReport::class, 'named_list' => true],
        'reconciliation.post-promotion' => ['title' => 'مطابقة ما بعد الترحيل', 'permission' => 'reports.stats.admin', 'central_only' => true, 'class' => PostPromotionReconciliation::class],
        'periodic' => ['title' => 'التقرير الدوري للفروع', 'permission' => 'reports.stats.periodic', 'central_only' => false, 'class' => PeriodicReportQuery::class],
    ];

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return self::DEFINITIONS;
    }

    /** @return array<string, mixed> */
    public function find(string $code): array
    {
        return self::DEFINITIONS[$code] ?? abort(404, 'التقرير غير موجود.');
    }

    /** @return list<array<string, mixed>> the reports this user may run (SC-007) */
    public function catalogFor(User $user): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $code => $d) {
            if (! $user->hasPermission($d['permission']) || ($d['central_only'] && ! $user->hasGlobalAccessScope())) {
                continue;
            }
            if ($user->isSectionRestricted() && ! SectionReportScope::isPerStudent($d)) {
                continue; // whole-branch reports are not offered to a section-restricted user
            }
            $out[] = [
                'code' => $code, 'title' => $d['title'], 'permission' => $d['permission'], 'scope' => $d['central_only'] ? 'central' : 'branch',
                'named_list' => ($d['named_list'] ?? false) === true, 'named_drilldown' => ($d['named_list'] ?? false) === 'with_names', 'requires_central_approval' => ($d['gate'] ?? null) === 'PASS_FAIL_LISTS',
                'formats' => ReportFormats::available($user),
            ];
        }

        return $out;
    }

    /** True when this run lists students by name: its export / print must be audited first (FR-022). */
    public function isNamedList(string $code, array $filters): bool
    {
        $named = $this->find($code)['named_list'] ?? false;

        return $named === true || ($named === 'with_names' && (bool) ($filters['with_names'] ?? false));
    }

    public function run(string $code, array $filters, User $user): ReportResult
    {
        $d = $this->find($code);
        abort_unless($user->hasPermission($d['permission']), 403, 'لا تملك صلاحية هذا التقرير.');
        SectionReportScope::assertAllowed($d, $filters, $user);
        $query = app()->make($d['class'], isset($d['variant']) ? ['variant' => $d['variant']] : []);

        if (! ($d['cache'] ?? false)) {
            $result = $query->run($filters, $user);
            if (! $user->isSectionRestricted()) {
                return $result;
            }
            $meta = $result->meta;
            $meta['notes'] = array_values(array_merge((array) ($meta['notes'] ?? []), [SectionReportScope::NOTE]));

            return new ReportResult($result->report, $result->title, $result->columns, $result->rows, $result->totals, $meta, $result->pagination);
        }

        $source = app(AggregateSource::class);
        try {
            $years = $source->years($filters, false);
        } catch (ReportException) {
            $years = [];
        }
        $scope = $user->hasGlobalAccessScope() ? 'central' : 'branch:' . (int) $user->branch_id;
        $key = 'rep:' . $code . ':' . md5(json_encode([$filters, $scope])) . ':' . $source->generation($years);

        return ReportResult::fromArray(Cache::remember($key, (int) config('reports.cache_ttl', 600), fn () => $query->run($filters, $user)->toArray()));
    }
}
