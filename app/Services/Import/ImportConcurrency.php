<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;

/** FR-016: two batches that are past approval must not both be about to write to the same student. */
class ImportConcurrency
{
    /** Statuses in which a batch still has live writes ahead of it. */
    public const OPEN = ['approved', 'executing', 'failed'];

    /**
     * Students this batch links to that another open batch also links to.
     *
     * @return int[]
     */
    public function busyStudents(ImportBatch $batch): array
    {
        $mine = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('planned_action', 'link')->whereNotNull('matched_student_id')
            ->whereIn('status', ['valid', 'failed'])->pluck('matched_student_id')->map(fn ($v) => (int) $v)->unique()->values()->all();

        return $this->busyAmong($batch->id, $mine);
    }

    /**
     * @param  int[]  $studentIds
     * @return int[]
     */
    public function busyAmong(int $exceptBatchId, array $studentIds): array
    {
        $busy = [];
        foreach (array_chunk($studentIds, 500) as $part) {
            $found = DB::table('import_rows as r')->join('import_batches as b', 'b.id', '=', 'r.import_batch_id')
                ->where('b.id', '!=', $exceptBatchId)->whereIn('b.status', self::OPEN)
                ->where('r.planned_action', 'link')->whereIn('r.status', ['valid', 'failed'])->whereIn('r.matched_student_id', $part)
                ->pluck('r.matched_student_id');
            foreach ($found as $id) {
                $busy[(int) $id] = true;
            }
        }

        return array_keys($busy);
    }
}
