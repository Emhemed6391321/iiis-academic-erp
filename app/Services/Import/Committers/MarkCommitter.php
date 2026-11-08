<?php

namespace App\Services\Import\Committers;

use App\Models\Import\ImportBatch;
use App\Services\Import\RowValidator;
use Illuminate\Support\Facades\DB;

/**
 * Marks phase. A staged mark row carries a coursework and an exam mark; each becomes one `marks` row in a locked,
 * centrally approved IMPORT sheet (branch x year x level x subject x period x round), found or created by key. Raw values
 * only (no total, percentage or result), bulk inserted, never through MarkWriter. The absence flag of the old file is kept in
 * the staged row for reference ONLY: it never decides an entry status (client decision H-3). A sheet that already exists and
 * was NOT imported (a live entry sheet) is never written into: the row fails and is reported.
 *
 * import_row_id is unique per live row, so only the first mark of a staged row carries it; the second mark is protected
 * by the (sheet, enrollment) unique key and is created in the same savepoint as the first.
 */
class MarkCommitter extends Committer
{
    /** level order => term => [coursework period, exam period]; level 3 collects its exam in DIPLOMA_FINAL. */
    public static function periods(int $levelOrder, string $term): array
    {
        $second = in_array($term, ['S2', 'ANNUAL'], true);
        if ($levelOrder === 3) {
            return [$second ? 'P2_COURSEWORK' : 'P1_COURSEWORK', 'DIPLOMA_FINAL'];
        }

        return $second ? ['S2_COURSEWORK', 'S2_EXAM'] : ['S1_COURSEWORK', 'S1_EXAM'];
    }

    private const COMPONENTS = [
        'S1_COURSEWORK' => 'COURSEWORK', 'S2_COURSEWORK' => 'COURSEWORK', 'S1_EXAM' => 'EXAM', 'S2_EXAM' => 'EXAM',
        'P1_COURSEWORK' => 'PERIOD', 'P2_COURSEWORK' => 'PERIOD', 'DIPLOMA_FINAL' => 'DIPLOMA_EXAM',
    ];

    /** @var array<string, int> sheet key => id (this run) */
    private array $sheets = [];

