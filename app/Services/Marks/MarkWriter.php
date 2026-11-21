<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Events\MarkChangedAfterApproval;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Marks\SheetLockedException;
use App\Exceptions\Marks\VersionConflictException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;

/**
 * The one writer of raw marks. Server order (contracts/marks-api.md):
 * permission and scope (controller) -> period gate -> shape and limits -> editability -> short IMMEDIATE transaction
 * (version-checked UPDATE per changed cell, one MarksAuditor::recordMany with the 7 audit fields per cell, sheet touch),
 * wrapped by BusyRetry. All-or-nothing: any conflict, audit failure or database error leaves every cell untouched.
 */
class MarkWriter
{
    public function __construct(
        private readonly MarkInputValidator $validator,
        private readonly MarksPeriodGate $gate,
        private readonly MarksAuditor $auditor,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $cells
     * @return array{saved: int, cells: array<int, array{mark_id: int, version: int}>}
     *
     * @throws InvalidMarkInput
     * @throws SheetLockedException
     * @throws VersionConflictException
     */
    public function save(MarkSheet $sheet, User $actor, array $cells, ?string $batchUuid = null, ?string $reason = null): array
    {
        if ($cells === [] || count($cells) > MarkInputValidator::MAX_CELLS) {
            throw new InvalidMarkInput('عدد الخانات في الطلب الواحد يجب أن يكون بين 1 و ' . MarkInputValidator::MAX_CELLS . '.');
        }

        // (2) period gate: a closed period stops everybody except a super_admin, whose override is audited with the save
        $levelOrder = (int) StudyYear::whereKey($sheet->study_level_id)->value('level_order');
        [$override, $unlockBypass] = $this->closedPeriodState($sheet, $actor, $levelOrder, $reason, $this->markIdsOf($cells));

        // (3) shape and limits, (4) editability
        $normalised = $this->validate($sheet, $cells);

        $out = BusyRetry::run(fn () => DB::transaction(fn () => $this->apply($sheet, $actor, $normalised, $batchUuid, $reason, $override, $levelOrder, $unlockBypass)));
        unset($out['conflicts']);

        return $out;

    }

    // ---- US2 (T042/T043): several sheets in ONE transaction, same validation and same apply() as save() -----------------

    /**
     * By-student entry: the cells of one student spread over several sheets. Sheet-level problems (closed period, locked
     * sheet, shape) refuse the whole request before any write. A refused CELL (limit, status, stale version, student
     * out of the sheet) is returned in `refused` and the other cells still save, in one short transaction; an audit
     * failure or a busy database still leaves every sheet untouched.
     *
     * @param  array<int, array{sheet: MarkSheet, cells: array<int, array<string, mixed>>}>  $groups
     * @return array{saved: int, cells: array<int, array{mark_id: int, version: int}>, refused: array<int, array<string, mixed>>}
     *
     * @throws InvalidMarkInput
     * @throws SheetLockedException
     */
    public function saveAcrossSheets(array $groups, User $actor, ?string $batchUuid = null, ?string $reason = null): array
    {
        $total = array_sum(array_map(fn ($g) => count($g['cells']), $groups));
        if ($total === 0 || $total > MarkInputValidator::MAX_CELLS) {
            throw new InvalidMarkInput('عدد الخانات في الطلب الواحد يجب أن يكون بين 1 و ' . MarkInputValidator::MAX_CELLS . '.');
        }

        $prepared = [];
        $refused = []; // cells the rules refuse one by one; the other cells of the same request still save
        foreach ($groups as $group) {
            [$levelOrder, $override, $unlockBypass] = $this->periodState($group['sheet'], $actor, $reason, $this->markIdsOf($group['cells']));
            $prepared[] = ['sheet' => $group['sheet'], 'levelOrder' => $levelOrder, 'override' => $override, 'unlockBypass' => $unlockBypass, 'cells' => $this->validate($group['sheet'], $group['cells'], $refused)];
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($prepared, $actor, $batchUuid, $reason, $refused): array {
            $saved = 0;
            $cells = [];
            foreach ($prepared as $p) {
                if ($p['cells'] === []) {
                    continue;
                }
                $one = $this->apply($p['sheet'], $actor, $p['cells'], $batchUuid, $reason, $p['override'], $p['levelOrder'], $p['unlockBypass'], true);
                $saved += $one['saved'];
                array_push($cells, ...$one['cells']);
                foreach ($one['conflicts'] as $c) {
                    $refused[] = $c + ['code' => 'version_conflict', 'message' => 'عدّلها مستخدم آخر. القيمة الحالية ظاهرة الآن، أعد إدخال تعديلك إن لزم.'];
                }
            }

            return ['saved' => $saved, 'cells' => $cells, 'refused' => $refused];
        }));
    }

