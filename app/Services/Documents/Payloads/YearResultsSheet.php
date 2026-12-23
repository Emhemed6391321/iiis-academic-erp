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
 * by result (passed, second round, failed, absent), each subject split into its terms then its total, and the statistics of the round.
 * A student has three lines: coursework, exam and total in the first round; first round, second round and total in the second. The
 * total of a subject failed in the first round is left empty.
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
        'supplementary' => 'طلاب الدور التكميلي', 'failed' => 'الراسبون (يعيدون السنة)', 'absent' => 'الغائبون', 'pending' => 'لم تُعتمد نتيجتهم بعد',
    ];

    /** the line under a student of these groups: the subjects of the next round */
    private const NEXT_ROUND = ['second' => 'مقررات الدور الثاني', 'special' => 'مقررات الامتحان الخاص', 'supplementary' => 'مقررات الدور التكميلي'];

    /** the short status of the last column (the group heading says the rest) */
    private const STATUS = ['PROMOTED' => 'ناجح', 'GRADUATED' => 'ناجح', 'SECOND_ROUND' => 'دور ثانٍ', 'SPECIAL_EXAM' => 'امتحان خاص', 'SUPPLEMENTARY' => 'دور تكميلي', 'FAILED' => 'راسب', 'REPEAT' => 'راسب'];

    /** the lines of a student: the parts of the mark in the first round, the two rounds then the result in the second (owner 2026-12-23) */
    private const LINES = [
        'FIRST' => ['coursework' => 'الأعمال', 'exam' => 'الامتحان', 'sum' => 'المجموع'],
        'SECOND' => ['first' => 'الدور الأول', 'second' => 'الدور الثاني', 'sum' => 'المجموع'],
    ];

    private const ORDINALS = ['أولاً', 'ثانياً', 'ثالثاً', 'رابعاً', 'خامساً', 'سادساً', 'سابعاً'];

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
                    $has = array_values(array_filter(['coursework', 'exam'], fn (string $part) => $rule->hasCell($term->key, $part)));
                    if ($has !== []) {
                        $cols[] = ['key' => $term->key, 'only' => match (true) { // no limit set for a part means the term does not have it
                            count($has) === 1 => $has[0],
                            $term->maxCoursework === null && $term->maxExam > 0 => 'exam',
                            default => null,
                        }, 'label' => $term->label, 'max' => $this->fmt(($term->maxCoursework ?? 0) + ($term->maxExam ?? 0))];
                    }
                }
            } else {
                if ($rule->maxCoursework > 0) {
                    $cols[] = ['key' => 'coursework', 'label' => 'الأعمال', 'max' => $this->fmt($rule->maxCoursework)];
                }
                $cols[] = ['key' => 'exam', 'label' => 'الامتحان', 'max' => $this->fmt($rule->maxExam)];
            }
            $cols[] = ['key' => 'total', 'only' => $rule->maxCoursework > 0 ? null : 'exam', 'label' => 'المجموع', 'max' => $this->fmt($rule->maxMark)];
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
                $cells = [];
                foreach ($subjects as $subject) {
                    foreach ($subject['cols'] as $col) {
                        $cells[] = ['value' => '—', 'class' => $col['class']];
                    }
                }
                $row['lines'] = [['label' => '', 'cells' => $cells]];
                $groups['pending'][] = $row + ['next' => '', 'mark' => '—', 'percentage' => '', 'grade' => '', 'result' => ''];

                continue;
            }

            $lines = [];
            foreach ($view->subjects as $line) {
                $lines[$line['subject_id']] = $line;
            }
            $terms = []; // subject => term => coursework / exam / sum => [hundredths, note]
            $resit = []; // subject sat in this round => its exam mark, or the short note of an absent or cheating student
            foreach ($this->marks->approvedMarksFor((int) $e->id, $round) as $m) {
                $resit[$m['subject_id']] = self::CELL_NOTES[$m['status']] ?? $this->fmt((int) round(($m['value'] ?? 0) * 100));
                [$term, $part] = ResultComputationService::TERM_OF_PERIOD[$m['period_key']] ?? [null, null];
                if ($term !== null) {
                    $value = (int) round(($m['value'] ?? 0) * 100);
                    $terms[$m['subject_id']][$term][$part] = [$value, self::CELL_NOTES[$m['status']] ?? null];
                    $terms[$m['subject_id']][$term]['sum'] = [($terms[$m['subject_id']][$term]['sum'][0] ?? 0) + $value, null];
                }
            }

            $cells = array_fill_keys(array_keys(self::LINES[$round]), []);
            $before = []; // the first round of the same student, on the second-round sheet
            if ($round !== 'FIRST') {
                try {
                    $before = array_column($this->results->forDocument((int) $e->id, 'FIRST')->subjects, null, 'subject_id');
                } catch (ResultsException) {
                }
            }
            $failing = [];
            foreach ($subjects as $id => $subject) {
                $d = (array) ($lines[$id]['detail'] ?? []);
                $fail = in_array($lines[$id]['outcome'] ?? null, ['FAIL', 'ABSENT'], true);
                if ($fail) {
                    $failing[] = $subject['name'];
                }
                if ($round === 'FIRST') {
                    foreach ($subject['cols'] as $col) {
                        $isTotal = $col['key'] === 'total';
                        foreach (['coursework', 'exam'] as $part) {
                            $cell = $terms[$id][$col['key']][$part] ?? null;
                            $value = $isTotal ? (isset($d[$part]) ? $this->fmt((int) $d[$part]) : '') : ($cell === null ? '—' : ($cell[1] ?? $this->fmt($cell[0])));
                            if ($col['only'] === null) {
                                $cells[$part][] = ['value' => $value, 'class' => $col['class']];
                            } elseif ($col['only'] === $part) { // one mark in this column: one cell over the two lines (owner 2026-12-23)
                                $cells['coursework'][] = ['value' => $value, 'class' => $col['class'], 'rowspan' => 2];
                            }
                        }
                        $cell = $terms[$id][$col['key']]['sum'] ?? null;
                        $cells['sum'][] = $isTotal
                            ? ['value' => $fail ? '' : $this->total($d, $lines[$id] ?? []), 'class' => $col['class'] . ($fail ? ' fail' : '')]
                            : ['value' => $cell === null ? '—' : $this->fmt($cell[0]), 'class' => $col['class']];
                    }

                    continue;
                }
                $d1 = (array) ($before[$id]['detail'] ?? []);
                $d1['coursework'] ??= $d['coursework'] ?? null; // kept from the first round, also for a student absent from its exam
                $failedBefore = in_array($before[$id]['outcome'] ?? null, ['FAIL', 'ABSENT'], true);
                $was = $lines[$id]['first_round_exam'] ?? [];
                $note = ! empty($was['absence']) ? 'غ' : (! empty($was['cheating']) ? 'غش' : null);
                foreach ($subject['cols'] as $col) {
                    $key = $col['key'];
                    $isTotal = $key === 'total';
                    $cells['first'][] = [
                        'value' => $isTotal ? ($failedBefore ? '' : $this->total($d1, $before[$id] ?? [])) : ($key === 'exam' ? $note : null) ?? (isset($d1[$key]) ? $this->fmt((int) $d1[$key]) : '—'),
                        'class' => $col['class'] . ($isTotal && $failedBefore ? ' fail' : ''),
                    ];
                    $sat = $key === 'exam' && isset($resit[$id]);
                    $cells['second'][] = ['value' => $sat ? $resit[$id] : '', 'class' => $col['class'] . ($sat ? ' resit' : '')];
                    $cells['sum'][] = [
                        'value' => $isTotal ? $this->total($d, $lines[$id] ?? []) : (isset($d[$key]) ? $this->fmt((int) $d[$key]) : '—'),
                        'class' => $col['class'] . ($isTotal && $fail ? ' fail' : ''),
                    ];
                }
            }

            $group = self::GROUP_OF[$view->outcome] ?? 'failed';
            $stats['applicants']++;
            $listed = in_array($view->row->stat_outcome, ['ABSENT', 'ABSENT_EXCUSED'], true) ? 'absent' : $group; // absent from every exam
            $stats[$listed]++;
            $sat = array_values(array_map(fn ($id) => $subjects[$id]['name'], array_keys(array_intersect_key($subjects, $resit))));
            $groups[$listed][] = $row + [
                'lines' => array_map(fn ($part) => ['label' => self::LINES[$round][$part], 'cells' => $cells[$part]], array_keys($cells)),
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
                $r['line_count'] = count($r['lines']);
                $r['span'] = $r['line_count'] + ($r['next'] === '' ? 0 : 1); // the line of the next-round subjects sits under the marks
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

        $width = 1 + array_sum(array_map(fn ($s) => count($s['cols']), $subjects)) + 4; // without the number and the name

        return [
            'subjects' => array_values($subjects),
            'dense' => $width > 45, // the third year has four marks a subject
            'columns' => 2 + $width,
            'next_colspan' => $width,
            'stats_span' => count($statRow),
            'groups' => $out,
            'stats' => $statRow,
        ];
    }

    /** the total of a subject, or its outcome in words when it has no mark */
    private function total(array $detail, array $line): string
    {
        return isset($detail['mark']) ? $this->fmt((int) $detail['mark']) : ResultLabels::subjectOutcome($line['outcome'] ?? null);
    }

    /** hundredths without trailing zeros: 1200 reads 12, 1250 reads 12.5 */
    private function fmt(int $h): string
    {
        return rtrim(rtrim(number_format($h / 100, 2, '.', ''), '0'), '.');
    }
}