    public function commit(ImportBatch $batch, array $rows): array
    {
        $out = $this->result();
        $this->sheets = []; // a rolled-back chunk must not leave sheet ids behind
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $existing = $this->existing('marks', $ids);

        $keys = [];
        foreach ($rows as $row) {
            $keys[] = (string) ((json_decode((string) $row->raw_json, true) ?: [])['student_key'] ?? '');
        }
        $people = $this->lookups->studentsByKey(array_values(array_unique(array_filter($keys))));

        // 1. resolve every row to its enrollment, subject and the marks it yields
        $plans = [];
        foreach ($rows as $row) {
            if (isset($existing[$row->id])) {
                $out['live'][(int) $row->id] = $existing[$row->id];

                continue;
            }
            $plan = $this->plan($row, $people);
            if (is_string($plan)) {
                $out['failed'][(int) $row->id] = $plan;
            } else {
                $plans[(int) $row->id] = $plan;
            }
        }

        // 2. sheets (find or create), then the marks
        $records = [];
        $second = [];
        $now = now()->toDateTimeString();
        foreach ($plans as $rowId => $plan) {
            $made = [];
            foreach ($plan['cells'] as $cell) {
                $sheetId = $this->sheet($batch, $plan, $cell['period']);
                if (is_string($sheetId)) {
                    $out['failed'][$rowId] = $sheetId;
                    $made = [];

                    break;
                }
                if (DB::table('marks')->where('mark_sheet_id', $sheetId)->where('enrollment_id', $plan['enrollment_id'])->exists()) {
                    $out['failed'][$rowId] = 'للقيد درجة مرصودة في الكشف نفسه؛ لا تُستورد درجة مكررة.';
                    $made = [];

                    break;
                }
                $made[] = [
                    'mark_sheet_id' => $sheetId, 'enrollment_id' => $plan['enrollment_id'], 'branch_id' => $plan['branch_id'], 'raw_value' => $cell['value'], 'entry_status' => 'VALUE',
                    'is_required' => 1, 'max_value' => null, 'min_value' => null, 'roster_state' => 'ACTIVE', 'unlock_request_id' => null, 'version' => 1,
                    'import_batch_id' => $batch->id, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($made === []) {
                if (! isset($out['failed'][$rowId])) {
                    $out['live'][$rowId] = null; // an empty row: nothing to store
                }

                continue;
            }
            $made[0]['import_row_id'] = $rowId;
            $records[$rowId] = $made[0];
            if (isset($made[1])) {
                $second[$rowId] = $made[1] + ['import_row_id' => null];
            }
        }

        // mixed first/second marks go together per row so a conflict fails the whole row
        $failedNow = $this->insertPairs($records, $second);
        $out['failed'] += $failedNow;
        $created = $this->existing('marks', array_keys($records));
        foreach ($records as $rowId => $_) {
            if (isset($created[$rowId])) {
                $out['live'][$rowId] = $created[$rowId];
                $out['created'][] = $created[$rowId];
                if (isset($second[$rowId])) {
                    $out['created'][] = (int) DB::table('marks')->where('mark_sheet_id', $second[$rowId]['mark_sheet_id'])->where('enrollment_id', $second[$rowId]['enrollment_id'])->value('id');
                }
            }
        }
        foreach ($rows as $_) {
            $this->afterRow($batch, 'marks');
        }

        return $out;
    }

    /** @return array<int, string> rowId => failure */
    private function insertPairs(array $records, array $second): array
    {
        $failed = [];
        if ($records === []) {
            return $failed;
        }
        $all = [];
        foreach ($records as $rowId => $rec) {
            $all[] = $rec;
            if (isset($second[$rowId])) {
                $all[] = $second[$rowId];
            }
        }
        $columns = max(1, count($all[0]));
        $per = max(1, intdiv((int) config('import.max_sql_variables', 30000), $columns));
        try {
            DB::transaction(function () use ($all, $per) {
                foreach (array_chunk($all, $per) as $part) {
                    DB::table('marks')->insert($part);
                }
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            foreach ($records as $rowId => $rec) {
                try {
                    DB::transaction(function () use ($rec, $second, $rowId) {
                        DB::table('marks')->insert($rec);
                        if (isset($second[$rowId])) {
                            DB::table('marks')->insert($second[$rowId]);
                        }
                    });
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    $failed[$rowId] = $this->conflictMessage($e);
                }
            }
        }

        return $failed;
    }

    /**
     * @param  array<string, int[]>  $people
     * @return array{enrollment_id: int, branch_id: int, year_id: int, level_id: int, subject_id: int, round: string, cells: array<int, array{period: string, value: string}>}|string
     */
    private function plan(object $row, array $people): array|string
    {
        $v = json_decode((string) $row->raw_json, true) ?: [];
        $studentIds = $people[(string) ($v['student_key'] ?? '')] ?? [];
        if (count($studentIds) !== 1) {
            return count($studentIds) === 0 ? 'الطالب غير موجود في النظام (نفّذ دفعة الطلبة والقيود أولاً).' : 'هوية الطالب تشير إلى أكثر من طالب.';
        }
        $start = RowValidator::parseYear((string) ($v['academic_year'] ?? ''));
        $yearId = $start === null ? null : $this->lookups->yearId($start);
        $order = (int) ($v['study_level'] ?? 0);
        $levelId = $this->lookups->levelId($order);
        if ($yearId === null || $levelId === null) {
            return 'العام أو المستوى لا يقابل شيئاً في النظام.';
        }
        $enrollment = DB::table('student_enrollments')->where('student_id', $studentIds[0])->where('academic_year_id', $yearId)->whereNull('voided_at')->whereNull('import_voided_at')->first(['id', 'branch_id', 'study_year_id']);
        if ($enrollment === null) {
            return 'لا قيد للطالب في هذا العام في النظام (نفّذ دفعة القيود أولاً).';
        }
        if ((int) $enrollment->study_year_id !== $levelId) {
            return 'مستوى الدرجة لا يطابق مستوى قيد الطالب في هذا العام.';
        }
        $subjectId = $this->lookups->subjectId((string) ($v['subject_code'] ?? ''), (string) ($v['subject_name_historical'] ?? ''), $yearId);
        if ($subjectId === null) {
            return 'المقرر لا يقابل مقرراً في الكتالوج.';
        }
        $round = (string) (config('import.rounds')[(string) ($v['round'] ?? '')] ?? strtoupper((string) ($v['round'] ?? '')));
        [$cwPeriod, $examPeriod] = self::periods($order, strtoupper((string) ($v['term'] ?? 'S1')));

        $cells = [];
        foreach ([[$cwPeriod, 'coursework_mark'], [$examPeriod, 'exam_mark']] as [$period, $col]) {
            $h = RowValidator::hundredths((string) ($v[$col] ?? ''));
            if (($v[$col] ?? '') !== '' && $h !== null) {
                $cells[] = ['period' => $period, 'value' => sprintf('%d.%02d', intdiv($h, 100), $h % 100)];
            }
        }

        return ['enrollment_id' => (int) $enrollment->id, 'branch_id' => (int) $enrollment->branch_id, 'year_id' => $yearId, 'level_id' => $levelId, 'subject_id' => $subjectId, 'round' => $round, 'cells' => $cells];
    }

    /** @return int|string sheet id, or a failure message */
    private function sheet(ImportBatch $batch, array $plan, string $period): int|string
    {
        $key = implode('|', [$plan['branch_id'], $plan['year_id'], $plan['level_id'], $plan['subject_id'], $period, $plan['round']]);
        if (isset($this->sheets[$key])) {
            return $this->sheets[$key];
        }
        $found = DB::table('mark_sheets')->where('branch_id', $plan['branch_id'])->where('academic_year_id', $plan['year_id'])->where('study_level_id', $plan['level_id'])
            ->where('subject_id', $plan['subject_id'])->where('period_key', $period)->where('round', $plan['round'])->first(['id', 'source']);
        if ($found !== null) {
            if ($found->source !== 'IMPORT') {
                return 'يوجد كشف درجات مرصود في النظام لهذا المقرر والفترة والدور؛ لا يُكتب فيه ولا يُعدَّل.';
            }

            return $this->sheets[$key] = (int) $found->id;
        }
        $now = now()->toDateTimeString();
        $id = DB::table('mark_sheets')->insertGetId([
            'branch_id' => $plan['branch_id'], 'academic_year_id' => $plan['year_id'], 'study_level_id' => $plan['level_id'], 'subject_id' => $plan['subject_id'],
            'period_key' => $period, 'operational_window_id' => null, 'source' => 'IMPORT', 'round' => $plan['round'], 'component' => self::COMPONENTS[$period],
            'rule_set_version_id' => null, 'requires_central' => 0, 'status' => 'central_approved', 'central_approved_by' => null, 'central_approved_at' => $now,
            'reapproval' => 0, 'version' => 1, 'import_batch_id' => $batch->id, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $this->sheets[$key] = $id;
    }
}
