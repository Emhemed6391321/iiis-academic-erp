<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\OperationalWindow;
use App\Models\Student;
use App\Models\StudyYear;
use App\Services\Alerts\DeadlineAlertService;
use App\Services\Marks\SheetReviewPrintBuilder;
use App\Support\InstituteClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MetricsCacheService
{
    const CACHE_TTL_SECONDS = 300; // 5 minutes TTL for ultra-fast response with immediate invalidation on mutations
    const HQ_SUMMARY_KEY_PREFIX = 'iiis_metrics_hq_summary_';
    const BRANCH_METRICS_KEY_PREFIX = 'iiis_metrics_branch_';

    /**
     * Get or calculate cached HQ / Branch executive dashboard summary.
     */
    public function getHQSummary(?int $branchId = null, bool $forceRefresh = false): array
    {
        $currentYear = AcademicYear::where('is_current', true)->first();
        $cacheSuffix = ($currentYear?->id ?? 'default') . ($branchId ? "_branch_{$branchId}" : '_hq');
        $cacheKey = self::HQ_SUMMARY_KEY_PREFIX . $cacheSuffix;

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($currentYear, $branchId) {
            $studentQuery = Student::query();
            $contractQuery = \App\Models\BranchContract::query();
            $branchRequestQuery = \App\Models\BranchRequest::query();

            if ($branchId) {
                $studentQuery->where('branch_id', $branchId);
                $contractQuery->where('branch_id', $branchId);
                $branchRequestQuery->where('branch_id', $branchId);
            } else {
                $studentQuery->whereNotIn('branch_id', self::trialBranchIds());
            }

            $studentCounts = (clone $studentQuery)->toBase()->selectRaw("
                SUM(CASE WHEN academic_status NOT IN ('NEW_DRAFT', 'PENDING_HQ', 'REJECTED_REVISION') THEN 1 ELSE 0 END) as total,
                SUM(CASE WHEN academic_status = 'ENROLLED_ACTIVE' THEN 1 ELSE 0 END) as enrolled,
                SUM(CASE WHEN academic_status = 'PENDING_HQ' THEN 1 ELSE 0 END) as pending
            ")->first();

            $totalStudents        = (int) ($studentCounts->total ?? 0);
            $enrolledStudents     = (int) ($studentCounts->enrolled ?? 0);
            $pendingStudents      = (int) ($studentCounts->pending ?? 0);

            $studentsByYear = (clone $studentQuery)->toBase()->join('study_years as y', 'y.id', '=', 'students.current_study_year_id')
                ->where('academic_status', 'ENROLLED_ACTIVE')->groupBy('y.id', 'y.name', 'y.level_order')->orderBy('y.level_order')
                ->selectRaw("y.name, count(*) as n, sum(case when gender = 'FEMALE' then 1 else 0 end) as female")->get()
                ->map(fn ($r) => ['name' => $r->name, 'n' => (int) $r->n, 'female' => (int) $r->female, 'male' => $r->n - $r->female])->all();

            // the same test as «نواقص البيانات»: an empty column of an enrolled student
            $missing = (array) (clone $studentQuery)->toBase()->where('academic_status', 'ENROLLED_ACTIVE')->selectRaw(collect(self::MISSING_FIELDS)
                ->map(fn ($label, $column) => "sum(case when trim(coalesce({$column}, '')) = '' then 1 else 0 end) as {$column}")->implode(', '))->first();
            $missingFields = collect(self::MISSING_FIELDS)->map(fn ($label, $column) => ['label' => $label, 'n' => (int) $missing[$column]])->sortByDesc('n')->values()->all();

            $expiringContracts = (clone $contractQuery)->where('status', 'ACTIVE')
                ->whereBetween('end_date', [Carbon::today()->toDateString(), Carbon::today()->addDays(30)->toDateString()])->count();
            $pendingRequests     = (clone $branchRequestQuery)->whereIn('status', ['pending', 'under_review'])->count();

            // Branches statistics (Active operational branches only)
            $branchesQuery = Branch::where('is_active', true)->where('branch_status', 'ACTIVE');
            if ($branchId) {
                $branchesQuery->where('id', $branchId);
            }
            $branches = $branchesQuery
                ->withCount([
                    'students as total_students_count' => fn($q) => $q->registered(),
                    'students as pending_students_count' => fn($q) => $q->where('academic_status', 'PENDING_HQ'),
                    'students as active_students_count'  => fn($q) => $q->where('academic_status', 'ENROLLED_ACTIVE'),
                ])
                ->get();

            // لوحة الفرع لا تعرض عدد الفروع الموقوفة في باقي المنظومة
            $suspendedBranchesQuery = Branch::where('branch_status', 'SUSPENDED');
            if ($branchId) {
                $suspendedBranchesQuery->where('id', $branchId);
            }
            $suspendedBranchesCount = $suspendedBranchesQuery->count();

            // Active operational windows
            $activeWindows = OperationalWindow::where('academic_year_id', $currentYear?->id)
                ->where('is_active', true)
                ->orderBy('end_at')
                ->get();
            $alerts = app(DeadlineAlertService::class);
            $windows = $activeWindows->map(function ($w) use ($alerts) {
                    $now = \App\Support\InstituteClock::now();
                    $isOpen = $now->between($w->start_at, $w->end_at);
                    $diff = $now->diff($w->end_at);
                    return [
                        'id'                => $w->id,
                        'title'             => $alerts->displayName($w),
                        'window_type'       => $w->window_type,
                        'is_open'           => $isOpen,
                        'start_at'          => $w->start_at->toIso8601String(),
                        'end_at'            => $w->end_at->toIso8601String(),
                        'remaining_days'    => $isOpen ? $diff->days : 0,
                        'remaining_hours'   => $isOpen ? $diff->h : 0,
                        'remaining_minutes' => $isOpen ? $diff->i : 0,
                        'ends_in'           => $isOpen ? $alerts->daysText((int) ceil($now->diffInSeconds($w->end_at) / 86400)) : null,
                    ];
                });

            return [
                'cached_at' => Carbon::now()->toIso8601String(),
                'kpis' => [
                    'total_students'         => $totalStudents,
                    'enrolled_students'      => $enrolledStudents,
                    'pending_students'       => $pendingStudents,
                    'students_by_year'       => $studentsByYear,
                    'missing_fields'         => $missingFields,
                    'branches'               => $branches->reject(fn ($b) => ! $branchId && self::isTrial($b->name))->count(),
                    'expiring_contracts'     => $expiringContracts,
                    'pending_requests'       => $pendingRequests,
                    'suspended_branches'     => $suspendedBranchesCount,
                ],
                'marks'                 => $this->marksProgress($currentYear?->id, $branchId, $activeWindows),
                'branches'              => $branches,
                'operational_windows'   => $windows,
                'current_academic_year' => $currentYear,
            ];
        });
    }

    private const MISSING_FIELDS = ['profile_photo_path' => 'الصورة الشخصية', 'address' => 'عنوان السكن', 'guardian_phone' => 'هاتف ولي الأمر', 'phone' => 'هاتف الطالب', 'national_id' => 'الرقم الوطني'];

    private const ACTIVITY_DAYS = 14;

    /**
     * How far the mark sheets of the periods that have begun are, per branch (per study year for a branch account), the least finished
     * first. Approved means what the results may use: the branch approval, or the central one where the rules ask for it.
     *
     * @return array<string, mixed>
     */
    private function marksProgress(?int $yearId, ?int $branchId, Collection $windows): array
    {
        $begun = $windows->filter(fn ($w) => $w->start_at !== null && $w->start_at->lte(InstituteClock::now()))->map(fn ($w) => self::periodKey($w))->all();
        $periods = collect(SheetReviewPrintBuilder::PERIODS)->only($begun)->keys();
        // the study years these periods belong to: a year whose periods have not begun is not behind
        $levels = $periods->flatMap(fn ($key) => OperationalWindow::LEVEL_SCOPE_LEVELS[OperationalWindow::DEFAULT_LEVEL_SCOPE[$key]])->unique();
        $sheets = DB::table('mark_sheets')->where('academic_year_id', $yearId)->where('source', MarkSheet::SOURCE_ENTRY)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNotIn('branch_id', self::trialBranchIds()));

        $by = $branchId ? 'study_level_id' : 'branch_id';
        $counts = (clone $sheets)->whereIn('period_key', $periods)->groupBy($by)->selectRaw("{$by} as id, count(*) as total,
            sum(case when status = 'central_approved' or (status = 'branch_approved' and requires_central = 0) then 1 else 0 end) as approved,
            sum(case when status = 'branch_approved' and requires_central = 1 then 1 else 0 end) as central,
            sum(case when status = 'returned' then 1 else 0 end) as returned")->get()->keyBy('id');
        // the cells of these sheets, counted as BulkSheetService::progressFor() counts them
        $sheetColumn = $branchId ? 's.study_level_id' : 's.branch_id';
        $cells = Mark::withoutGlobalScopes()->importVisible()->toBase()->join('mark_sheets as s', 's.id', '=', 'marks.mark_sheet_id')
            ->whereIn('s.id', (clone $sheets)->whereIn('period_key', $periods)->select('id'))
            ->where('marks.roster_state', Mark::ROSTER_ACTIVE)->where('marks.is_required', true)->groupBy($sheetColumn)
            ->selectRaw("{$sheetColumn} as id, count(*) as required, sum(case when marks.entry_status != 'EMPTY' then 1 else 0 end) as filled")->get()->keyBy('id');

        // rows are stamped in UTC and shown by the institute's day, so they are read by the hour and shifted here
        $from = Carbon::now(InstituteClock::timezone())->startOfDay()->subDays(self::ACTIVITY_DAYS - 1);
        $perDay = Mark::withoutGlobalScopes()->importVisible()->toBase()->whereIn('marks.mark_sheet_id', (clone $sheets)->select('id'))
            ->where('marks.entry_status', '!=', Mark::EMPTY)->where('marks.updated_at', '>=', $from->copy()->utc()->toDateTimeString())
            ->selectRaw('substr(marks.updated_at, 1, 13) as h, count(*) as n')->groupBy('h')->pluck('n', 'h')
            ->groupBy(fn ($n, $hour) => Carbon::parse($hour . ':00', 'UTC')->setTimezone(InstituteClock::timezone())->toDateString(), true)->map->sum();

        $studentColumn = $branchId ? 'current_study_year_id' : 'branch_id';
        $students = DB::table('students')->where('academic_status', 'ENROLLED_ACTIVE')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy($studentColumn)->selectRaw("{$studentColumn} as place, count(*) as n")->pluck('n', 'place');
        $names = $branchId
            ? StudyYear::query()->whereIn('level_order', $levels)->orderBy('level_order')->pluck('name', 'id')
            : Branch::where('is_active', true)->where('branch_status', 'ACTIVE')->whereNotIn('id', self::trialBranchIds())->orderBy('name')->pluck('name', 'id');

        return [
            'periods' => $periods->map(fn ($key) => SheetReviewPrintBuilder::PERIODS[$key])->all(),
            'by' => $branchId ? 'level' : 'branch',
            'rows' => $names->map(fn ($name, $id) => [
                'id' => $id,
                'name' => $name,
                'students' => (int) ($students[$id] ?? 0),
                'required' => (int) ($cells[$id]->required ?? 0),
                'filled' => (int) ($cells[$id]->filled ?? 0),
                'total' => (int) ($counts[$id]->total ?? 0),
                'approved' => (int) ($counts[$id]->approved ?? 0),
                'central' => (int) ($counts[$id]->central ?? 0),
                'returned' => (int) ($counts[$id]->returned ?? 0),
            ])
                ->sortBy(fn ($r) => $r['required'] ? $r['filled'] / $r['required'] : -1)->values()->all(),
            'daily' => collect(range(0, self::ACTIVITY_DAYS - 1))->map(fn ($i) => $from->copy()->addDays($i)->toDateString())
                ->map(fn ($d) => ['d' => $d, 'n' => (int) ($perDay[$d] ?? 0)])->all(),
            // whatever the period: these wait for someone now
            'waiting_central' => (clone $sheets)->where('requires_central', true)->where('status', MarkSheet::STATUS_BRANCH_APPROVED)->count(),
            'returned' => (clone $sheets)->where('status', MarkSheet::STATUS_RETURNED)->count(),
        ];
    }

    private static function periodKey(OperationalWindow $w): string
    {
        return (string) ($w->period_key ?: (OperationalWindow::LEGACY_PERIOD_ALIASES[$w->window_type] ?? $w->window_type));
    }

    /** shortcut: a trial branch is known by its name («تجريبي...»), add a flag to the branch when another kind of branch must be left out. */
    private static function isTrial(?string $name): bool
    {
        return str_starts_with(trim((string) $name), 'تجريبي');
    }

    private static function trialBranchIds(): array
    {
        return Branch::query()->withoutGlobalScopes()->pluck('name', 'id')->filter(fn ($name) => self::isTrial($name))->keys()->all();
    }

    /**
     * Invalidate cached metrics on state-changing events.
     */
    public function invalidateHQSummary(): void
    {
        $currentYear = AcademicYear::where('is_current', true)->first();
        $yearId = $currentYear?->id ?? 'default';
        Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . $yearId . '_hq');
        Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . $yearId);
        Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . 'default_hq');
        Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . 'default');

        $branches = Branch::pluck('id');
        foreach ($branches as $bId) {
            Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . $yearId . "_branch_{$bId}");
            Cache::forget(self::HQ_SUMMARY_KEY_PREFIX . "default_branch_{$bId}");
        }
    }

    public function invalidateBranchMetrics(int $branchId): void
    {
        Cache::forget(self::BRANCH_METRICS_KEY_PREFIX . $branchId);
        $this->invalidateHQSummary();
    }

    public function invalidateAll(): void
    {
        $this->invalidateHQSummary();
        $branches = Branch::pluck('id');
        foreach ($branches as $branchId) {
            Cache::forget(self::BRANCH_METRICS_KEY_PREFIX . $branchId);
        }
    }
}
