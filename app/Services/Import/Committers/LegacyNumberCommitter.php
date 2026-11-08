<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;

/**
 * Legacy phase: the permanent old study number (text, leading zeros kept) of every student row that reached its student.
 * A student may hold several numbers; the same (student, number) pair is stored once; nothing is ever replaced.
 */
class LegacyNumberCommitter extends Committer
{
    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $existing = $this->existing('legacy_study_numbers', $ids);
        $now = now()->toDateTimeString();

        $records = [];
        $seen = []; // student|number inside this chunk
        foreach ($rows as $row) {
            $number = trim((string) ((json_decode((string) $row->raw_json, true) ?: [])['legacy_study_number'] ?? ''));
            if ($number === '' || isset($existing[$row->id]) || $row->live_id === null) {
                $out['live'][(int) $row->id] = $existing[$row->id] ?? null;

                continue;
            }
            $key = $row->live_id . '|' . $number;
            $holds = isset($seen[$key]) || DB::table('legacy_study_numbers')->where('student_id', $row->live_id)->where('number', $number)->exists();
            if ($holds) {
                $out['live'][(int) $row->id] = null; // the student already holds this number
                continue;
            }
            $seen[$key] = true;
            $len = strlen($number);
            $records[(int) $row->id] = [
                'student_id' => (int) $row->live_id, 'number' => $number, 'format' => preg_match('/^\d+$/', $number) === 1 && in_array($len, [8, 9], true) ? (string) $len : 'other',
                'source' => 'import', 'first_seen_year_id' => null, 'import_batch_id' => $batch->id, 'import_row_id' => (int) $row->id, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $out['failed'] += $this->insertRecords('legacy_study_numbers', $records);
        $created = $this->existing('legacy_study_numbers', array_keys($records));
        foreach ($records as $rowId => $_) {
            if (isset($created[$rowId])) {
                $out['live'][$rowId] = $created[$rowId];
                $out['created'][] = $created[$rowId];
            }
        }
        foreach ($rows as $_) {
            $this->afterRow($batch, 'legacy');
        }

        return $out;
    }
}