    /**
     * Period gate shared with save(): a closed period stops everybody except a super_admin (audited override inside the
     * transaction) and, per decision M-7, a save whose every cell is opened by an approved unlock request.
     *
     * @param  int[]  $markIds
     * @return array{0: int, 1: bool, 2: ?array} level order, whether the override is used, the unlock requests used
     */
    private function periodState(MarkSheet $sheet, User $actor, ?string $reason, array $markIds): array
    {
        $levelOrder = (int) StudyYear::whereKey($sheet->study_level_id)->value('level_order');

        return [$levelOrder, ...$this->closedPeriodState($sheet, $actor, $levelOrder, $reason, $markIds)];
    }

    /**
     * @param  int[]  $markIds
     * @return array{0: bool, 1: ?array} [super_admin override used, unlock request ids that bypass the closed period]
     */
    private function closedPeriodState(MarkSheet $sheet, User $actor, int $levelOrder, ?string $reason, array $markIds): array
    {
        if ($this->gate->isOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder)) {
            return [false, null];
        }
        if ($actor->isSuperAdmin()) {
            return [true, null]; // recorded inside the save transaction
        }
        $bypass = $this->gate->unlockBypassFor($sheet->id, $markIds);
        if ($bypass === null) {
            $this->gate->assertOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $actor, $reason); // throws
        }

        return [false, $bypass];
    }

    /**
     * @param  array<int, mixed>  $cells
     * @return int[]
     */
    private function markIdsOf(array $cells): array
    {
        $ids = [];
        foreach ($cells as $cell) {
            $id = is_array($cell) ? ($cell['mark_id'] ?? null) : null;
            $ids[] = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
        }

        return $ids;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cells
     * @return array<int, array{mark: Mark, status: string, value: ?string, expected: int}>
     */
    private function validate(MarkSheet $sheet, array $cells, ?array &$refused = null): array
    {
        $ids = [];
        foreach ($cells as $cell) {
            $id = is_array($cell) ? ($cell['mark_id'] ?? null) : null;
            $ids[] = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
        }
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->whereIn('id', array_filter($ids))->get()->keyBy('id');

        $errors = [];
        $out = [];
        $seen = [];
        foreach ($cells as $i => $cell) {
            $id = $ids[$i];
            try {
                if (! is_array($cell) || ! isset($marks[$id])) {
                    throw new InvalidMarkInput('الخانة غير تابعة لهذا الكشف.');
                }
                if (isset($seen[$id])) {
                    throw new InvalidMarkInput('الخانة مكررة في الطلب نفسه.');
                }
                $seen[$id] = true;
                $n = $this->validator->normalise($cell);
                if ($n['value'] !== null) {
                    $this->validator->assertWithinMax($n['value'], $marks[$id]->max_value, $sheet->source === MarkSheet::SOURCE_ENTRY);
                }
                $out[] = ['mark' => $marks[$id], 'status' => $n['status'], 'value' => $n['value'], 'expected' => (int) $cell['expected_version']];
            } catch (InvalidMarkInput $e) {
                $errors[] = ['mark_id' => $id ?: null, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }
        if ($errors !== [] && $refused !== null) {
            // by-student: refuse these cells one by one, keep the rest
            $bad = [];
            foreach ($errors as $e) {
                $refused[] = $e;
                $bad[$e['mark_id']] = true;
            }
            $out = array_values(array_filter($out, fn ($c) => ! isset($bad[$c['mark']->id])));
            $errors = [];
        }
        if ($errors !== []) {
            $codes = array_column($errors, 'code');
            $code = in_array(InvalidMarkInput::DERIVED, $codes, true) ? InvalidMarkInput::DERIVED
                : (in_array(InvalidMarkInput::LIMIT_EXCEEDED, $codes, true) ? InvalidMarkInput::LIMIT_EXCEEDED : InvalidMarkInput::VALIDATION);

            throw new InvalidMarkInput($errors[0]['message'], $code, ['cells' => $errors]);
        }

        $open = in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY;
        foreach ($out as $k => $cell) {
            if ($cell['mark']->roster_state !== Mark::ROSTER_ACTIVE) {
                if ($refused !== null) {
                    $refused[] = ['mark_id' => $cell['mark']->id, 'code' => 'validation', 'message' => 'الطالب خارج الكشف (نُقل أو أُوقف قيده) ولا تُعدَّل درجته.'];
                    unset($out[$k]);

                    continue;
                }
                throw new InvalidMarkInput('هذا الطالب خارج الكشف (نُقل أو أُوقف قيده) ولا تُعدَّل درجته.', InvalidMarkInput::VALIDATION, ['cells' => [['mark_id' => $cell['mark']->id, 'code' => 'validation', 'message' => 'الطالب خارج الكشف.']]]);
            }
            if (! $open && $cell['mark']->unlock_request_id === null) {
                throw new SheetLockedException;
            }
            // US2: a cell opened by an unlock request may change value or status, never go back to EMPTY (that would reopen an approved sheet)
            if (! $open && $cell['status'] === Mark::EMPTY) {
                if ($refused !== null) {
                    $refused[] = ['mark_id' => $cell['mark']->id, 'code' => 'validation', 'message' => 'لا تُفرَّغ الدرجة في كشف معتمد؛ أدخل الدرجة الصحيحة أو حالة غياب أو غش.'];
                    unset($out[$k]);

                    continue;
                }
                throw new InvalidMarkInput('لا تُفرَّغ الدرجة في كشف معتمد؛ أدخل الدرجة الصحيحة أو حالة غياب أو غش.', InvalidMarkInput::VALIDATION, ['cells' => [['mark_id' => $cell['mark']->id, 'code' => 'validation', 'message' => 'لا تُفرَّغ الدرجة في كشف معتمد.']]]);
            }
        }

        return array_values($out);
    }

    /**
     * @param  array<int, array{mark: Mark, status: string, value: ?string, expected: int}>  $cells
     * @return array{saved: int, cells: array<int, array{mark_id: int, version: int}>}
     */
    private function apply(MarkSheet $sheet, User $actor, array $cells, ?string $batchUuid, ?string $reason, bool $override, int $levelOrder, ?array $unlockBypass = null, bool $partial = false): array
    {
        if ($override) {
            $this->gate->assertOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $actor, $reason);
        }

        // fresh state inside the transaction (the validated rows may be a moment old)
        $fresh = Mark::withoutGlobalScopes()->whereIn('id', array_map(fn ($c) => $c['mark']->id, $cells))->get()->keyBy('id');
        $this->assertStillOpen($sheet, $fresh); // US3: an approval that committed after validation locks the sheet
        $conflicts = [];
        $changes = [];
        $result = [];
        foreach ($cells as $cell) {
            $current = $fresh[$cell['mark']->id];
            if ($batchUuid !== null && $current->last_batch_uuid === $batchUuid) {
                $result[] = ['mark_id' => $current->id, 'version' => (int) $current->version];

                continue; // this batch already landed (client retry): idempotent
            }
            if ((int) $current->version !== $cell['expected']) {
                $conflicts[] = $this->staleCell($current);

                continue;
            }
            $sameValue = $this->same($current->raw_value, $cell['value']) && $current->entry_status === $cell['status'];
            if ($sameValue) {
                $result[] = ['mark_id' => $current->id, 'version' => (int) $current->version];

                continue;
            }
            $changes[] = ['current' => $current] + $cell;
            $result[] = ['mark_id' => $current->id, 'version' => (int) $current->version + 1];
        }
        if ($conflicts !== [] && ! $partial) {
            throw new VersionConflictException($conflicts);
        }

        $records = [];
        $changed = [];
        foreach ($changes as $c) {
            /** @var Mark $current */
            $current = $c['current'];
            $affected = Mark::withoutGlobalScopes()->where('id', $current->id)->where('version', $c['expected'])->update([
                'raw_value' => $c['value'],
                'entry_status' => $c['status'],
                'version' => $c['expected'] + 1,
                'last_batch_uuid' => $batchUuid,
                'entered_by' => $current->entered_by ?? $actor->id,
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);
            if ($affected !== 1) {
                throw new VersionConflictException([$this->staleCell(Mark::withoutGlobalScopes()->findOrFail($current->id))]);
            }
            $records[] = $this->auditRecord($sheet, $actor, $current, $c['value'], $c['status']);
            $changed[] = $current;
        }
        if ($records !== []) {
            if ($unlockBypass !== null) {
                // M-7: the closed period was passed through an approved unlock request, never silently
                $this->gate->recordUnlockBypass($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $unlockBypass, $actor);
            }
            $this->auditor->recordMany($records);
            MarkSheet::withoutGlobalScopes()->whereKey($sheet->id)->update(['updated_at' => now()]);
        }

        if ($changed !== [] && $sheet->isApproved()) {
            foreach ($changed as $mark) {
                $enrollmentId = $mark->enrollment_id;
                DB::afterCommit(fn () => event(new MarkChangedAfterApproval($enrollmentId, $sheet->subject_id, $sheet->academic_year_id, $sheet->branch_id, $sheet->round)));
            }
        }

        return ['saved' => count($changes), 'cells' => $result, 'conflicts' => $conflicts];
    }

    /** @param  \Illuminate\Support\Collection<int, Mark>  $fresh */
    private function assertStillOpen(MarkSheet $sheet, $fresh): void
    {
        $status = MarkSheet::withoutGlobalScopes()->whereKey($sheet->id)->value('status');
        if (in_array($status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true)) {
            return;
        }
        foreach ($fresh as $mark) {
            if ($mark->unlock_request_id === null) {
                throw new SheetLockedException;
            }
        }
    }

    private function same(?string $old, ?string $new): bool
    {
        return ($old === null && $new === null) || ($old !== null && $new !== null && abs((float) $old - (float) $new) < 0.0001);
    }

    /** @return array<string, mixed> */
    private function staleCell(Mark $m): array
    {
        $by = $m->updated_by ? User::withoutGlobalScopes()->find($m->updated_by) : null;

        return [
            'mark_id' => $m->id,
            'server_value' => $m->raw_value !== null ? (float) $m->raw_value : null,
            'server_status' => $m->entry_status,
            'server_version' => (int) $m->version,
            'updated_by' => $by ? ['id' => $by->id, 'name' => $by->name] : null,
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    private function auditRecord(MarkSheet $sheet, User $actor, Mark $before, ?string $value, string $status): AuditRecord
    {
        $reason = null;
        $requestNo = null;
        $approver = null;
        if ($before->unlock_request_id !== null) {
            $unlock = UnlockRequest::withoutGlobalScopes()->find($before->unlock_request_id);
            if ($unlock !== null) {
                $reason = $unlock->reason;
                $requestNo = $unlock->request_number;
                $approver = $unlock->decided_by;
            }
        }

        return new AuditRecord(
            eventType: $before->entry_status === Mark::EMPTY ? 'MARK_ENTERED' : 'MARK_CHANGED',
            entityType: 'mark',
            entityId: "enrollment:{$before->enrollment_id}/subject:{$sheet->subject_id}/sheet:{$sheet->id}",
            old: ['value' => $before->raw_value, 'status' => $before->entry_status],
            new: ['value' => $value, 'status' => $status],
            reason: $reason,
            requestNo: $requestNo,
            approverId: $approver,
            actorId: $actor->id,
            branchId: $sheet->branch_id,
        );
    }
}
