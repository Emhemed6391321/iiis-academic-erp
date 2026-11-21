<?php

namespace App\Services\Reports;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\User;
use App\Services\Academic\PeriodAvailabilityService;
use App\Services\Reports\Sources\MarksSource;
use App\Support\AcademicLabels;
use App\Support\InstituteClock;
use App\Support\Modules\FeatureSwitch;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The overview at the top of the reports screen: counts that fit the user's role, branch, sections and the stage of the year.
 * Every count is ONE grouped query over the user's scope. A widget is present only when the user may open the screen it links to.
 * Counts only: no student names, so no export audit applies. Cached 60 seconds per user and year.
 */
final class OverviewService
{
    private const TTL = 60;

    private const OPEN_APPEAL = ['FILED', 'UNDER_REVIEW', 'ESCALATED'];

    public function __construct(private readonly MarksSource $marks, private readonly PeriodAvailabilityService $availability) {}

    /** @return array<string, mixed> */
    public function build(User $user, ?int $yearId): array
    {
        $year = $yearId !== null
            ? AcademicYear::query()->findOrFail($yearId)
            : (AcademicYear::query()->where('is_current', true)->first() ?? AcademicYear::query()->orderByDesc('start_date')->firstOrFail());
        $key = 'reports_overview:' . $user->id . ':' . $year->id . ':' . md5(json_encode([$user->role_id, $user->branch_id, $user->sectionIds()]));

        return Cache::remember($key, self::TTL, fn () => $this->compute($user, $year));
    }

    /** @return array<string, mixed> */
    private function compute(User $user, AcademicYear $year): array
    {
        $c = (object) ['user' => $user, 'year' => $year, 'hq' => $user->hasGlobalAccessScope(), 'branches' => DB::table('branches')->orderBy('name')->pluck('name', 'id')->all()];
        $c->branchId = $c->hq ? null : (int) $user->branch_id;
        $stage = $this->stage($user, $year);
        $sections = $user->isSectionRestricted();

        $widgets = [$this->marksProgress($c, $stage)];
        if (! $sections) {
            array_push($widgets, $this->waitingBranch($c), $this->waitingCentral($c), $this->unlocks($c), $this->results($c), $this->secondRound($c),
                $this->releases($c), $this->passRates($c), $this->rollover($c), $this->appeals($c), $this->periodic($c));
        }

        return [
            'year' => ['id' => $year->id, 'name' => $year->name],
            'stage' => $stage,
            'scope' => ['kind' => $sections ? 'sections' : ($c->hq ? 'all_branches' : 'branch'), 'branch_id' => $c->branchId],
            'widgets' => array_values(array_filter($widgets)),
        ];
    }

    private function can(object $c, string $permission): bool
    {
        return $c->user->hasPermission($permission);
    }

