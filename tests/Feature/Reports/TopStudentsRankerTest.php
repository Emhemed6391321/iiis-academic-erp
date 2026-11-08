<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\TopStudentsRanker;
use PHPUnit\Framework\TestCase;

/** T031: pure ranking rules (client decision C-2: dense by default). */
class TopStudentsRankerTest extends TestCase
{
    /** @return list<array{id: int, percentage: float, exam_total: float}> */
    private function rows(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $i => [$pct, $exam]) {
            $out[] = ['id' => $i + 1, 'percentage' => $pct, 'exam_total' => $exam];
        }

        return $out;
    }

    public function test_dense_ranking_is_1_2_2_3_and_all_ties_at_the_cut_off_are_listed(): void
    {
        $rows = $this->rows([[90, 80], [85, 70], [85, 70], [80, 60], [75, 50], [75, 50]]);

        $this->assertSame([1, 2, 2, 3], array_column(TopStudentsRanker::rank($rows, 3, 'DENSE'), 'rank'), 'N=3 keeps ranks <= 3');
        $this->assertSame([1, 2, 2, 3, 4, 4], array_column(TopStudentsRanker::rank($rows, 4, 'DENSE'), 'rank'), 'both rank-4 ties are listed');
    }

    public function test_the_list_may_exceed_n_when_ties_sit_on_the_cut_off(): void
    {
        $rows = $this->rows([[90, 80], [85, 70], [85, 70], [85, 70]]);

        $this->assertCount(4, TopStudentsRanker::rank($rows, 2, 'DENSE'));
        $this->assertSame([1, 2, 2, 2], array_column(TopStudentsRanker::rank($rows, 2, 'DENSE'), 'rank'));
    }

    public function test_competition_ranking_is_1_2_2_4(): void
    {
        $rows = $this->rows([[90, 80], [85, 70], [85, 70], [80, 60]]);

        $this->assertSame([1, 2, 2, 4], array_column(TopStudentsRanker::rank($rows, 4, 'COMPETITION'), 'rank'));
        $this->assertCount(3, TopStudentsRanker::rank($rows, 3, 'COMPETITION'), 'rank 4 is outside N=3');
    }

    public function test_exact_n_cuts_at_n_whatever_the_ties(): void
    {
        $rows = $this->rows([[90, 80], [85, 70], [85, 70], [85, 70]]);

        $this->assertCount(2, TopStudentsRanker::rank($rows, 2, 'EXACT_N'));
    }

    public function test_order_is_percentage_desc_then_exam_total_desc_then_id(): void
    {
        $rows = $this->rows([[85, 60], [85, 90], [95, 10]]);

        $ranked = TopStudentsRanker::rank($rows, 3, 'DENSE');

        $this->assertSame([3, 2, 1], array_column($ranked, 'id'));
        $this->assertSame([1, 2, 3], array_column($ranked, 'rank'), 'same percentage but a different exam total is NOT a tie');
    }

    public function test_the_stored_percentage_is_used_without_re_rounding(): void
    {
        $rows = $this->rows([[84.996, 50], [84.994, 50]]);

        $ranked = TopStudentsRanker::rank($rows, 2, 'DENSE');

        $this->assertSame([84.996, 84.994], array_column($ranked, 'percentage'));
        $this->assertSame([1, 2], array_column($ranked, 'rank'));
    }

    public function test_empty_input_and_zero_n(): void
    {
        $this->assertSame([], TopStudentsRanker::rank([], 10, 'DENSE'));
        $this->assertSame([], TopStudentsRanker::rank($this->rows([[90, 1]]), 0, 'DENSE'));
    }
}
