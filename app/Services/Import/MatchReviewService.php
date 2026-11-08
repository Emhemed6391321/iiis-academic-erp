<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Manual review of pending person matches (US7). Reviewing writes ONLY staging tables: the decision (link / create / skip)
 * on the staged row and, for a link, one import_field_changes line per field the reviewer chose to overwrite. The live
 * student is changed later, at execution, and only for those fields (FR-019).
 */
class MatchReviewService
{
    public function __construct(private readonly FieldDiffService $diff, private readonly ImportConcurrency $concurrency, private readonly ImportAuditor $auditor) {}

    /** @return array{items: array<int, array<string, mixed>>, total: int} */
    public function pending(ImportBatch $batch, bool $all = false, int $limit = 100): array
    {
        $q = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('row_type', 'student')->orderBy('id');
        $all ? $q->whereIn('match_status', ['needs_review', 'conflict', 'resolved']) : $q->whereIn('match_status', ['needs_review', 'conflict'])->where('status', '!=', 'skipped');
        $total = (clone $q)->count();
        $rows = $q->limit($limit)->get();

        $items = [];
        foreach ($rows as $row) {
            $values = json_decode((string) $row->raw_json, true) ?: [];
            $items[] = [
                'row_id' => (int) $row->id, 'file_row_no' => (int) $row->file_row_no, 'match_status' => $row->match_status,
                'match_label' => BatchPresenter::MATCH_LABELS[$row->match_status] ?? $row->match_status, 'planned_action' => $row->planned_action, 'status' => $row->status,
                'name' => StudentMatcher::fullName($values), 'values' => $values,
                'candidates' => $this->candidates($row, $values),
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return array<int, array<string, mixed>> */
    private function candidates(object $row, array $values): array
    {
        $ids = [];
        if ($row->matched_student_id !== null) {
            $ids[] = (int) $row->matched_student_id;
        }
        foreach (['identity_national_id' => 'national_id', 'identity_passport' => 'passport_number', 'identity_admin_no' => 'administrative_number'] as $from => $col) {
            if (($values[$from] ?? '') !== '') {
                foreach (DB::table('students')->whereNull('import_voided_at')->where($col, $values[$from])->pluck('id') as $id) {
                    $ids[] = (int) $id;
                }
            }
        }
        if (($values['legacy_study_number'] ?? '') !== '') {
            foreach (DB::table('legacy_study_numbers')->whereNull('import_voided_at')->where('number', $values['legacy_study_number'])->pluck('student_id') as $id) {
                $ids[] = (int) $id;
            }
            foreach (DB::table('students')->whereNull('import_voided_at')->where('ministry_student_id', $values['legacy_study_number'])->pluck('id') as $id) {
                $ids[] = (int) $id;
            }
        }
        $out = [];
        foreach (array_unique($ids) as $id) {
            $s = DB::table('students')->where('id', $id)->first();
            if ($s === null) {
                continue;
            }
            $out[] = [
                'student_id' => (int) $s->id,
                'name' => trim(implode(' ', array_filter([$s->first_name, $s->father_name, $s->grandfather_name, $s->family_name]))),
                'national_id' => $s->national_id, 'birth_date' => substr((string) $s->birth_date, 0, 10), 'branch_id' => (int) $s->branch_id,
                'legacy_numbers' => DB::table('legacy_study_numbers')->where('student_id', $s->id)->whereNull('import_voided_at')->pluck('number')->all(),
                'differences' => $this->diff->differences($values, $s),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input  decision, student_id?, fields?
     * @throws ImportException
     */
    public function resolve(ImportBatch $batch, int $rowId, User $actor, array $input): void
    {
        if (! in_array($batch->status, ['validated', 'needs_review'], true)) {
            throw new ImportException('BATCH_STATE', 'لا تُحسم المطابقات بعد اعتماد الدفعة أو رفضها.', 409);
        }
        $row = DB::table('import_rows')->where('id', $rowId)->where('import_batch_id', $batch->id)->where('row_type', 'student')->first()
            ?? throw new ImportException('NOT_FOUND', 'صف المطابقة غير موجود في هذه الدفعة.', 404);
        if (! in_array($row->match_status, ['needs_review', 'conflict'], true)) {
            throw new ImportException('NOT_PENDING', 'هذا الصف لا يحتاج حسماً يدوياً (المطابقة المباشرة تُربط تلقائياً).');
        }
        $decision = (string) ($input['decision'] ?? '');
        if (! in_array($decision, ['link', 'create', 'skip'], true)) {
            throw new ImportException('DECISION_INVALID', 'القرار يجب أن يكون: ربط (link) أو إنشاء جديد (create) أو تجاوز (skip).');
        }
        $values = json_decode((string) $row->raw_json, true) ?: [];
        $fields = (array) ($input['fields'] ?? []);
        foreach ($fields as $field => $choice) {
            if (! isset(FieldDiffService::OVERWRITABLE[$field]) || ! in_array($choice, ['keep', 'overwrite'], true)) {
                throw new ImportException('FIELD_DECISION_INVALID', "قرار الحقل «{$field}» غير صالح؛ الحقول القابلة للتعديل محدودة والقرار keep أو overwrite.", 422, ['fields' => [$field]]);
            }
        }

        $studentId = null;
        $student = null;
        if ($decision === 'link') {
            $studentId = (int) ($input['student_id'] ?? ($row->match_status === 'needs_review' ? $row->matched_student_id : 0));
            $student = $studentId > 0 ? DB::table('students')->where('id', $studentId)->whereNull('import_voided_at')->first() : null;
            if ($student === null) {
                throw new ImportException('STUDENT_NOT_FOUND', 'حدّد طالباً موجوداً في النظام للربط (student_id).', 422, ['student_id' => ['مطلوب']]);
            }
            if ($this->concurrency->busyAmong($batch->id, [$studentId]) !== []) {
                throw new ImportException('STUDENT_BUSY', 'دفعة معتمدة أخرى تمسّ هذا الطالب الآن؛ لا يُربط بدفعة ثانية قبل اكتمالها.', 409);
            }
        }
        if ($decision === 'create') {
            foreach (['identity_national_id' => 'national_id', 'identity_passport' => 'passport_number', 'identity_admin_no' => 'administrative_number'] as $from => $col) {
                if (($values[$from] ?? '') !== '' && DB::table('students')->where($col, $values[$from])->exists()) {
                    throw new ImportException('IDENTIFIER_IN_USE', 'لا يمكن إنشاء طالب جديد: ' . ($values[$from]) . ' مسجَّل لطالب موجود (' . $col . '). اربط الصف به أو تجاوزه.', 422);
                }
            }
        }

        DB::transaction(function () use ($batch, $row, $decision, $studentId, $student, $fields, $values, $actor): void {
            $now = now();
            DB::table('import_field_changes')->where('import_row_id', $row->id)->whereNull('reverted_at')->update(['reverted_at' => $now, 'updated_at' => $now]); // an earlier decision is superseded, never deleted
            $update = ['updated_at' => $now];
            if ($decision === 'skip') {
                $update += ['planned_action' => 'skip', 'status' => 'skipped', 'match_status' => 'resolved'];
            } elseif ($decision === 'create') {
                $update += ['planned_action' => 'create', 'match_status' => 'resolved', 'matched_student_id' => null];
            } else {
                $update += ['planned_action' => 'link', 'match_status' => 'resolved', 'matched_student_id' => $studentId];
            }
            DB::table('import_rows')->where('id', $row->id)->update($update);

            if ($decision === 'link') {
                $imported = $this->diff->imported($values);
                foreach ($fields as $field => $choice) {
                    if ($choice !== 'overwrite' || ! isset($imported[$field])) {
                        continue;
                    }
                    $old = $this->diff->liveValue($student, $field);
                    if ($old === $imported[$field]) {
                        continue;
                    }
                    DB::table('import_field_changes')->insert([
                        'import_batch_id' => $batch->id, 'import_row_id' => $row->id, 'student_id' => $studentId, 'field' => $field,
                        'old_value' => $old, 'new_value' => $imported[$field], 'decided_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            // The match findings of this row are settled; a skipped row leaves the import altogether, so all its findings are.
            $issues = DB::table('import_issues')->where('import_row_id', $row->id)->whereNull('resolved_at');
            $decision === 'skip' ? $issues->update(['resolved_at' => $now, 'updated_at' => $now]) : $issues->whereIn('code', ['E_IDENTITY_CONFLICT', 'W_NAME_DATE_MATCH'])->update(['resolved_at' => $now, 'updated_at' => $now]);
            if ($decision !== 'skip') {
                $stillBroken = DB::table('import_issues')->where('import_row_id', $row->id)->where('severity', 'blocker')->whereNull('resolved_at')->exists();
                DB::table('import_rows')->where('id', $row->id)->update(['status' => $stillBroken ? 'invalid' : 'valid']);
            }

            $batch->error_count = (int) DB::table('import_issues')->where('import_batch_id', $batch->id)->where('severity', 'blocker')->whereNull('resolved_at')->count();
            $batch->warning_count = (int) DB::table('import_issues')->where('import_batch_id', $batch->id)->where('severity', 'warning')->whereNull('resolved_at')->count();
            $batch->save();

            $this->auditor->batchEvent('IMPORT_MATCH_RESOLVED', $batch, [
                'row_id' => (int) $row->id, 'file_row_no' => (int) $row->file_row_no, 'decision' => $decision, 'student_id' => $studentId, 'overwrite_fields' => array_keys(array_filter($fields, fn ($c) => $c === 'overwrite')),
            ], 'حسم مطابقة الصف ' . $row->file_row_no . ': ' . $decision, $actor->id);
        });
    }
}