    /** @return array<string, mixed> */
    private function stage(User $user, AcademicYear $year): array
    {
        $now = InstituteClock::now();
        $hq = $user->hasGlobalAccessScope();
        $open = [];
        $next = null;
        $windows = OperationalWindow::query()->where('academic_year_id', $year->id)->where('is_active', true)->whereNotNull('period_key')->orderBy('start_at')->get();
        foreach ($windows as $w) {
            $until = null;
            if ($hq) {
                $until = ($now->gte($w->start_at) && $now->lte($w->end_at)) ? $w->end_at : null;
            } else {
                $check = $this->availability->check($w->period_key, (int) $user->branch_id, $year->id, null, $now);
                $until = $check['open'] && $check['until'] !== null ? Carbon::parse($check['until'])->setTimezone(config('app.timezone', 'UTC')) : null;
            }
            if ($until !== null) {
                $open[] = ['period_key' => $w->period_key, 'title' => AcademicLabels::period($w->period_key), 'ends_at' => $until->format('Y-m-d H:i'),
                    'days_left' => max(0, (int) ceil($now->floatDiffInDays($until, false)))];
            } elseif ($next === null && $now->lt($w->start_at)) {
                $next = ['period_key' => $w->period_key, 'title' => AcademicLabels::period($w->period_key), 'starts_at' => $w->start_at->format('Y-m-d H:i')];
            }
        }
        // the registration window is not a marks period: it never makes the line say that marks entry is open
        $marks = array_values(array_filter($open, fn (array $o) => $o['period_key'] !== 'REGISTRATION'));
        $nextMarks = $next !== null && $next['period_key'] !== 'REGISTRATION' ? $next : null;
        $label = $marks !== []
            ? 'الرصد مفتوح: ' . implode('، ', array_map(fn (array $o) => $o['title'] . ' حتى ' . Carbon::parse($o['ends_at'])->format('d-m'), $marks))
            : 'لا توجد فترة رصد مفتوحة' . ($nextMarks !== null ? '. التالية: ' . $nextMarks['title'] . ' من ' . Carbon::parse($nextMarks['starts_at'])->format('d-m') : '');

        return array_filter(['year_lifecycle' => $year->lifecycle, 'open_periods' => $open, 'next_period' => $next, 'label' => $label], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed>|null */
    private function marksProgress(object $c, array $stage): ?array
    {
        if (! $this->can($c, 'reports.stats.admin') || FeatureSwitch::isClosed('marks_entry') || $stage['open_periods'] === []) {
            return null;
        }
        $keys = array_column($stage['open_periods'], 'period_key');
        $rows = $this->marks->marks(['academic_year_id' => $c->year->id], $c->user)->whereIn('mark_sheets.period_key', $keys)
            ->selectRaw('mark_sheets.branch_id as branch_id, count(distinct mark_sheets.id) as sheets, sum(case when marks.is_required = 1 then 1 else 0 end) as required, '
                . "sum(case when marks.is_required = 1 and marks.entry_status <> 'EMPTY' then 1 else 0 end) as filled")
            ->groupBy('mark_sheets.branch_id')->get();
        $sheets = (int) $rows->sum('sheets');
        $required = (int) $rows->sum('required');
        $filled = (int) $rows->sum('filled');
        $pct = Rate::pct($filled, $required);
        $w = $this->widget('marks_progress', 'تقدم الرصد', $pct === null ? '-' : $pct . '%', ['الكشوف المفتوحة: ' . $sheets, 'الخانات المرصودة: ' . $filled . ' من ' . $required],
            ['kind' => 'report', 'code' => 'admin.completion'], ['sheets' => $sheets, 'required_cells' => $required, 'filled_cells' => $filled, 'progress_pct' => $pct]);
        if ($c->hq && ! $c->user->isSectionRestricted()) {
            $w['branches'] = $rows->sortBy(fn ($r) => (int) $r->required > 0 ? (int) $r->filled / (int) $r->required : 2)
                ->map(fn ($r) => ['branch_id' => (int) $r->branch_id, 'name' => $c->branches[$r->branch_id] ?? '-',
                    'text' => ((int) $r->required > 0 ? Rate::pct((int) $r->filled, (int) $r->required) . '%' : '-') . ' (' . (int) $r->filled . ' من ' . (int) $r->required . ')'])
                ->values()->all();
        }

        return $w;
    }

    /** One grouped query over mark_sheets that feeds both approval queues. */
    private function sheetQueues(object $c): Collection
    {
        $empty = "not exists (select 1 from marks m where m.mark_sheet_id = mark_sheets.id and m.is_required = 1 and m.roster_state = 'ACTIVE' and m.entry_status = 'EMPTY')";

        return $c->queues ??= $this->marks->sheets(['academic_year_id' => $c->year->id], $c->user)
            ->selectRaw('mark_sheets.branch_id as branch_id, '
                . "sum(case when mark_sheets.status in ('draft','returned') and {$empty} then 1 else 0 end) as complete_open, "
                . "sum(case when mark_sheets.status = 'returned' then 1 else 0 end) as returned, "
                . "sum(case when mark_sheets.status = 'branch_approved' and mark_sheets.requires_central = 1 then 1 else 0 end) as waiting_central")
            ->groupBy('mark_sheets.branch_id')->get();
    }

    private function waitingBranch(object $c): ?array
    {
        if (! $this->can($c, 'marks.approve_branch') || FeatureSwitch::isClosed('marks_entry')) {
            return null;
        }
        $rows = $this->sheetQueues($c);
        $n = (int) $rows->sum('complete_open');
        $w = $this->widget('sheets_waiting_branch', 'كشوف بانتظار اعتماد الفرع', $n, ['أُعيد من المركز: ' . (int) $rows->sum('returned')],
            ['kind' => 'url', 'url' => '/marks/sheets?status=draft'], ['complete' => $n, 'returned' => (int) $rows->sum('returned')]);

        return $this->withBranches($c, $w, $rows, fn ($r) => (int) $r->complete_open . ' كشف');
    }

    private function waitingCentral(object $c): ?array
    {
        if (FeatureSwitch::isClosed('marks_entry') || ! $this->can($c, $c->hq ? 'marks.approve_central' : 'marks.view')) {
            return null;
        }
        $rows = $this->sheetQueues($c);
        $n = (int) $rows->sum('waiting_central');
        $w = $this->widget('sheets_waiting_central', $c->hq ? 'كشوف بانتظار الاعتماد المركزي' : 'بانتظار المركز', $n, [], ['kind' => 'url', 'url' => '/marks/central'], ['count' => $n]);

        return $this->withBranches($c, $w, $rows, fn ($r) => (int) $r->waiting_central . ' كشف');
    }

    private function unlocks(object $c): ?array
    {
        if (! $this->can($c, 'marks.unlock_request|marks.unlock_decide') || FeatureSwitch::isClosed('marks_entry')) {
            return null;
        }
        $rows = DB::table('unlock_requests')->join('mark_sheets', 'mark_sheets.id', '=', 'unlock_requests.mark_sheet_id')
            ->where('mark_sheets.academic_year_id', $c->year->id)->where('unlock_requests.status', 'PENDING')
            ->when(! $c->hq, fn ($q) => $q->where('unlock_requests.branch_id', $c->branchId))
            ->selectRaw('unlock_requests.branch_id as branch_id, count(*) as n')->groupBy('unlock_requests.branch_id')->get();
        $n = (int) $rows->sum('n');
        $w = $this->widget('unlock_requests', 'طلبات فك الاعتماد', $n, ['بانتظار القرار'], ['kind' => 'url', 'url' => '/marks/unlock-requests'], ['pending' => $n]);

        return $this->withBranches($c, $w, $rows, fn ($r) => (int) $r->n . ' طلب');
    }

    private function results(object $c): ?array
    {
        if (! $this->can($c, 'results.view') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        $enrolled = (int) DB::table('student_enrollments')->where('academic_year_id', $c->year->id)->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))->count();
        $states = $this->can($c, 'reports.view_preliminary') ? ['APPROVED', 'PRELIMINARY', 'STALE'] : ['APPROVED', 'STALE'];
        $rows = DB::table('enrollment_results')->where('academic_year_id', $c->year->id)->whereIn('state', $states)->whereIn('round', ['FIRST', 'SECOND'])
            ->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))
            ->selectRaw("round, count(*) as n, sum(case when state = 'STALE' then 1 else 0 end) as stale")->groupBy('round')->get()->keyBy('round');
        if ($rows->isEmpty()) {
            return null;
        }
        $first = (int) ($rows['FIRST']->n ?? 0);
        $second = (int) ($rows['SECOND']->n ?? 0);
        $stale = (int) $rows->sum('stale');
        $lines = ['المسجلون: ' . $enrolled];
        if ($second > 0) {
            $lines[] = 'نتائج الدور الثاني: ' . $second;
        }
        if ($stale > 0) {
            $lines[] = 'نتائج تحتاج إعادة احتساب: ' . $stale;
        }

