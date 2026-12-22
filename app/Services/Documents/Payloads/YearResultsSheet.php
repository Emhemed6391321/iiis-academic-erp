<?php

namespace App\Services\Documents\Payloads;

use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Results\ResultsException;
use App\Models\Department;
use App\Models\Marks\Mark;
use App\Models\Results\RoundAssignment;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\Marks\MarkReader;
use App\Services\Marks\SeatNumberGenerator;
use App\Services\Results\ResultComputationService;
use App\Services\Results\ResultLabels;

/**
 * The year-end results sheet of a branch level (owner sample 2026-12-22): one table per section and system, the students grouped
 * by result (passed, second round, failed), each subject split into its terms then its total, and the statistics of the round.
 * FIRST prints the first-round result of every student; SECOND prints the students sent to the second round with their
 * second-round result. Only centrally approved results print (ResultsReadModel::forDocument); a student without one prints dashes.
 */
final class YearResultsSheet
{
    /** result outcome => group of the sheet */
    private const GROUP_OF = [
        'PROMOTED' => 'passed', 'GRADUATED' => 'passed', 'SECOND_ROUND' => 'second', 'SPECIAL_EXAM' => 'special',
        'SUPPLEMENTARY' => 'supplementary', 'FAILED' => 'failed', 'REPEAT' => 'failed',
    ];

    private const GROUPS = [
        'passed' => 'الناجحون', 'second' => 'طلاب الدور الثاني', 'special' => 'طلاب الامتحان الخاص',
        'supplementary' => 'طلاب الدور التكميلي', 'failed' => 'الراسبون (يعيدون السنة)', 'pending' => 'لم تُعتمد نتيجتهم بعد',
    ];

    /** the line under a student of these groups: the subjects of the next round */
    private const NEXT_ROUND = ['second' => 'مقررات الدور الثاني', 'special' => 'مقررات الامتحان الخاص', 'supplementary' => 'مقررات الدور التكميلي'];

    /** the short status of the last column (the group heading says the rest) */
    private const STATUS = ['PROMOTED' => 'ناجح', 'GRADUATED' => 'ناجح', 'SECOND_ROUND' => 'دور ثانٍ', 'SPECIAL_EXAM' => 'امتحان خاص', 'SUPPLEMENTARY' => 'دور تكميلي', 'FAILED' => 'راسب', 'REPEAT' => 'راسب'];

    private const ORDINALS = ['أولاً', 'ثانياً', 'ثالثاً', 'رابعاً', 'خامساً', 'سادساً'];

    private const CELL_NOTES = [Mark::ABSENT_EXCUSED => 'غ', Mark::ABSENT_UNEXCUSED => 'غ', Mark::CHEATING => 'غش'];

    public function __construct(private readonly ResultsReadModel $results, private readonly MarkReader $marks, private readonly RuleSetResolver $rules) {}

    /**
     * @param  iterable<\App\Models\StudentEnrollment>  $enrollments  the branch level
     * @param  \Illuminate\Support\Collection  $students  keyed by id
     * @return list<array<string, mixed>> one part per section and system
     */
    public function parts(iterable $enrollments, $students, int $yearId, int $levelOrder, string $round): array
    {
        try {
            $snapshot = $this->rules->effectiveFor($yearId);
        } catch (NoEffectiveRuleSet) {
            $snapshot = null;
        }
        $bands = [];
        foreach ($snapshot?->policy->gradeBands ?? [] as $band) {
            $bands[$band->key] = $band->label;
        }
        $sent = $round === 'SECOND'
            ? array_flip(RoundAssignment::withoutGlobalScopes()->whereIn('enrollment_id', collect($enrollments)->pluck('id'))->where('round', RoundAssignment::ROUND_SECOND)
                ->where('status', '!=', RoundAssignment::STATUS_CANCELLED)->pluck('enrollment_id')->map(fn ($v) => (int) $v)->all())
            : null;

        $byPart = [];
        foreach ($enrollments as $e) {
            if (($sent === null || isset($sent[(int) $e->id])) && isset($students[$e->student_id])) {
                $byPart[$e->department_id . '|' . $e->enrollment_type][] = $e;
            }
        }
        uksort($byPart, fn ($a, $b) => [explode('|', $a)[0], ! str_ends_with($a, '|REGULAR')] <=> [explode('|', $b)[0], ! str_ends_with($b, '|REGULAR')]); // by section, the regular system first
        $departments = Department::query()->pluck('name', 'id');

        $parts = [];
        foreach ($byPart as $list) {
            $type = (string) $list[0]->enrollment_type;
            $rules = $snapshot?->subjectRules($levelOrder, $type) ?? [];
            $parts[] = [
                'department' => $departments[$list[0]->department_id] ?? '',
                'system' => ResultLabels::enrollmentType($type),
            ] + $this->part($list, $students, $rules, $bands, $round);
        }

        return $parts;
    }

