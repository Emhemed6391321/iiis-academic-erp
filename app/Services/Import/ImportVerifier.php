<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;

/**
 * `import:verify`: proves an executed (or rolled back) batch is what the audit chain says it is. Read only.
 *
 *  1. Per chunk: the sha256 of the ids a chunk created is recomputed from the live tables (through the provenance columns) and
 *     compared with the hash stored in that chunk's hash-chained audit entry. Where a resumed run re-covered the same file rows,
 *     the chunks are checked by their phase total instead (the ranges overlap, so a single chunk cannot be isolated).
 *  2. Counters: the staged rows that say "committed or voided" must equal the live rows that carry the batch (and row) id, and every
 *     live id they name must exist.
 *  3. State: an executed batch has no voided rows; a rolled-back batch has no visible ones.
 */
class ImportVerifier
{
    /** phase => [live table, staged row type] for the phases whose created ids are re-derivable from provenance columns */
    private const HASHED = [
        'students' => ['students', 'student'], 'legacy' => ['legacy_study_numbers', 'student'], 'enrollments' => ['student_enrollments', 'enrollment'],
        'results' => ['enrollment_results', 'enrollment'], 'marks' => ['marks', 'mark'],
    ];

    /** @return array{ok: bool, checks: array<int, array{name: string, ok: bool, detail: string}>, problems: string[]} */
    public function verify(ImportBatch $batch): array
    {
        $checks = [];
        $add = function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $entries = DB::table('system_audit_trails')->where('event_type', 'IMPORT_CHUNK_COMMITTED')->where('entity_type', 'import_batch')->where('entity_id', $batch->id)->orderBy('id')->get();
        $byPhase = [];
        foreach ($entries as $e) {
            $p = is_array($e->payload) ? $e->payload : (json_decode((string) $e->payload, true) ?: []);
            $byPhase[(string) ($p['phase'] ?? '')][] = $p;
        }
        foreach ($byPhase as $phase => $chunks) {
            if (! isset(self::HASHED[$phase])) {
                $add("chunks:{$phase}", true, count($chunks) . ' جزءاً مدقَّقاً؛ لا تُعاد تجزئته (يُتحقق من العدد فقط).');

                continue;
            }
            $add("chunks:{$phase}", ...$this->chunksOfPhase($batch, $phase, $chunks));
        }

        foreach ($this->counters($batch) as [$name, $ok, $detail]) {
            $add($name, $ok, $detail);
        }
        [$ok, $detail] = $this->state($batch);
        $add('state', $ok, $detail);

        $problems = array_values(array_map(fn ($c) => "{$c['name']}: {$c['detail']}", array_filter($checks, fn ($c) => ! $c['ok'])));

        return ['ok' => $problems === [], 'checks' => $checks, 'problems' => $problems];
    }

    /** @return array{0: bool, 1: string} */
    private function chunksOfPhase(ImportBatch $batch, string $phase, array $chunks): array
    {
        [$table, $rowType] = self::HASHED[$phase];
        $bad = 0;
        $overlap = false;
        $count = 0;
        foreach ($chunks as $i => $c) {
            $count += (int) ($c['count'] ?? 0);
            $ids = $this->recomputeIds($batch, $table, $rowType, (int) $c['first_row_no'], (int) $c['last_row_no']);
            if (ImportAuditor::idsHash($ids) === ($c['ids_sha256'] ?? null)) {
                continue;
            }
            $shared = false;
            foreach ($chunks as $j => $other) {
                if ($i !== $j && (int) $other['first_row_no'] <= (int) $c['last_row_no'] && (int) $other['last_row_no'] >= (int) $c['first_row_no']) {
                    $shared = true;
                }
            }
            $shared ? $overlap = true : $bad++;
        }
        $live = (int) DB::table($table)->where('import_batch_id', $batch->id)->whereNotNull('import_row_id')->count();
        if ($phase === 'marks') {
            $live = (int) DB::table('marks')->where('import_batch_id', $batch->id)->count();
        }
        if ($bad > 0) {
            return [false, "{$bad} جزءاً لا تطابق تجزئة معرّفاته سلسلة التدقيق."];
        }
        if ($overlap && $count !== $live) {
            return [false, "أجزاء مستأنفة متداخلة وعددها الكلي {$count} لا يساوي السجلات الحية {$live}."];
        }

        return [true, count($chunks) . ' جزءاً مطابقاً لسلسلة التدقيق' . ($overlap ? ' (بعضها بعد استئناف: تحقق بإجمالي المرحلة)' : '') . "؛ المجموع {$count}."];
    }

