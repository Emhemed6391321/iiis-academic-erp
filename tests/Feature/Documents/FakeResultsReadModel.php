<?php

namespace Tests\Feature\Documents;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Contracts\Results\ResultView;
use App\Exceptions\Results\ResultsException;

/** Feeds the documents tests with ready-made approved results so no document test depends on the rule engine. */
class FakeResultsReadModel implements ResultsReadModel
{
    /** @var array<string, ResultView> */
    public array $views = [];

    /** @var string[] */
    public array $approved = [];

    public int $calls = 0;

    public function put(int $enrollmentId, string $round, ResultView $view, bool $approved = true): void
    {
        $this->views[$enrollmentId . '|' . $round] = $view;
        if ($approved) {
            $this->approved[] = $enrollmentId . '|' . $round;
        }
    }

    public function centralApproved(int $enrollmentId, string $round): bool
    {
        return in_array($enrollmentId . '|' . $round, $this->approved, true);
    }

    public function forDocument(int $enrollmentId, string $round): ResultView
    {
        $this->calls++;
        if (! $this->centralApproved($enrollmentId, $round)) {
            throw ResultsException::notApproved();
        }

        return $this->views[$enrollmentId . '|' . $round] ?? throw ResultsException::notApproved(); // approved round, no result of this student
    }

    public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable
    {
        return [];
    }

    public function totalsOf(int $enrollmentId, string $round): array
    {
        return [];
    }

    public function subjectRows(int $enrollmentId, string $round): iterable
    {
        return $this->views[$enrollmentId . '|' . $round]->subjects ?? [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $subjects  detail arrays (name, max, min, mark, coursework, exam, status, first_round_exam?)
     */
    public static function view(int $enrollmentId, int $yearId, int $branchId, array $subjects, array $opts = []): ResultView
    {
        $row = new ResultRow(
            enrollment_id: $enrollmentId, academic_year_id: $yearId, branch_id: $branchId, study_level_id: 1, round: $opts['round'] ?? 'FIRST',
            gender: 'MALE', enrollment_type: $opts['type'] ?? 'REGULAR', is_blind: false, percentage: $opts['percentage'] ?? 71.25, exam_total: null,
            band_code: $opts['band'] ?? 'GOOD', stat_outcome: 'PASSED', approval_state: 'APPROVED', source: 'COMPUTED', updated_at: now(),
        );
        $lines = [];
        foreach ($subjects as $i => $detail) {
            $lines[] = ['subject_id' => $i + 1, 'outcome' => $detail['outcome'] ?? 'PASS', 'state' => 'APPROVED', 'source' => 'COMPUTED', 'detail' => $detail,
                'first_round_exam' => $detail['first_round_exam'] ?? null, 'rule_set_version_id' => 1];
        }

        return new ResultView($row, $lines, 1, 1, $opts['outcome'] ?? 'PROMOTED', $opts['totals'] ?? ['total_mark' => 0, 'total_max' => 0]);
    }
}
