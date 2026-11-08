<?php

namespace App\Services\Reports;

/**
 * Pure ranking of the top students of one level (no database, portable). Order: stored percentage desc, then exam total desc, then
 * id (stable). Two students tie when BOTH values are equal. The stored percentage is used as is: no re-rounding here.
 *
 *   DENSE       1,2,2,3  (default, client decision C-2): everybody with rank <= N is listed, so the list may exceed N on a tie.
 *   COMPETITION 1,2,2,4  : everybody with rank <= N is listed.
 *   EXACT_N     the first N rows only (ties at the cut-off are cut); ranks follow the competition style.
 */
final class TopStudentsRanker
{
    public const MODES = ['DENSE', 'COMPETITION', 'EXACT_N'];

    /**
     * @param  list<array{id: int, percentage: float|int|null, exam_total: float|int|null}>  $rows
     * @return list<array{id: int, percentage: float|int|null, exam_total: float|int|null, rank: int}>
     */
    public static function rank(array $rows, int $n, string $mode = 'DENSE'): array
    {
        if ($n <= 0 || $rows === []) {
            return [];
        }
        usort($rows, fn (array $a, array $b) => [-1 * (float) ($a['percentage'] ?? 0), -1 * (float) ($a['exam_total'] ?? 0), $a['id']]
            <=> [-1 * (float) ($b['percentage'] ?? 0), -1 * (float) ($b['exam_total'] ?? 0), $b['id']]);

        $mode = in_array($mode, self::MODES, true) ? $mode : 'DENSE';
        $out = [];
        $dense = 0;
        $competition = 0;
        $previous = null;
        foreach ($rows as $position => $row) {
            $key = [(string) (float) ($row['percentage'] ?? 0), (string) (float) ($row['exam_total'] ?? 0)];
            if ($previous === null || $key !== $previous) {
                $dense++;
                $competition = $position + 1;
            }
            $previous = $key;
            $rank = $mode === 'DENSE' ? $dense : $competition;

            if ($mode === 'EXACT_N' ? $position >= $n : $rank > $n) {
                break;
            }
            $out[] = $row + ['rank' => $rank];
            $out[count($out) - 1]['rank'] = $rank;
        }

        return $out;
    }
}