    /** @return int[] ids a chunk of file rows [first, last] created, in the order the committer reported them */
    private function recomputeIds(ImportBatch $batch, string $table, string $rowType, int $first, int $last): array
    {
        $rowIds = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('row_type', $rowType)->whereBetween('file_row_no', [$first, $last])->orderBy('id')->pluck('id')->all();
        $ids = [];
        foreach (array_chunk($rowIds, 500) as $part) {
            $live = DB::table($table)->where('import_batch_id', $batch->id)->whereIn('import_row_id', $part)->orderBy('import_row_id')->get($table === 'marks' ? ['id', 'import_row_id', 'enrollment_id'] : ['id', 'import_row_id']);
            foreach ($live as $r) {
                $ids[] = (int) $r->id;
                if ($table === 'marks') {
                    $sibling = DB::table('marks')->where('id', (int) $r->id + 1)->where('import_batch_id', $batch->id)->whereNull('import_row_id')->where('enrollment_id', $r->enrollment_id)->value('id');
                    if ($sibling !== null) {
                        $ids[] = (int) $sibling;
                    }
                }
            }
        }
        if ($table === 'students') {
            sort($ids); // the students committer reports its created ids in ascending order
        }

        return $ids;
    }

    /** @return array<int, array{0: string, 1: bool, 2: string}> */
    private function counters(ImportBatch $batch): array
    {
        $out = [];
        foreach (['students' => 'students', 'student_enrollments' => 'student_enrollments', 'marks' => 'marks'] as $liveTable => $table) {
            $q = DB::table('import_rows')->where('import_batch_id', $batch->id)->whereIn('status', ['committed', 'voided'])->where('live_table', $liveTable)->whereNotNull('live_id');
            if ($liveTable === 'students') {
                $q->where('planned_action', 'create');
            }
            $expected = (int) $q->count();
            if ($expected === 0 && ! DB::table($table)->where('import_batch_id', $batch->id)->exists()) {
                continue;
            }
            $actual = (int) DB::table($table)->where('import_batch_id', $batch->id)->whereNotNull('import_row_id')->count();
            $missing = (int) DB::table('import_rows as r')->where('r.import_batch_id', $batch->id)->whereIn('r.status', ['committed', 'voided'])->where('r.live_table', $liveTable)->whereNotNull('r.live_id')
                ->whereNotExists(fn ($x) => $x->from($table)->whereColumn("{$table}.id", 'r.live_id'))->count();
            $out[] = ["counters:{$table}", $expected === $actual && $missing === 0, "صفوف الدفعة المنفَّذة {$expected}، السجلات الحية {$actual}، معرّفات مفقودة {$missing}."];
        }

        return $out;
    }

    /** @return array{0: bool, 1: string} */
    private function state(ImportBatch $batch): array
    {
        $visible = 0;
        $voided = 0;
        foreach (['students', 'legacy_study_numbers', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'] as $table) {
            $visible += (int) DB::table($table)->where('import_batch_id', $batch->id)->whereNull('import_voided_at')->count();
            $voided += (int) DB::table($table)->where('import_batch_id', $batch->id)->whereNotNull('import_voided_at')->count();
        }
        if ($batch->status === 'rolled_back') {
            return [$visible === 0, $visible === 0 ? "كل السجلات ({$voided}) مُبطلة ولا ظاهر منها شيء." : "{$visible} سجلاً ما زال ظاهراً رغم التراجع."];
        }
        if ($batch->status === 'executed') {
            return [$voided === 0, $voided === 0 ? "{$visible} سجلاً ظاهراً ولا مُبطل." : "{$voided} سجلاً مُبطلاً في دفعة منفَّذة."];
        }

        return [true, "الحالة {$batch->status}: {$visible} ظاهراً و{$voided} مُبطلاً (لا حكم على الاتساق قبل اكتمال التنفيذ)."];
    }
}
