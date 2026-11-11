<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultsReadModel;
use App\Domain\Rules\Support\Decimal;
use App\Exceptions\Reports\ReportException;
use App\Exceptions\Results\GateDenied;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\Reports\ReportLabels;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultLabels;

/**
 * The branch marks sheet: one (year, branch, level, round), every student of the branch as a row and every subject of the level as a
 * column, each cell the subject's final mark as the results engine stored it (subject_results.detail.mark), then the level total, the
 * percentage and the result. Nothing is recomputed here. Only centrally approved results are shown; with the preliminary option the
 * branch-final ones are shown too, marked. Rows are ordered by name then academic number.
 */
class BranchMarksReport implements ReportQuery
{
    public function __construct(private readonly ResultsReadModel $results, private readonly ResultGate $gate, private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = (int) ($filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.'));
        $branch = $this->marks->requireBranch($filters, $user);
        $level = (int) ($filters['study_level_id'] ?? throw ReportException::validation('study_level_id', 'حدّد المستوى.'));
        $round = $filters['round'] ?? 'FIRST';
        $preliminary = (bool) ($filters['include_preliminary'] ?? false);

        try {
            $this->gate->assert($branch, $year, $round, $preliminary ? ResultGate::GENERAL_SHEET : ResultGate::PASS_FAIL_LISTS);
        } catch (GateDenied) {
            throw $preliminary ? ReportException::notFinalized() : ReportException::notCentrallyApproved();
        }

        $kept = [];
        foreach ($this->results->slice($year, $branch, $level, $round) as $row) {
            if ($row->approval_state === 'APPROVED' || $preliminary) {
                $kept[$row->enrollment_id] = $row;
            }
        }

        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_keys($kept))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $people = [];
        foreach ($kept as $id => $row) {
            $s = $students[$enrollments[$id]->student_id ?? 0] ?? null;
            $people[$id] = [(string) $s?->full_name, (string) $s?->academic_number];
        }
        uasort($people, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $order = array_keys($people);
        $total = count($order);

        // columns: the subjects of the level plus any other subject that carries a result in this sheet
        $subjectIds = Subject::query()->where('study_year_id', $level)->where('is_active', true)->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach (array_chunk($order, 500) as $chunk) {
            foreach (SubjectResult::withoutGlobalScopes()->whereIn('enrollment_id', $chunk)->where('round', $round)->distinct()->pluck('subject_id') as $sid) {
                $subjectIds[] = (int) $sid;
            }
        }
        $subjectIds = array_values(array_unique($subjectIds));
        sort($subjectIds);
        $names = $this->marks->subjectNames($year);
        $defaults = Subject::query()->whereIn('id', $subjectIds)->pluck('default_name', 'id')->all();

        [$page, $per, $offset] = $this->marks->paging($filters);
        $slice = array_slice($order, $offset, $per);

        $details = [];
        foreach (EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $slice)->where('round', $round)->get(['enrollment_id', 'detail']) as $er) {
            $details[(int) $er->enrollment_id] = $er->detail ?? [];
        }

        $rows = [];
        $anyPreliminary = false;
        foreach ($slice as $i => $id) {
            $r = $kept[$id];
            $line = ['serial' => $offset + $i + 1, 'student_name' => $people[$id][0] ?: null, 'academic_number' => $people[$id][1] ?: null];
            foreach ($this->results->subjectRows($id, $round) as $s) {
                $d = (array) $s['detail'];
                $line['s' . $s['subject_id']] = isset($d['mark']) ? Decimal::format((int) $d['mark']) : ResultLabels::subjectOutcome($s['outcome']);
            }
            $sum = $details[$id]['total_mark'] ?? null;
            $line += ['total' => $sum === null ? null : Decimal::format((int) $sum), 'percentage' => $r->percentage, 'outcome' => ReportLabels::outcome($r->stat_outcome), 'state' => $r->approval_state];
            $anyPreliminary = $anyPreliminary || $r->approval_state !== 'APPROVED';
            $rows[] = $line;
        }

        $columns = [['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي']];
        foreach ($subjectIds as $sid) {
            $columns[] = ['key' => 's' . $sid, 'label' => $names[$sid] ?? ($defaults[$sid] ?? '-')];
        }
        array_push($columns, ['key' => 'total', 'label' => 'المجموع'], ['key' => 'percentage', 'label' => 'النسبة المئوية', 'type' => 'pct'], ['key' => 'outcome', 'label' => 'النتيجة']);

        $meta = $this->marks->meta($filters, [
            'context' => [
                'academic_year' => AcademicYear::query()->whereKey($year)->value('name'), 'branch' => Branch::query()->whereKey($branch)->value('name'),
                'round' => $round, 'round_label' => ResultLabels::round($round), 'level' => StudyYear::query()->whereKey($level)->value('name'),
            ],
            'notes' => $preliminary ? ['تتضمن النتائج الأولية غير المعتمدة مركزياً، وهي مميّزة بكلمة «أولي».'] : [],
        ]);
        $meta['includes_preliminary'] = $anyPreliminary;
        $meta['data_as_of'] = null;

        return new ReportResult('lists.branch-marks', 'كشف درجات الفرع', $columns, $rows, ['count' => $total], $meta, $this->marks->pagination($page, $per, $total));
    }
}
