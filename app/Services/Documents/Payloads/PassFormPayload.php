<?php

namespace App\Services\Documents\Payloads;

use App\Contracts\Results\ResultsReadModel;
use App\Contracts\Results\ResultView;
use App\Domain\Rules\Support\Decimal;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\Results\ResultLabels;

/**
 * The result part of the pass forms (US1). It only maps what feature 005 already decided: rows, totals, percentage, band and the
 * general result come from ResultsReadModel::forDocument and are formatted for print (hundredths -> "51.80", a whole number -> "80"); nothing is added up,
 * compared or re-graded here (SC-007, FR-008, FR-013).
 */
class PassFormPayload
{
    public function __construct(private readonly ResultsReadModel $results, private readonly RuleSetResolver $rules) {}

    /**
     * @param  array<string, mixed>  $config  template config (visible_columns, unit_word)
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, mixed>, columns: string[]}
     */
    public function build(int $enrollmentId, string $round, string $enrollmentType, array $config): array
    {
        $view = $this->results->forDocument($enrollmentId, $round);
        $columns = $this->columns((array) ($config['visible_columns'] ?? []), $enrollmentType);

        $rows = [];
        foreach ($view->subjects as $i => $line) {
            $rows[] = $this->row($i + 1, $line, $round);
        }

        return ['rows' => $rows, 'totals' => $this->totals($view), 'columns' => $columns];
    }

    /** Coursework is a column of regular students only (FR-010). */
    private function columns(array $visible, string $enrollmentType): array
    {
        $visible = $visible === [] ? ['no', 'subject', 'max', 'min', 'coursework', 'round1', 'round2', 'total'] : $visible;

        return array_values(array_filter($visible, fn (string $c) => ! ($c === 'coursework' && $enrollmentType === 'INTISAB')));
    }

    /** @param  array<string, mixed>  $line */
    private function row(int $no, array $line, string $round): array
    {
        $d = (array) ($line['detail'] ?? []);
        $first = $line['first_round_exam'] ?? null;
        $exam = $this->fmt($d['exam'] ?? null);
        // in a later round only the re-sat subjects carry a first-round exam; the marks of the others are still first-round marks
        $resat = $round !== 'FIRST' && $first !== null;
        // an absent or cheating student holds a zero in the first round: the word is printed, there is no mark to exclude
        $noMark = match (true) {
            ! empty($first['absence']) => 'غائب',
            ! empty($first['cheating']) => 'غش',
            default => null,
        };

        return [
            'no' => $no,
            'subject' => (string) ($d['name'] ?? ''),
            'max' => $this->fmt($d['max'] ?? null),
            'min' => $this->fmt($d['min'] ?? null),
            'coursework' => $this->fmt($d['coursework'] ?? null),
            // M-13: after a re-sit the first-round exam is shown, marked as excluded; it never enters the total
            'round1' => $resat ? ($noMark ?? $this->fmt($first['value'] ?? null)) : $exam,
            'round1_excluded' => $resat && $noMark === null,
            'round2' => $resat ? $exam : '',
            'total' => $this->fmt($d['mark'] ?? null),
            'status' => ResultLabels::subjectOutcome($line['outcome'] ?? null),
        ];
    }

    /** @return array<string, string> */
    private function totals(ResultView $view): array
    {
        $row = $view->row;
        $result = ResultLabels::outcome($view->outcome);

        return [
            'mark' => $this->fmt($view->totals['total_mark'] ?? null),
            'max' => $this->fmt($view->totals['total_max'] ?? null),
            'min' => $this->fmt(array_sum(array_map(fn ($line) => (int) ($line['detail']['min'] ?? 0), $view->subjects))), // the pass marks of the rules, not a result
            'percentage' => $row->percentage === null ? '' : number_format($row->percentage, Decimal::FRACTION_DIGITS, '.', ''),
            'band' => $this->bandLabel($row->academic_year_id, $row->band_code),
            'result' => $result === '-' ? '' : $result,
        ];
    }

    private function fmt(mixed $hundredths): string
    {
        return $hundredths === null ? '' : preg_replace('/\.00$/', '', Decimal::format((int) $hundredths)); // a whole mark prints as "80", like the sheets
    }

    /** The label the year's rule set gives the band; an unknown band prints nothing rather than its code. */
    private function bandLabel(int $yearId, ?string $key): string
    {
        if ($key === null || $key === '') {
            return '';
        }
        try {
            foreach ($this->rules->effectiveFor($yearId)->policy->gradeBands as $band) {
                if ($band->key === $key) {
                    return $band->label;
                }
            }
        } catch (NoEffectiveRuleSet) {
        }

        return '';
    }
}
