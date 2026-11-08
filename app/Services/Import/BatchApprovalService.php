<?php

namespace App\Services\Import;

use App\Models\BackupLedger;
use App\Models\Import\ImportBatch;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Technical review (US5): the summary a reviewer reads, and the approve / reject decisions. Approval is the gate in front of
 * every live write: no blocker, no pending match, warnings acknowledged, a person other than the uploader, a verified recent
 * backup and enough free disk. Both decisions are audited in the same transaction (a failed audit write cancels them).
 */
class BatchApprovalService
{
    public const RESULT_MODES = ['official_with_parallel', 'computed'];

    public function __construct(private readonly ImportAuditor $auditor, private readonly RuleSetResolver $rules, private readonly ImportConcurrency $concurrency) {}

    // ---- summary ----------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function summary(ImportBatch $batch): array
    {
        $rows = fn () => DB::table('import_rows')->where('import_batch_id', $batch->id);
        $student = $rows()->where('row_type', 'student')->where('status', 'valid');
        $issues = fn (string $severity) => (int) DB::table('import_issues')->where('import_batch_id', $batch->id)->where('severity', $severity)->whereNull('resolved_at')->count();

        $errors = $issues('blocker');
        $warnings = $issues('warning');
        $pending = $this->pendingMatches($batch);
        $discrepancies = (int) DB::table('import_discrepancies')->where('import_batch_id', $batch->id)->count();
        $canApprove = in_array($batch->status, ['validated', 'needs_review'], true) && $errors === 0 && $pending === 0;

        return [
            'batch_id' => $batch->id, 'public_no' => $batch->public_no, 'status' => $batch->status, 'template_type' => $batch->template_type,
            'rows_total' => (int) $batch->rows_total,
            'new_students' => (clone $student)->where('planned_action', 'create')->count(),
            'matched_students' => (clone $student)->where('planned_action', 'link')->count(),
            'skipped_rows' => $rows()->where('status', 'skipped')->count(),
            'enrollments' => $rows()->where('row_type', 'enrollment')->where('status', 'valid')->count(),
            'marks' => $rows()->where('row_type', 'mark')->where('status', 'valid')->count(),
            'errors' => $errors, 'warnings' => $warnings, 'pending_matches' => $pending, 'discrepancies' => $discrepancies,
            'years' => array_values((array) json_decode((string) $batch->years_json, true)),
            'can_approve' => $canApprove,
            'requires_ack_warnings' => $warnings > 0,
        ];
    }