    /** @param  list<\App\Domain\Rules\Snapshot\SubjectRuleSnapshot>  $rules */
    private function part(array $enrollments, $students, array $rules, array $bands, string $round): array
    {
        // the columns of each subject: its terms (first round) or its coursework and exam (second round), then its total
        $subjects = [];
        foreach ($rules as $rule) {
            $cols = [];
            if ($round === 'FIRST') {
                foreach ($rule->terms as $term) {
                    if ($rule->hasCell($term->key, 'coursework') || $rule->hasCell($term->key, 'exam')) {
                        $cols[] = ['key' => $term->key, 'label' => $term->label, 'max' => $this->fmt(($term->maxCoursework ?? 0) + ($term->maxExam ?? 0))];
                    }
                }
            } else {
                if ($rule->maxCoursework > 0) {
                    $cols[] = ['key' => 'coursework', 'label' => 'الأعمال', 'max' => $this->fmt($rule->maxCoursework)];
                }
                $cols[] = ['key' => 'exam', 'label' => 'الامتحان', 'max' => $this->fmt($rule->maxExam)];
            }
            $cols[] = ['key' => 'total', 'label' => 'المجموع', 'max' => $this->fmt($rule->maxMark)];
            foreach ($cols as $i => $c) { // a border opens each subject; its total is shaded
                $cols[$i]['class'] = trim(($i === 0 ? 'edge ' : '') . ($c['key'] === 'total' ? 'sub-total' : ''));
            }
            $subjects[$rule->subjectId] = ['name' => $rule->name, 'cols' => $cols, 'span' => count($cols)];
        }

        $groups = array_fill_keys(array_keys(self::GROUPS), []);
        $stats = ['applicants' => 0, 'absent' => 0, 'passed' => 0, 'second' => 0, 'special' => 0, 'supplementary' => 0, 'failed' => 0];
        foreach ($enrollments as $e) {
            $student = $students[$e->student_id];
            $row = ['name' => $student->full_name, 'number' => $student->academic_number];
            try {
                $view = $this->results->forDocument((int) $e->id, $round);
            } catch (ResultsException) {
                $row['cells'] = [];
                foreach ($subjects as $subject) {
                    foreach ($subject['cols'] as $col) {
                        $row['cells'][] = ['value' => '—', 'class' => $col['class']];
                    }
                }
                $groups['pending'][] = $row + ['next' => '', 'mark' => '—', 'percentage' => '', 'grade' => '', 'result' => ''];

                continue;
            }

            $lines = [];
            foreach ($view->subjects as $line) {
                $lines[$line['subject_id']] = $line;
            }
            $terms = []; // subject => term => [hundredths, note]
            $resit = []; // subjects sat in this round
            foreach ($this->marks->approvedMarksFor((int) $e->id, $round) as $m) {
                $resit[$m['subject_id']] = true;
                [$term] = ResultComputationService::TERM_OF_PERIOD[$m['period_key']] ?? [null];
                if ($term !== null) {
                    $cell = $terms[$m['subject_id']][$term] ?? [0, null];
                    $terms[$m['subject_id']][$term] = [$cell[0] + (int) round(($m['value'] ?? 0) * 100), self::CELL_NOTES[$m['status']] ?? $cell[1]];
                }
            }

            $cells = [];
            $failing = [];
            foreach ($subjects as $id => $subject) {
                $d = (array) ($lines[$id]['detail'] ?? []);
                $fail = in_array($lines[$id]['outcome'] ?? null, ['FAIL', 'ABSENT'], true);
                if ($fail) {
                    $failing[] = $subject['name'];
                }
                foreach ($subject['cols'] as $col) {
                    $value = match (true) {
                        $col['key'] === 'total' => isset($d['mark']) ? $this->fmt((int) $d['mark']) : ResultLabels::subjectOutcome($lines[$id]['outcome'] ?? null),
                        $round !== 'FIRST' => isset($d[$col['key']]) ? $this->fmt((int) $d[$col['key']]) : '—',
                        isset($terms[$id][$col['key']]) => $terms[$id][$col['key']][1] ?? $this->fmt($terms[$id][$col['key']][0]),
                        default => '—',
                    };
                    $cells[] = ['value' => $value, 'class' => $col['class'] . ($fail && $col['key'] === 'total' ? ' fail' : '') . ($round !== 'FIRST' && $col['key'] === 'exam' && isset($resit[$id]) ? ' resit' : '')];
                }
            }

            $group = self::GROUP_OF[$view->outcome] ?? 'failed';
            $stats['applicants']++;
            $stats[$group]++;
            if (in_array($view->row->stat_outcome, ['ABSENT', 'ABSENT_EXCUSED'], true)) {
                $stats['absent']++;
            }
            $sat = array_values(array_map(fn ($id) => $subjects[$id]['name'], array_keys(array_intersect_key($subjects, $resit))));
            $groups[$group][] = $row + [
                'cells' => $cells,
                'next' => isset(self::NEXT_ROUND[$group]) ? self::NEXT_ROUND[$group] . ': ' . implode('، ', $failing) : ($round !== 'FIRST' ? 'مقررات الدور الثاني: ' . implode('، ', $sat) : ''),
                'mark' => $this->fmt((int) ($view->totals['total_mark'] ?? 0)),
                'percentage' => $view->row->percentage === null ? '' : number_format($view->row->percentage, 2, '.', '') . '%',
                'grade' => $bands[$view->row->band_code ?? ''] ?? '',
                'result' => self::STATUS[$view->outcome] ?? ResultLabels::outcome($view->outcome),
            ];
        }

        $out = [];
        foreach ($groups as $key => $rows) {
            if ($rows === []) {
                continue;
            }
            usort($rows, fn ($a, $b) => SeatNumberGenerator::compareNames($a['name'], $b['name']));
            foreach ($rows as $i => &$r) {
                $r['index'] = $i + 1;
                $r['span'] = $r['next'] === '' ? 1 : 2; // the line of the next-round subjects sits under the marks
            }
            unset($r);
            $out[] = ['key' => $key, 'title' => (self::ORDINALS[count($out)] ?? '') . ': ' . self::GROUPS[$key], 'rows' => $rows];
        }

        $present = $stats['applicants'] - $stats['absent'];
        $labels = $round === 'FIRST'
            ? ['passed' => 'الناجحون', 'second' => 'مكملون (دور ثانٍ)', 'special' => 'امتحان خاص', 'failed' => 'راسبون (يعيدون السنة)']
            : ['passed' => 'الناجحون', 'supplementary' => 'مكملون (دور تكميلي)', 'failed' => 'راسبون (يعيدون السنة)'];
        $statRow = [['المتقدمون', $stats['applicants']], ['الحاضرون', $present], ['الغائبون', $stats['absent']]];
        foreach ($labels as $key => $label) {
            $statRow[] = [$label, $stats[$key]];
        }
        $statRow[] = ['نسبة النجاح', $present > 0 ? round($stats['passed'] * 100 / $present, 2) . '%' : '—'];

        return [
            'subjects' => array_values($subjects),
            'columns' => 2 + array_sum(array_map(fn ($s) => count($s['cols']), $subjects)) + 4,
            'next_colspan' => array_sum(array_map(fn ($s) => count($s['cols']), $subjects)) + 4,
            'stats_span' => count($statRow),
            'groups' => $out,
            'stats' => $statRow,
        ];
    }

    /** hundredths without trailing zeros: 1200 reads 12, 1250 reads 12.5 */
    private function fmt(int $h): string
    {
        return rtrim(rtrim(number_format($h / 100, 2, '.', ''), '0'), '.');
    }
}
