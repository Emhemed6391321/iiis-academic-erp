<?php

namespace App\Services\Reports\Queries;

use App\Exceptions\Reports\ReportException;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Enrollment\EnrollmentStatusService;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use App\Services\Results\ResultLabels;
use Illuminate\Support\Facades\DB;

/**
 * Named lists read straight from the enrollment ledger of one branch and year:
 * - suspended: the year's enrollment is SUSPENDED, or the student was paused by the older request flow (students.academic_status),
 *   with the reason of the latest suspension from either history;
 * - exceptional: enrollments created as an exceptional year, with the number of the decision that created them.
 */
class EnrollmentListReport implements ReportQuery
{
    public function __construct(private readonly MarksSource $marks, private readonly string $variant = 'suspended') {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $branch = $this->marks->requireBranch($filters, $user);
        $suspended = $this->variant === 'suspended';

        $q = DB::table('student_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->where('e.academic_year_id', (int) $year)->where('e.branch_id', $branch)
            ->whereNull('e.voided_at')->whereRaw("coalesce(e.import_voided_at, '') = ''")
            ->when(($filters['study_level_id'] ?? null) !== null, fn ($w) => $w->where('e.study_year_id', (int) $filters['study_level_id']))
            ->when(($filters['enrollment_type'] ?? null) !== null, fn ($w) => $w->where('e.enrollment_type', $filters['enrollment_type']));
        $sections = $user->sectionIds();
        if ($sections !== []) {
            $q->whereIn('e.department_id', $sections);
        }
        if ($suspended) {
            $q->where(fn ($w) => $w->where('e.annual_status', 'SUSPENDED')
                ->orWhere(fn ($old) => $old->where('s.academic_status', 'SUSPENDED')->whereIn('e.annual_status', ['ENROLLED', 'PROVISIONAL'])));
        } else {
            $q->where('e.is_exceptional_year', true);
        }

        [$page, $per, $offset] = $this->marks->paging($filters);
        $total = (clone $q)->count();
        $raw = $q->orderBy('e.study_year_id')->orderBy('e.id')->offset($offset)->limit($per)
            ->get(['e.id', 'e.student_id', 'e.study_year_id', 'e.enrollment_type', 'e.annual_status', 'e.created_by_decision_id']);

        $people = $this->marks->people($raw->pluck('id')->all());
        $levels = StudyYear::query()->pluck('name', 'id')->all();
        $extra = $suspended ? $this->suspensions($raw) : $this->decisions($raw);

        $rows = $raw->values()->map(fn ($r, $i) => [
            'serial' => $offset + $i + 1, 'student_name' => $people[$r->id]['name'] ?? null, 'academic_number' => $people[$r->id]['academic_number'] ?? null,
            'level' => $levels[$r->study_year_id] ?? '-', 'enrollment_type' => ResultLabels::enrollmentType($r->enrollment_type),
        ] + ($suspended
            ? ['reason' => $extra[$r->id]['reason'] ?? '-', 'since' => $extra[$r->id]['since'] ?? '-']
            : ['status' => EnrollmentStatusService::label($r->annual_status), 'decision' => $extra[$r->id] ?? '-']))->all();

        $common = [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'level', 'label' => 'المستوى'], ['key' => 'enrollment_type', 'label' => 'صفة القيد'],
        ];
        $columns = $suspended
            ? [...$common, ['key' => 'reason', 'label' => 'سبب الإيقاف'], ['key' => 'since', 'label' => 'تاريخ الإيقاف']]
            : [...$common, ['key' => 'status', 'label' => 'حالة القيد'], ['key' => 'decision', 'label' => 'رقم القرار']];

        return new ReportResult(
            $suspended ? 'lists.suspended' : 'lists.exceptional-year',
            $suspended ? 'الطلبة الموقوفون' : 'طلبة السنة الاستثنائية',
            $columns, $rows, ['count' => $total], $this->marks->meta($filters), $this->marks->pagination($page, $per, $total),
        );
    }

    /** @return array<int, array{reason: string, since: string}> enrollment id => the latest suspension (ledger first, then the older student history) */
    private function suspensions($raw): array
    {
        $out = [];
        $ledger = DB::table('enrollment_status_changes')->whereIn('enrollment_id', $raw->pluck('id'))->where('to_status', 'SUSPENDED')
            ->orderBy('id')->get(['enrollment_id', 'reason', 'created_at']);
        foreach ($ledger as $c) { // ordered by id: the last one written wins
            $out[(int) $c->enrollment_id] = ['reason' => (string) ($c->reason ?: '-'), 'since' => $c->created_at ? substr((string) $c->created_at, 0, 10) : '-'];
        }
        $byStudent = DB::table('student_status_history')->whereIn('student_id', $raw->pluck('student_id'))->where('new_status', 'SUSPENDED')
            ->orderBy('id')->get(['student_id', 'reason', 'event_date'])->keyBy('student_id');
        foreach ($raw as $r) {
            $h = $byStudent[$r->student_id] ?? null;
            if (! isset($out[$r->id]) && $h !== null) {
                $out[$r->id] = ['reason' => (string) ($h->reason ?: '-'), 'since' => $h->event_date ? substr((string) $h->event_date, 0, 10) : '-'];
            }
        }

        return $out;
    }

    /** @return array<int, string> enrollment id => number of the decision that created the exceptional year */
    private function decisions($raw): array
    {
        $numbers = DB::table('administrative_decisions')->whereIn('id', $raw->pluck('created_by_decision_id')->filter())->pluck('decision_number', 'id');
        $out = [];
        foreach ($raw as $r) {
            if ($r->created_by_decision_id !== null && isset($numbers[$r->created_by_decision_id])) {
                $out[$r->id] = (string) $numbers[$r->created_by_decision_id];
            }
        }

        return $out;
    }
}
