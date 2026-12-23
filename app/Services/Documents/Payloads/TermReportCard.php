<?php

namespace App\Services\Documents\Payloads;

use App\Domain\Rules\Engine\BandResolver;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use App\Domain\Rules\Snapshot\TermRule;
use App\Domain\Rules\Support\Rounding;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\Marks\MarkReader;

/**
 * The report card of one term: the first semester (years 1-2) or a period (year 3). It reads the APPROVED first-round cells
 * through MarkReader and grades every subject by the bands of the effective rule set. It never says pass or fail: a subject under
 * half of its mark reads «يحتاج إلى متابعة», and the year result is decided at the end of the year only.
 */
class TermReportCard
{
    /** document type code => the term it prints */
    public const TERMS = ['S1_REPORT_CARD' => 'S1', 'P1_REPORT_CARD' => 'P1', 'P2_REPORT_CARD' => 'P2'];

    public const FOLLOW_UP = 'يحتاج إلى متابعة';

    /** term => [coursework period, exam period, term name, coursework column, exam column] */
    private const SHAPE = [
        'S1' => ['S1_COURSEWORK', 'S1_EXAM', 'الفصل الدراسي الأول', 'أعمال الفصل', 'امتحان الفصل'],
        'P1' => ['P1_COURSEWORK', 'P1_EXAM', 'الفترة الأولى', 'أعمال الفترة', 'امتحان الفترة'],
        'P2' => ['P2_COURSEWORK', 'P2_EXAM', 'الفترة الثانية', 'أعمال الفترة', 'امتحان الفترة'],
    ];

    private const LABELS = [Mark::ABSENT_EXCUSED => 'غائب بعذر', Mark::ABSENT_UNEXCUSED => 'غائب', Mark::CHEATING => 'غش'];

    public function __construct(private readonly MarkReader $marks, private readonly RuleSetResolver $rules) {}

    /** The printed words of a term, with no student behind them (used by the template preview as well). */
    public static function card(string $term): array
    {
        [, , $name, $coursework, $exam] = self::SHAPE[$term];

        return [
            'term' => $term,
            'term_name' => $name,
            'coursework_label' => $coursework,
            'exam_label' => $exam,
            'show_coursework' => true,
            'show_exam' => true,
            // The total column prints only with both columns: with one of them it would repeat that column.
            'show_total' => true,
            'note' => "تبيّن هذه البطاقة مستوى الطالب في {$name}. النجاح والرسوب يُحددان في نهاية العام.",
            'row_height' => self::rowHeight(12),
            'gap_span' => 2,
        ];
    }

    /** Height of a subject row in mm, so the card fills one A4 page whatever the number of subjects (about 86 mm for all rows). */
    public static function rowHeight(int $rows): string
    {
        return number_format(max(5.2, min(9.5, 86 / max(1, $rows))), 1, '.', '');
    }

    /**
     * missing: subjects without an approved cell; not_listed: those of them whose sheet IS approved but has no row for this
     * student (enrolled after the sheet was approved), so the remedy is an unlock, not an approval.
     *
     * @return array{applicable: bool, rows: array<int, array<string, mixed>>, missing: string[], not_listed: string[], totals: array<string, string>, card: array<string, mixed>}
     */
    public function compute(StudentEnrollment $enrollment, string $term): array
    {
        [$cwPeriod, $exPeriod] = self::SHAPE[$term];
        $card = self::card($term);
        $none = ['applicable' => false, 'rows' => [], 'missing' => [], 'not_listed' => [], 'totals' => [], 'card' => $card];

        $level = (int) StudyYear::query()->whereKey($enrollment->study_year_id)->value('level_order');
        try {
            $snapshot = $this->rules->effectiveFor((int) $enrollment->academic_year_id);
        } catch (NoEffectiveRuleSet) {
            return $none;
        }

        $cells = [];
        foreach ($this->marks->approvedMarksFor((int) $enrollment->id, 'FIRST') as $m) {
            $cells[$m['subject_id']][$m['period_key']] = $m;
        }

        $rows = [];
        $missing = [];
        $notListed = [];
        $sum = 0;
        $sumMax = 0;
        $anyCoursework = false;
        $anyExam = false;
        foreach ($snapshot->subjectRules($level, (string) $enrollment->enrollment_type) as $rule) {
            $needsCoursework = $rule->hasCell($term, 'coursework');
            $needsExam = $rule->hasCell($term, 'exam');
            if (! $needsCoursework && ! $needsExam) {
                continue;
            }
            $cw = $needsCoursework ? ($cells[$rule->subjectId][$cwPeriod] ?? null) : null;
            $ex = $needsExam ? ($cells[$rule->subjectId][$exPeriod] ?? null) : null;
            if (($needsCoursework && $cw === null) || ($needsExam && $ex === null)) {
                $missing[] = $rule->name;
                $periods = array_keys(array_filter([$cwPeriod => $needsCoursework && $cw === null, $exPeriod => $needsExam && $ex === null]));
                if ($this->approvedWithoutStudent($enrollment, $rule->subjectId, $periods)) {
                    $notListed[] = $rule->name;
                }

                continue;
            }
            $anyCoursework = $anyCoursework || $needsCoursework;
            $anyExam = $anyExam || $needsExam;

            $total = ($cw === null ? 0 : $this->hundredths($cw['value'])) + ($ex === null ? 0 : $this->hundredths($ex['value']));
            $max = ($cw === null ? 0 : $this->cap($cw, $rule, $term, 'coursework')) + ($ex === null ? 0 : $this->cap($ex, $rule, $term, 'exam'));
            $special = null;
            foreach ([$cw, $ex] as $cell) {
                if ($cell !== null && isset(self::LABELS[$cell['status']])) {
                    $special = self::LABELS[$cell['status']];
                }
            }
            $sum += $total;
            $sumMax += $max;
            $rows[] = [
                'no' => count($rows) + 1,
                'subject' => $rule->name,
                'coursework' => $cw === null ? '' : $this->cell($cw),
                'exam' => $ex === null ? '' : $this->cell($ex),
                'total' => $this->fmt($total),
                'max' => $this->fmt($max),
                'grade' => $special ?? $this->grade($snapshot->policy, $total, $max),
            ];
            $rows[array_key_last($rows)]['follow_up'] = $rows[array_key_last($rows)]['grade'] === self::FOLLOW_UP;
        }

        $card['show_coursework'] = $anyCoursework;
        $card['show_exam'] = $anyExam;
        $card['show_total'] = $anyCoursework && $anyExam;
        $card['row_height'] = self::rowHeight(count($rows));
        // the totals row: label, then the maximum, then blank cells under the coursework and exam columns, then the sum under the
        // total column (with no total column the single mark column holds the sum, so nothing is left blank)
        $card['gap_span'] = $card['show_total'] ? 2 : 0;

        return [
            'applicable' => $rows !== [] || $missing !== [],
            'rows' => $rows,
            'missing' => $missing,
            'not_listed' => $notListed,
            'totals' => [
                'mark' => $this->fmt($sum),
                'max' => $this->fmt($sumMax),
                'percentage' => $sumMax > 0 ? (string) (int) round($sum * 100 / $sumMax) : '',
            ],
            'card' => $card,
        ];
    }

