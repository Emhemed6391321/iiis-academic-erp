<?php

namespace App\Services\Reports\Queries;

use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\AbsenceCalculationEngineService;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;

/**
 * Students at risk of leaving (contract item 2). Fixed, visible rules, not a trained model: there is no earlier year to learn from.
 * Points: daily absence without excuse (1 to 3, the thresholds of the absence notices), subjects missed without excuse (1, or 3 from
 * three subjects), subjects under half of the marks entered so far (1, or 2 from three), repeating the level (2). Two points list the
 * student, three are a high risk. Every row says why, and the notes say how many students have no data at all.
 */
class DropoutRiskReport implements ReportQuery
{
    private const LISTED = 2;

    private const HIGH = 3;

    /** A number of subjects from which absence or weakness is no longer an accident. */
    private const MANY = 3;

    /** No longer studying in the year: nothing left to prevent. */
    private const LEFT = ['SUSPENDED', 'DISCONTINUED', 'TRANSFERRED', 'GRADUATED'];

    private const DAILY = ['FIRST_WARNING' => 1, 'SECOND_WARNING' => 2, 'FINAL_WARNING' => 3, 'EXPULSION_NOTICE' => 3];

    public function __construct(private readonly MarksSource $marks, private readonly AbsenceCalculationEngineService $absence) {}

    public function run(array $filters, User $user): ReportResult
    {
        $branch = $this->marks->requireBranch($filters, $user);
        // one row per student and subject: missed without excuse, and the marks entered so far against their maximum
        $bySubject = $this->marks->marks($filters, $user)->where('marks.entry_status', '!=', 'EMPTY')
            ->groupBy('marks.enrollment_id', 'mark_sheets.subject_id')->selectRaw("marks.enrollment_id, max(case when marks.entry_status = 'ABSENT_UNEXCUSED' then 1 else 0 end) as missed, "
                . "sum(case when marks.entry_status = 'VALUE' and marks.max_value > 0 then marks.raw_value end) as got, sum(case when marks.entry_status = 'VALUE' and marks.max_value > 0 then marks.max_value end) as out_of")
            ->get()->groupBy('enrollment_id');

        $year = (int) $filters['academic_year_id'];
        $sections = $user->sectionIds();
        $enrollments = StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $year)->where('branch_id', $branch)->whereNull('voided_at')->whereNotIn('annual_status', self::LEFT)
            ->when($filters['study_level_id'] ?? null, fn ($q, $level) => $q->where('study_year_id', $level))
            ->when($filters['enrollment_type'] ?? null, fn ($q, $type) => $q->where('enrollment_type', $type))
            ->when($sections !== [], fn ($q) => $q->whereIn('department_id', $sections))
            ->orderBy('study_year_id')->orderBy('id')->get();
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $daily = $this->absence->evaluateStudents($students, $year);
        $attended = StudentAttendance::query()->whereIn('student_id', $students->keys())->where('academic_year_id', $year)->where('status', '!=', 'NOT_SET')->distinct()->pluck('student_id')->flip();
        $before = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('previous_enrollment_id')->filter())->whereNull('voided_at')->pluck('study_year_id', 'id');

        $found = [];
        $blank = 0;
        foreach ($enrollments as $e) {
            $subjects = $bySubject->get($e->id, collect());
            $missed = $subjects->where('missed', 1)->count();
            $weak = $subjects->filter(fn ($s) => $s->out_of > 0 && $s->got * 2 < $s->out_of)->count();
            $day = $daily[$e->student_id] ?? null;
            $dailyPoints = self::DAILY[$day['warning_level'] ?? ''] ?? 0;
            $repeats = $e->previous_enrollment_id !== null && (int) ($before[$e->previous_enrollment_id] ?? 0) === (int) $e->study_year_id;
            if ($subjects->isEmpty() && ! isset($attended[$e->student_id])) {
                $blank++;
            }

            $points = $dailyPoints + ($missed >= self::MANY ? 3 : min($missed, 1)) + ($weak >= self::MANY ? 2 : min($weak, 1)) + ($repeats ? 2 : 0);
            if ($points >= self::LISTED) {
                $found[] = [$points, $e, implode('، ', array_filter([
                    $dailyPoints ? "غياب يومي بلا عذر: {$day['unexcused_days']} يوم" : null,
                    $missed ? "غاب بلا عذر في مقررات: {$missed}" : null,
                    $weak ? "أقل من نصف الدرجة في مقررات: {$weak}" : null,
                    $repeats ? 'يعيد السنة' : null,
                ]))];
            }
        }
        usort($found, fn ($a, $b) => $b[0] <=> $a[0]); // stable: level and enrollment order stay inside equal points
        [$page, $per, $offset] = $this->marks->paging($filters);
        $levels = StudyYear::query()->pluck('name', 'id');
        $rows = [];
        foreach (array_slice($found, $offset, $per) as $i => [$points, $e, $why]) {
            $rows[] = ['serial' => $offset + $i + 1, 'student_name' => $students[$e->student_id]?->full_name, 'academic_number' => $students[$e->student_id]?->academic_number,
                'level' => $levels[$e->study_year_id] ?? '-', 'risk' => $points >= self::HIGH ? 'مرتفع' : 'متوسط', 'reasons' => $why];
        }

        return new ReportResult('admin.dropout-risk', 'الطلبة المعرضون للتسرب', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'level', 'label' => 'المستوى'], ['key' => 'risk', 'label' => 'الخطر'], ['key' => 'reasons', 'label' => 'السبب'],
        ], $rows, ['count' => count($found)], $this->marks->meta($filters, ['notes' => [
            "عدد الطلبة المفحوصين {$enrollments->count()}، منهم {$blank} بلا حضور مسجل ولا درجات مرصودة، فلا يُعرف وضعهم.",
            'الكشف تنبيه للمتابعة مبني على الغياب والدرجات المرصودة حتى الآن، قبل الاعتماد وبعده، وليس حكماً على الطالب.',
        ]]), $this->marks->pagination($page, $per, count($found)));
    }
}