        return $this->widget('results_status', 'النتائج', $first . ' من ' . $enrolled, $lines, ['kind' => 'url', 'url' => '/results'],
            ['enrolled' => $enrolled, 'first' => $first, 'second' => $second, 'stale' => $stale]);
    }

    private function secondRound(object $c): ?array
    {
        if (! $this->can($c, 'results.compute') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        $rows = DB::table('round_assignments')->where('academic_year_id', $c->year->id)->whereIn('status', ['PROPOSED', 'CONFIRMED'])
            ->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))
            ->selectRaw('status, reason, count(*) as n')->groupBy('status', 'reason')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $proposed = (int) $rows->where('status', 'PROPOSED')->sum('n');
        $confirmed = (int) $rows->where('status', 'CONFIRMED')->sum('n');
        $reasons = ['FAILED' => 'الرسوب', 'EXCUSED_ABSENCE' => 'الغياب بعذر', 'POLICY_SUPPLEMENTARY' => 'الدور التكميلي'];
        $lines = ['مقترح: ' . $proposed . '، مؤكد: ' . $confirmed];
        foreach ($rows->groupBy('reason') as $reason => $g) {
            $lines[] = ($reasons[$reason] ?? $reason) . ': ' . (int) $g->sum('n');
        }

        return $this->widget('second_round', 'الدور الثاني', $proposed + $confirmed, $lines, ['kind' => 'url', 'url' => '/rounds'], ['proposed' => $proposed, 'confirmed' => $confirmed]);
    }

    private function releases(object $c): ?array
    {
        if (! $this->can($c, 'results.view') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        $reopen = Schema::hasColumn('result_releases', 'reopened_at');
        $rows = DB::table('result_releases')->where('academic_year_id', $c->year->id)->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))
            ->get(array_merge(['branch_id', 'round', 'state', 'announced_at'], $reopen ? ['reopened_at'] : []));
        $labels = ['NONE' => 'لم يبدأ', 'BRANCH_READY' => 'جاهز من الفرع', 'CENTRAL_APPROVED' => 'معتمد مركزياً', 'ANNOUNCED' => 'أُعلنت'];
        if (! $c->hq) {
            $lines = $rows->map(fn ($r) => (['FIRST' => 'الدور الأول', 'SECOND' => 'الدور الثاني', 'SPECIAL' => 'الامتحان الخاص', 'SUPPLEMENTARY' => 'الدور التكميلي'][$r->round] ?? $r->round) . ': ' . ($reopen && $r->reopened_at !== null ? 'أُعيد فتحه' : ($labels[$r->state] ?? $r->state))
                . ($r->announced_at !== null ? ' (' . Carbon::parse($r->announced_at)->format('d-m') . ')' : ''))->values()->all();
            $first = $rows->firstWhere('round', 'FIRST');

            return $this->widget('release_state', 'إعلان النتائج', $labels[$first->state ?? 'NONE'], $lines, ['kind' => 'url', 'url' => '/releases'],
                ['rounds' => $rows->map(fn ($r) => ['round' => $r->round, 'state' => $r->state])->values()->all()]);
        }
        $first = $rows->where('round', 'FIRST')->keyBy('branch_id');
        $counts = [];
        $pending = [];
        foreach ($c->branches as $id => $name) {
            $state = $first[$id]->state ?? 'NONE';
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            if ($state !== 'ANNOUNCED') {
                $pending[] = ['branch_id' => (int) $id, 'name' => $name, 'text' => $labels[$state] ?? $state];
            }
        }
        $lines = [];
        foreach ($labels as $state => $label) {
            if (($counts[$state] ?? 0) > 0) {
                $lines[] = $label . ': ' . $counts[$state] . ' فرع';
            }
        }
        $w = $this->widget('release_state', 'إعلان النتائج', ($counts['ANNOUNCED'] ?? 0) . ' من ' . count($c->branches), $lines, ['kind' => 'url', 'url' => '/releases/central-board'], ['by_state' => $counts]);
        $w['branches'] = $pending;

        return $w;
    }

    private function passRates(object $c): ?array
    {
        if (! $this->can($c, 'reports.stats.grades|reports.stats.subjects|reports.stats.comparison') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        // Official numbers only: preliminary rows never feed this card.
        $rows = DB::table('result_aggregates')->where('academic_year_id', $c->year->id)->where('round', 'FIRST')->where('approval_state', 'APPROVED')->where('students_count', '>', 0)
            ->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))
            ->selectRaw('branch_id, ' . Rate::outcomeSql() . ", sum(case when outcome = 'SECOND_ROUND' then students_count else 0 end) as second")->groupBy('branch_id')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $passed = (int) $rows->sum('passed');
        $failed = (int) $rows->sum('failed');
        $second = (int) $rows->sum('second');
        $rate = Rate::passRate($passed, $failed);
        $code = $c->hq && $this->can($c, 'reports.stats.comparison') ? 'comparison.branches'
            : ($this->can($c, 'reports.stats.grades') ? 'grade-bands' : ($this->can($c, 'reports.stats.subjects') ? 'subjects' : 'comparison.branches'));
        $w = $this->widget('pass_rates', 'نسب النجاح', $rate === null ? '-' : $rate . '%', ['ناجحون: ' . $passed . '، دور ثان: ' . $second . '، راسبون: ' . $failed], ['kind' => 'report', 'code' => $code],
            ['passed' => $passed, 'second_round' => $second, 'failed' => $failed, 'pass_rate' => $rate]);
        if ($c->hq) {
            $ranked = $rows->map(fn ($r) => ['branch_id' => (int) $r->branch_id, 'name' => $c->branches[$r->branch_id] ?? '-', 'rate' => Rate::passRate((int) $r->passed, (int) $r->failed)])
                ->filter(fn ($r) => $r['rate'] !== null)->sortByDesc('rate')->values();
            $pick = $ranked->count() > 6 ? $ranked->take(3)->merge($ranked->slice(-3)) : $ranked;
            $w['branches'] = $pick->map(fn ($r) => ['branch_id' => $r['branch_id'], 'name' => $r['name'], 'text' => $r['rate'] . '%'])->values()->all();
        }

        return $w;
    }

    private function rollover(object $c): ?array
    {
        if (! $this->can($c, $c->hq ? 'rollover.plan' : 'results.view') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        $rows = DB::table('rollover_runs')->where('from_year_id', $c->year->id)->whereNotIn('status', ['CANCELLED', 'REVERTED'])
            ->when(! $c->hq, fn ($q) => $q->where('branch_id', $c->branchId))->get(['branch_id', 'status']);
        $group = fn (string $s) => match ($s) { 'RUNNING', 'PAUSED' => 'running', 'COMPLETED' => 'completed', 'COMPLETED_WITH_ERRORS' => 'errors', default => 'not_started' };
        $labels = ['not_started' => 'لم يبدأ', 'running' => 'جارٍ', 'completed' => 'اكتمل', 'errors' => 'اكتمل مع أخطاء'];
        if (! $c->hq) {
            $state = $rows->isEmpty() ? 'not_started' : $group($rows->first()->status);

            return $this->widget('rollover', 'الترحيل', $labels[$state], [], ['kind' => 'url', 'url' => '/rollover'], ['state' => $state]);
        }
        $byBranch = [];
        foreach ($rows as $r) {
            $byBranch[$r->branch_id] = $group($r->status);
        }
        $counts = array_fill_keys(array_keys($labels), 0);
        foreach ($c->branches as $id => $name) {
            $counts[$byBranch[$id] ?? 'not_started']++;
        }
        $w = $this->widget('rollover', 'الترحيل', $counts['completed'] . ' من ' . count($c->branches),
            collect($labels)->map(fn ($l, $k) => $l . ': ' . $counts[$k] . ' فرع')->values()->all(), ['kind' => 'url', 'url' => '/rollover'], $counts);
        $w['branches'] = collect($c->branches)->map(fn ($name, $id) => ['branch_id' => (int) $id, 'name' => $name, 'text' => $labels[$byBranch[$id] ?? 'not_started']])->values()->all();

        return $w;
    }

    private function appeals(object $c): ?array
    {
        if (! $this->can($c, 'appeals.file|appeals.review|appeals.decide') || FeatureSwitch::isClosed('results_rollover')) {
            return null;
        }
        $row = DB::table('appeals')->join('result_releases', 'result_releases.id', '=', 'appeals.release_id')->where('result_releases.academic_year_id', $c->year->id)
            ->whereIn('appeals.status', self::OPEN_APPEAL)->when(! $c->hq, fn ($q) => $q->where('appeals.branch_id', $c->branchId))
            ->selectRaw('count(*) as n, min(appeals.deadline_at) as nearest')->first();
        if ((int) $row->n === 0) {
            return null;
        }

        return $this->widget('appeals', 'التظلمات', (int) $row->n, $row->nearest !== null ? ['أقرب موعد: ' . Carbon::parse($row->nearest)->format('d-m')] : [],
            ['kind' => 'url', 'url' => '/appeals'], ['open' => (int) $row->n, 'nearest_deadline' => $row->nearest]);
    }

    private function periodic(object $c): ?array
    {
        if ($c->hq || ! $this->can($c, 'reports.stats.periodic.submit')) {
            return null;
        }
        $submitted = DB::table('periodic_branch_reports')->where('academic_year_id', $c->year->id)->where('branch_id', $c->branchId)->whereNotNull('submitted_at')->exists();
        $due = Carbon::parse($c->year->start_date)->addDays(ReportConfig::periodicDueDays());

        return $this->widget('periodic_report', 'التقرير الدوري', $submitted ? 'مسجّل' : 'لم يُسجَّل', ['الموعد: ' . $due->format('d-m')], ['kind' => 'report', 'code' => 'periodic'],
            ['submitted' => $submitted, 'due_date' => $due->format('Y-m-d')]);
    }

    /** HQ gets a per-branch breakdown from the same grouped rows. */
    private function withBranches(object $c, array $w, Collection $rows, callable $text): array
    {
        if ($c->hq) {
            $w['branches'] = $rows->map(fn ($r) => ['branch_id' => (int) $r->branch_id, 'name' => $c->branches[$r->branch_id] ?? '-', 'text' => $text($r)])->values()->all();
        }

        return $w;
    }

    /** @return array<string, mixed> */
    private function widget(string $key, string $title, int|string $value, array $lines, array $link, array $data = []): array
    {
        return ['key' => $key, 'title' => $title, 'value' => $value, 'lines' => $lines, 'link' => $link, 'data' => $data];
    }
}
