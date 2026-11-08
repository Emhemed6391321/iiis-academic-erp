<?php

namespace App\Services\Reports\Queries;

use App\Exceptions\Reports\ReportException;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\PeriodicBranchReport;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportConfig;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use Illuminate\Support\Carbon;

/**
 * US7: what each branch registered about its own year (actual start date, partial / semester exams held, final-exam entrants,
 * classes per stage). The central office sees every branch in ONE table; a branch sees its own row. A field the branch has not
 * registered reads «غير مسجل»; a branch that has not submitted within `periodic_due_days` of the year start is marked overdue.
 */
class PeriodicReportQuery implements ReportQuery
{
    public const NOT_REGISTERED = 'غير مسجل';

    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $yearId = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $year = AcademicYear::query()->findOrFail($yearId);
        $levels = StudyYear::query()->orderBy('level_order')->get();
        $due = Carbon::parse($year->start_date)->addDays(ReportConfig::periodicDueDays());

        $branches = Branch::query()->orderBy('name')
            ->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->whereKey((int) ($user->branch_id ?? -1)))
            ->when($user->hasGlobalAccessScope() && ($filters['branch_id'] ?? null) !== null, fn ($q) => $q->whereKey((int) $filters['branch_id']))->get();
        $reports = PeriodicBranchReport::withoutGlobalScopes()->where('academic_year_id', $year->id)->get()->keyBy('branch_id');

        $rows = [];
        foreach ($branches as $b) {
            $r = $reports[$b->id] ?? null;
            $classes = (array) ($r?->classes_per_stage ?? []);
            $partial = (array) ($r?->partial_exams ?? []);
            $row = [
                'branch_id' => $b->id, 'branch' => $b->name, 'submitted' => $r?->submitted_at !== null,
                'actual_start_date' => $r?->actual_start_date?->format('Y-m-d') ?? self::NOT_REGISTERED,
                'partial_held' => array_key_exists('partial_held', $partial) ? ($partial['partial_held'] ? 'نعم' : 'لا') : self::NOT_REGISTERED,
                'semester_held' => array_key_exists('semester_held', $partial) ? ($partial['semester_held'] ? 'نعم' : 'لا') : self::NOT_REGISTERED,
                'final_exam_entrants' => $r?->final_exam_entrants ?? self::NOT_REGISTERED,
                'overdue' => $r?->submitted_at === null && now()->greaterThan($due),
            ];
            foreach ($levels as $l) {
                $row['classes_' . $l->id] = $classes[(string) $l->id] ?? $classes[$l->id] ?? self::NOT_REGISTERED;
            }
            $row['status'] = $r?->submitted_at !== null ? 'مسجّل' : ($row['overdue'] ? 'متأخر' : 'لم يُسجَّل بعد');
            $rows[] = $row;
        }

        return new ReportResult('periodic', 'التقرير الدوري للفروع', [
            ['key' => 'branch', 'label' => 'الفرع'], ['key' => 'actual_start_date', 'label' => 'تاريخ بدء الدراسة الفعلي'],
            ['key' => 'partial_held', 'label' => 'امتحانات جزئية'], ['key' => 'semester_held', 'label' => 'امتحانات فصلية'],
            ['key' => 'final_exam_entrants', 'label' => 'المتقدمون للامتحان النهائي'],
            ...$levels->map(fn ($l) => ['key' => 'classes_' . $l->id, 'label' => 'فصول ' . $l->name])->all(),
            ['key' => 'status', 'label' => 'الحالة'],
        ], $rows, ['branches' => count($rows), 'submitted' => count(array_filter($rows, fn ($r) => $r['submitted'])), 'overdue' => count(array_filter($rows, fn ($r) => $r['overdue']))],
            $this->marks->meta($filters, ['due_date' => $due->format('Y-m-d'), 'notes' => ['يُعدّ الفرع متأخراً إن لم يسجل تقريره خلال ' . ReportConfig::periodicDueDays() . ' يوماً من بداية العام الدراسي.']]));
    }
}