    /**
     * True when a sheet of one of these periods is approved (so readable) but holds no active row for the student: the student
     * was enrolled after the approval. Headquarters returns the sheet (SheetStateMachine::returnToBranch), then the branch adds the student (SheetFactory::syncRoster).
     *
     * @param  string[]  $periods
     */
    private function approvedWithoutStudent(StudentEnrollment $enrollment, int $subjectId, array $periods): bool
    {
        return MarkSheet::withoutGlobalScopes()
            ->where('branch_id', $enrollment->branch_id)->where('academic_year_id', $enrollment->academic_year_id)
            ->where('study_level_id', $enrollment->study_year_id)->where('subject_id', $subjectId)
            ->whereIn('period_key', $periods)->where('round', 'FIRST')->whereNull('import_voided_at')
            ->where(fn ($q) => $q->where('status', MarkSheet::STATUS_CENTRAL_APPROVED)
                ->orWhere(fn ($q) => $q->where('status', MarkSheet::STATUS_BRANCH_APPROVED)->where('requires_central', false)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('marks')->whereColumn('marks.mark_sheet_id', 'mark_sheets.id')
                ->where('marks.enrollment_id', $enrollment->id)->where('marks.roster_state', Mark::ROSTER_ACTIVE))
            ->exists();
    }

    /** The grade of one subject; under half of the mark (or in the failing band) it is a call for follow-up, never «راسب». */
    private function grade(\App\Domain\Rules\Snapshot\YearPolicy $policy, int $total, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        // rounded the way the rule engine rounds a subject total, so 49.5 of 100 reads as 50 here too
        $total = Rounding::toWholeMarks($total, $policy->roundingMode);
        if ($total * 2 < $max) {
            return self::FOLLOW_UP;
        }
        $band = BandResolver::resolve($policy, $total, $max);
        if ($band === null) {
            return '';
        }

        return $band->key === 'FAIL' || $band->fromBp === 0 ? self::FOLLOW_UP : $band->label;
    }

    /** The grade of a sum of subjects, by the bands of the year. */
    public function overallGrade(int $yearId, float $mark, float $max): string
    {
        try {
            return $this->grade($this->rules->effectiveFor($yearId)->policy, $this->hundredths($mark), $this->hundredths($max));
        } catch (NoEffectiveRuleSet) {
            return '';
        }
    }

    /** The maximum the cell was entered against (frozen on the cell); the rule answers for a cell that predates the frozen limit. */
    private function cap(array $cell, SubjectRuleSnapshot $rule, string $term, string $field): int
    {
        if ($cell['max_value'] !== null) {
            return $this->hundredths($cell['max_value']);
        }
        foreach ($rule->terms as $t) {
            if ($t->key === $term) {
                if ($field === 'exam') {
                    return (int) ($t->maxExam ?? 0);
                }

                return (int) ($t->maxCoursework ?? ($t->kind === TermRule::KIND_PERIOD ? ($rule->maxPeriod ?? $rule->maxCoursework) : 0));
            }
        }

        return 0;
    }

    private function hundredths(?float $value): int
    {
        return $value === null ? 0 : (int) round($value * 100);
    }

    private function cell(array $cell): string
    {
        return self::LABELS[$cell['status']] ?? $this->fmt($this->hundredths($cell['value']));
    }

    /** A mark without trailing zeros: 12.00 reads 12 and 12.50 reads 12.5; a parent has no use for the fraction digits. */
    private function fmt(int $h): string
    {
        return rtrim(rtrim(number_format($h / 100, 2, '.', ''), '0'), '.');
    }
}
