<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FR-032: lists what has USED the records of a batch since it was executed. A rollback is refused while this list is not
 * empty, and the list is shown to the person (Arabic label + count). Tables of 004/005/006 are soft-checked with hasTable /
 * hasColumn so a feature that is not installed yet (006 documents) simply contributes nothing.
 *
 * Only records that are not voided count, and "later" means: not created by this batch.
 */
class RollbackUsageDetector
{
    public const LABELS = [
        'MARKS_EDITED' => 'درجات مستوردة عُدِّلت بعد الاستيراد (فك اعتماد أو تعديل بإذن)',
        'DOCUMENT_ISSUED' => 'وثائق رسمية صدرت لطلبة أو قيود هذه الدفعة',
        'ROLLOVER_RAN' => 'ترحيل سنوي استعمل قيود هذه الدفعة',
        'RESULT_RELEASED' => 'نتائج اعتُمدت مركزياً أو أُعلنت لفرع وعام تشملهما هذه الدفعة',
        'LATER_RECORDS' => 'سجلات أُنشئت لاحقاً فوق بيانات هذه الدفعة (قيود أو درجات أو نتائج أو طعون أو طلبات)',
    ];

    /** @return array<int, array{code: string, label: string, count: int}> empty = the rollback may proceed */
    public function usages(ImportBatch $batch): array
    {
        $found = [];
        $add = function (string $code, int $count) use (&$found): void {
            if ($count > 0) {
                $found[] = ['code' => $code, 'label' => self::LABELS[$code], 'count' => $count];
            }
        };
        $b = (int) $batch->id;

        $add('MARKS_EDITED', $this->marksEdited($b));
        $add('DOCUMENT_ISSUED', $this->documents($batch));
        $add('ROLLOVER_RAN', $this->rollover($batch));
        $add('RESULT_RELEASED', $this->releases($batch));
        $add('LATER_RECORDS', $this->later($batch));

        return $found;
    }

    private function marksEdited(int $b): int
    {
        $n = DB::table('marks')->where('import_batch_id', $b)->whereNull('import_voided_at')
            ->where(fn ($q) => $q->where('version', '>', 1)->orWhereNotNull('unlock_request_id'))->count();
        $n += DB::table('mark_sheets')->where('import_batch_id', $b)->whereNull('import_voided_at')
            ->where(fn ($q) => $q->where('status', '!=', 'central_approved')->orWhere('version', '>', 1)->orWhere('reapproval', 1))->count();
        if (Schema::hasTable('unlock_requests')) {
            $n += DB::table('unlock_requests')->whereIn('mark_id', DB::table('marks')->where('import_batch_id', $b)->select('id'))->count();
        }

        return $n;
    }

    private function documents(ImportBatch $batch): int
    {
        if (! Schema::hasTable('issued_documents')) {
            return 0;
        }
        $n = 0;
        $open = fn (Builder $q) => Schema::hasColumn('issued_documents', 'status') ? $q->where('status', '!=', 'VOID') : $q;
        if ($batch->template_type === 'students' && Schema::hasColumn('issued_documents', 'student_id')) {
            $n += $open(DB::table('issued_documents')->whereIn('student_id', $this->students((int) $batch->id)))->count();
        }
        if (Schema::hasColumn('issued_documents', 'enrollment_id')) {
            $n += $open(DB::table('issued_documents')->whereIn('enrollment_id', $this->enrollments($batch)))->count();
        }

        return $n;
    }

    private function rollover(ImportBatch $batch): int
    {
        if (! Schema::hasTable('rollover_items')) {
            return 0;
        }
        $e = $this->enrollments($batch);

        return DB::table('rollover_items')->where('status', '!=', 'REVERTED')
            ->where(fn ($q) => $q->whereIn('source_enrollment_id', $e)->orWhereIn('target_enrollment_id', $e))->count();
    }

    private function releases(ImportBatch $batch): int
    {
        if (! Schema::hasTable('result_releases')) {
            return 0;
        }
        $e = $this->enrollments($batch);

        return DB::table('result_releases as r')->whereIn('r.state', ['CENTRAL_APPROVED', 'ANNOUNCED'])
            ->whereExists(fn ($q) => $q->from('student_enrollments as e')->whereColumn('e.branch_id', 'r.branch_id')->whereColumn('e.academic_year_id', 'r.academic_year_id')->whereIn('e.id', $e))->count();
    }

    private function later(ImportBatch $batch): int
    {
        $b = (int) $batch->id;
        $notOurs = fn (Builder $q, string $col = 'import_batch_id') => $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, '!=', $b));
        $n = 0;
        if ($batch->template_type === 'students') {
            $n += $notOurs(DB::table('student_enrollments')->whereIn('student_id', $this->students($b))->whereNull('import_voided_at')->whereNull('voided_at'))->count();
            $n += $this->tableCount('enrollment_change_requests', 'student_id', $this->students($b));
        }
        $e = $this->enrollments($batch);
        if ($batch->template_type === 'enrollments') {
            $n += $notOurs(DB::table('marks')->whereIn('enrollment_id', $e)->whereNull('import_voided_at'))->count();
            $n += $notOurs(DB::table('enrollment_results')->whereIn('enrollment_id', $e)->whereNull('import_voided_at'))->count();
        }
        if ($batch->template_type === 'marks') {
            $n += $notOurs(DB::table('enrollment_results')->whereIn('enrollment_id', $e)->where('source', 'COMPUTED')->whereNull('import_voided_at'))->count();
        }
        if ($batch->template_type !== 'students') {
            foreach (['appeals', 'enrollment_change_requests', 'round_assignments'] as $table) {
                $n += $this->tableCount($table, 'enrollment_id', $e);
            }
        }

        return $n;
    }

    private function tableCount(string $table, string $column, Builder $ids): int
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column) ? DB::table($table)->whereIn($column, $ids)->count() : 0;
    }

    /** students this batch created */
    private function students(int $b): Builder
    {
        return DB::table('students')->where('import_batch_id', $b)->select('id');
    }

    /** the enrollments this batch is about (its own, the ones its marks hang on, or every enrollment of its students) */
    private function enrollments(ImportBatch $batch): Builder
    {
        $b = (int) $batch->id;

        return match ($batch->template_type) {
            'enrollments' => DB::table('student_enrollments')->where('import_batch_id', $b)->select('id'),
            'marks' => DB::table('marks')->where('import_batch_id', $b)->select('enrollment_id as id'),
            default => DB::table('student_enrollments')->whereIn('student_id', $this->students($b))->select('id'),
        };
    }
}