    public function pendingMatches(ImportBatch $batch): int
    {
        return (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->whereIn('match_status', ['needs_review', 'conflict'])->where('status', '!=', 'skipped')->count();
    }

    // ---- decisions --------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input  ack_warnings, note, result_modes
     * @throws ImportException
     */
    public function approve(ImportBatch $batch, User $approver, array $input): ImportBatch
    {
        if (! in_array($batch->status, ['validated', 'needs_review'], true)) {
            throw new ImportException('BATCH_STATE', 'لا يمكن اعتماد دفعة في حالتها الحالية (' . (BatchPresenter::STATUS_LABELS[$batch->status] ?? $batch->status) . ').', 409);
        }
        $note = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($note) < 5) {
            throw new ImportException('NOTE_REQUIRED', 'ملاحظة الاعتماد مطلوبة (5 أحرف على الأقل): اكتب ما راجعته قبل الاعتماد.');
        }
        if ((bool) config('import.require_separate_approver', true) && (int) $batch->uploaded_by === (int) $approver->id) {
            throw new ImportException('SEPARATE_APPROVER_REQUIRED', 'لا يعتمد الدفعة من رفعها؛ يلزم معتمِد آخر (مراجعة بعينين).');
        }

        $summary = $this->summary($batch);
        if ($summary['errors'] > 0) {
            throw new ImportException('BLOCKERS_PRESENT', "في الدفعة {$summary['errors']} خطأ حاجب لم يُعالج؛ صحّح الملف وأعد رفعه (أو احسم المطابقة) قبل الاعتماد.", 422, [], ['errors' => $summary['errors']]);
        }
        if ($summary['pending_matches'] > 0) {
            throw new ImportException('MATCHES_PENDING', "في الدفعة {$summary['pending_matches']} مطابقة معلّقة تحتاج حسماً يدوياً قبل الاعتماد.", 422, [], ['pending_matches' => $summary['pending_matches']]);
        }
        if ($summary['warnings'] > 0 && ! filter_var($input['ack_warnings'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new ImportException('WARNINGS_NOT_ACKNOWLEDGED', "في الدفعة {$summary['warnings']} تحذير؛ أقرّ بمراجعتها صراحةً (ack_warnings) قبل الاعتماد.", 422, [], ['warnings' => $summary['warnings']]);
        }
        $modes = $this->resultModes($batch, (array) ($input['result_modes'] ?? []));
        $busy = $this->concurrency->busyStudents($batch);
        if ($busy !== []) {
            throw new ImportException('STUDENT_BUSY', 'دفعة معتمدة أخرى تمسّ الطالب نفسه الآن؛ انتظر اكتمالها قبل اعتماد هذه الدفعة.', 409, [], ['student_ids' => array_slice($busy, 0, 20)]);
        }
        $this->requireNumberCapacity($batch);
        $backup = $this->requireBackup();
        $this->requireDisk();

        $old = $batch->status;
        DB::transaction(function () use ($batch, $approver, $note, $modes, $backup, $old): void {
            $batch->forceFill([
                'approved_by' => $approver->id, 'approved_at' => now(), 'approval_note' => $note, 'warnings_ack_at' => now(),
                'backup_ledger_id' => $backup['id'], 'result_mode_json' => json_encode($modes, JSON_UNESCAPED_UNICODE),
            ]);
            $batch->transitionTo('approved');
            $this->auditor->batchEvent('IMPORT_APPROVED', $batch, ['backup_ledger_id' => $backup['id'], 'result_modes' => $modes], $note, $approver->id, $old);
        });

        return $batch->refresh();
    }

    public function reject(ImportBatch $batch, User $actor, string $reason): ImportBatch
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ImportException('REASON_REQUIRED', 'سبب الرفض مطلوب (5 أحرف على الأقل).');
        }
        if (! $batch->canTransitionTo('rejected')) {
            throw new ImportException('BATCH_STATE', 'لا يمكن رفض دفعة في حالتها الحالية (' . (BatchPresenter::STATUS_LABELS[$batch->status] ?? $batch->status) . ').', 409);
        }
        $old = $batch->status;
        DB::transaction(function () use ($batch, $actor, $reason, $old): void {
            $batch->forceFill(['rejected_reason' => $reason]);
            $batch->transitionTo('rejected');
            $this->auditor->batchEvent('IMPORT_REJECTED', $batch, [], $reason, $actor->id, $old);
        });

        return $batch->refresh();
    }

    // ---- preconditions ----------------------------------------------------------------------------------------

    /**
     * A verified backup (file present, checksum matches, non-empty) no older than import.backup_max_age_minutes.
     *
     * @return array{id: int, taken_at: Carbon}
     * @throws ImportException
     */
    public function requireBackup(): array
    {
        $max = (int) config('import.backup_max_age_minutes', 60);
        $backup = BackupLedger::latestVerified();
        $takenAt = $backup === null ? null : Carbon::parse($backup['taken_at']);
        $size = $backup === null ? 0 : (int) BackupLedger::query()->whereKey($backup['id'])->value('file_size_bytes');
        if ($backup === null || $takenAt->lt(now()->subMinutes($max)) || $size <= 0 || trim((string) $backup['sha256']) === '') {
            throw new ImportException('BACKUP_REQUIRED', "لا يُعتمد ولا يُنفَّذ استيراد دون نسخة احتياطية موثّقة ومتحقَّق منها لا يزيد عمرها على {$max} دقيقة؛ خذ نسخة احتياطية جديدة ثم أعد المحاولة.");
        }

        return ['id' => $backup['id'], 'taken_at' => $takenAt];
    }

