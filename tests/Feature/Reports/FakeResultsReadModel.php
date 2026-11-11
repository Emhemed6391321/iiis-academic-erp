<?php

namespace Tests\Feature\Reports;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Contracts\Results\ResultView;
use RuntimeException;

/** In-memory ResultsReadModel for the aggregate builder tests: the builder must work from this contract alone. */
final class FakeResultsReadModel implements ResultsReadModel
{
    public int $subjectCalls = 0;

    /**
     * @param  ResultRow[]  $rows
     * @param  array<int, array<int, array<string, mixed>>>  $subjects  enrollment id => subject lines
     */
    public function __construct(public array $rows = [], public array $subjects = []) {}

    public static function row(int $enrollmentId, int $year, int $branch, int $level, array $o = []): ResultRow
    {
        return new ResultRow(
            enrollment_id: $enrollmentId, academic_year_id: $year, branch_id: $branch, study_level_id: $level, round: $o['round'] ?? 'FIRST',
            gender: $o['gender'] ?? 'MALE', enrollment_type: $o['type'] ?? 'REGULAR', is_blind: $o['blind'] ?? false,
            percentage: array_key_exists('pct', $o) ? $o['pct'] : 70.0, exam_total: $o['exam_total'] ?? 100.0, band_code: array_key_exists('band', $o) ? $o['band'] : 'GOOD',
            stat_outcome: $o['stat'] ?? 'PASSED', approval_state: $o['approval'] ?? 'APPROVED', source: $o['source'] ?? 'COMPUTED',
            updated_at: $o['updated_at'] ?? '2031-10-01 10:00:00',
        );
    }

    public function centralApproved(int $enrollmentId, string $round): bool
    {
        throw new RuntimeException('not used by reports');
    }

    public function forDocument(int $enrollmentId, string $round): ResultView
    {
        throw new RuntimeException('not used by reports');
    }

    public function slice(int $yearId, ?int $branchId, ?int $levelId, string $round): iterable
    {
        foreach ($this->rows as $r) {
            if ($r->academic_year_id === $yearId && ($branchId === null || $r->branch_id === $branchId)
                && ($levelId === null || $r->study_level_id === $levelId) && $r->round === $round) {
                yield $r;
            }
        }
    }

    public function totalsOf(int $enrollmentId, string $round): array
    {
        return [];
    }

    public function subjectRows(int $enrollmentId, string $round): iterable
    {
        $this->subjectCalls++;

        return $this->subjects[$enrollmentId] ?? [];
    }
}
