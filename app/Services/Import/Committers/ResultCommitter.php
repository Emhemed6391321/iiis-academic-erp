<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use App\Models\Results\EnrollmentResult;
use App\Services\Academic\SubjectNameNormalizer;
use App\Services\Import\RowValidator;
use Illuminate\Support\Facades\DB;

/**
 * Results phase: the official result of a historical year is stored AS ISSUED (enrollment_results, round FINAL,
 * source IMPORTED_OFFICIAL, no rule set). It is never recomputed or replaced here; the parallel comparison (a later
 * story) writes only import_discrepancies. A result text the system cannot map to an outcome is reported, not guessed.
 */
class ResultCommitter extends Committer
{
    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $existing = $this->existing('enrollment_results', $ids);
        $now = now()->toDateTimeString();

        $enrollments = [];
        foreach (array_chunk(array_filter(array_map(fn ($r) => $r->live_id, $rows)), 500) as $part) {
            foreach (DB::table('student_enrollments')->whereIn('id', $part)->get(['id', 'branch_id', 'academic_year_id', 'study_year_id']) as $e) {
                $enrollments[(int) $e->id] = $e;
            }
        }
        $records = [];
        foreach ($rows as $row) {
            $v = json_decode((string) $row->raw_json, true) ?: [];
            $text = trim((string) ($v['official_result'] ?? ''));
            if ($text === '' || isset($existing[$row->id]) || $row->live_id === null || ! isset($enrollments[(int) $row->live_id])) {
                continue;
            }
            $e = $enrollments[(int) $row->live_id];
            $outcome = self::outcome($text, $this->lookups->levelOrder((int) $e->study_year_id));
            if ($outcome === null) {
                $out['notes'][(int) $row->id] = ['W_RESULT_UNMAPPED', "النتيجة الرسمية «{$text}» لا تقابل حالة معروفة في النظام فلم تُخزَّن كنتيجة؛ تبقى في ملف الدفعة."];

                continue;
            }
            if (DB::table('enrollment_results')->where('enrollment_id', $e->id)->where('round', EnrollmentResult::ROUND_FINAL)->exists()) {
                $out['notes'][(int) $row->id] = ['W_RESULT_UNMAPPED', 'للقيد نتيجة نهائية مخزّنة مسبقاً؛ لم تُستبدل.'];

                continue;
            }
            $pct = RowValidator::hundredths((string) ($v['official_percentage'] ?? ''));
            $records[(int) $row->id] = [
                'branch_id' => $e->branch_id, 'academic_year_id' => $e->academic_year_id, 'enrollment_id' => $e->id, 'round' => EnrollmentResult::ROUND_FINAL,
                'rule_set_version_id' => null, 'engine_version' => null, 'inputs_hash' => null, 'source' => EnrollmentResult::SOURCE_IMPORTED_OFFICIAL,
                'state' => EnrollmentResult::STATE_APPROVED, 'outcome' => $outcome, 'unexcused_absences' => 0,
                'percentage' => $pct === null ? null : sprintf('%d.%02d', intdiv($pct, 100), $pct % 100),
                'detail' => json_encode(['official_result_text' => $text, 'official_total' => ($v['official_total'] ?? '') !== '' ? (string) $v['official_total'] : null, 'imported_batch' => $batch->public_no], JSON_UNESCAPED_UNICODE),
                'computed_at' => $now, 'import_batch_id' => $batch->id, 'import_row_id' => (int) $row->id, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $out['failed'] += $this->insertRecords('enrollment_results', $records);
        $created = $this->existing('enrollment_results', array_keys($records));
        foreach ($records as $rowId => $_) {
            if (isset($created[$rowId])) {
                $out['live'][$rowId] = $created[$rowId];
                $out['created'][] = $created[$rowId];
            }
        }
        foreach ($rows as $_) {
            $this->afterRow($batch, 'results');
        }

        return $out;
    }

    /** The outcome vocabulary of 005 for an official result text, or null when it is not recognisable. */
    public static function outcome(string $text, ?int $levelOrder): ?string
    {
        $upper = strtoupper(trim($text));
        if (in_array($upper, EnrollmentResult::OUTCOMES, true)) {
            return $upper;
        }
        $t = SubjectNameNormalizer::normalize($text);
        return match (true) {
            str_contains($t, 'راسب') => EnrollmentResult::OUTCOME_FAILED,
            str_contains($t, 'دور ثان') => EnrollmentResult::OUTCOME_SECOND_ROUND,
            str_contains($t, 'معيد') || str_contains($t, 'اعاده') => EnrollmentResult::OUTCOME_REPEAT,
            str_contains($t, 'خريج') || str_contains($t, 'متخرج') => EnrollmentResult::OUTCOME_GRADUATED,
            str_contains($t, 'ناجح') || str_contains($t, 'نجح') || str_contains($t, 'منقول') || str_contains($t, 'ينقل') => $levelOrder === 3 ? EnrollmentResult::OUTCOME_GRADUATED : EnrollmentResult::OUTCOME_PROMOTED,
            default => null,
        };
    }
}
