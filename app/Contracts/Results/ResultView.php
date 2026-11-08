<?php

namespace App\Contracts\Results;

/** A centrally approved result with its subject lines, as printed on an official document (feature 006). */
final readonly class ResultView
{
    /**
     * @param  array<int, array<string, mixed>>  $subjects  subject_results rows (subject id, outcome, detail)
     * @param  array<string, mixed>  $totals  stored totals of the level as the engine decided them (total_mark, total_max in hundredths,
     *                                         both over the counted subjects); documents print them and never add up marks themselves
     */
    public function __construct(
        public ResultRow $row,
        public array $subjects,
        public ?int $ruleSetVersionId,
        public ?int $releaseId,
        public string $outcome,
        public array $totals = [],
    ) {}
}