    /**
     * R12: students with an enrollment in the numbering year get a new academic number at execution (gender digit + year code +
     * a 4-digit sequence capped at 9999). The rows of this batch in that year must fit in what is left of the two prefixes.
     *
     * @throws ImportException
     */
    public function requireNumberCapacity(ImportBatch $batch): void
    {
        if ($batch->template_type !== 'enrollments') {
            return;
        }
        $label = (string) config('import.numbering_year_label');
        $demand = (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->where('row_type', 'enrollment')->where('status', 'valid')
            ->whereRaw('raw_json like ?', ['%"academic_year":"' . $label . '"%'])->count();
        if ($demand === 0 || RowValidator::parseYear($label) === null) {
            return;
        }
        $code = substr((string) RowValidator::parseYear($label), -2);
        $remaining = 0;
        foreach (['1', '2'] as $gender) {
            $latest = DB::table('students')->where('academic_number', 'like', $gender . $code . '%')->orderByDesc('academic_number')->value('academic_number');
            $remaining += 9999 - (($latest !== null && strlen((string) $latest) >= 7) ? (int) substr((string) $latest, -4) : 0);
        }
        if ($demand > $remaining) {
            throw new ImportException('NUMBER_CAPACITY', "الأرقام الأكاديمية المتبقية للعام {$label} ({$remaining}) لا تكفي لقيود هذه الدفعة ({$demand}).", 422, [], ['needed' => $demand, 'remaining' => $remaining]);
        }
    }

    /** Free disk >= factor x database size (SQLite file). @throws ImportException */
    public function requireDisk(): void
    {
        $factor = max(1, (int) config('import.min_free_disk_factor', 3));
        $size = config('import.db_size_override_bytes');
        $free = config('import.free_disk_override_bytes');
        if ($size === null) {
            $path = DB::getDriverName() === 'sqlite' ? (string) DB::connection()->getConfig('database') : '';
            $size = ($path !== '' && $path !== ':memory:' && is_file($path)) ? filesize($path) : 0;
        }
        if ($free === null) {
            $dir = DB::getDriverName() === 'sqlite' && is_file((string) DB::connection()->getConfig('database')) ? dirname((string) DB::connection()->getConfig('database')) : storage_path();
            $free = @disk_free_space($dir);
            $free = $free === false ? PHP_INT_MAX : $free;
        }
        if ((int) $free < $factor * (int) $size) {
            throw new ImportException('DISK_SPACE_LOW', 'المساحة الحرة على القرص أقل من ' . $factor . ' أضعاف حجم قاعدة البيانات؛ حرّر مساحة قبل المتابعة.', 422, [], ['free_bytes' => (int) $free, 'database_bytes' => (int) $size]);
        }
    }

    /**
     * @param  array<string, mixed>  $given  year label => mode
     * @return array<string, string> every year of the batch with its mode
     * @throws ImportException
     */
    private function resultModes(ImportBatch $batch, array $given): array
    {
        $years = array_values((array) json_decode((string) $batch->years_json, true));
        $modes = [];
        foreach ($years as $y) {
            $modes[$y] = 'official_with_parallel';
        }
        foreach ($given as $year => $mode) {
            if (! in_array($year, $years, true) || ! in_array($mode, self::RESULT_MODES, true)) {
                throw new ImportException('RESULT_MODE_INVALID', "وضع النتيجة «{$mode}» للعام «{$year}» غير صالح أو العام ليس في الدفعة.", 422, ['result_modes' => [$year]]);
            }
            if ($mode === 'computed') {
                $yearId = $this->yearId($year);
                if ($yearId === null || ! $this->hasRules($yearId)) {
                    throw new ImportException('RESULT_MODE_INVALID', "لا يمكن اختيار «محسوبة» للعام {$year}: لا توجد حزمة قواعد منشورة لهذا العام.", 422, ['result_modes' => [$year]]);
                }
            }
            $modes[$year] = $mode;
        }

        return $modes;
    }

    private function yearId(string $label): ?int
    {
        $start = RowValidator::parseYear($label);
        $id = $start === null ? null : DB::table('import_code_maps')->where('map_type', 'year')->where('external_code', (string) $start)->where('is_active', true)->value('target_id');

        return $id === null ? null : (int) $id;
    }

    private function hasRules(int $yearId): bool
    {
        try {
            $this->rules->effectiveFor($yearId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
