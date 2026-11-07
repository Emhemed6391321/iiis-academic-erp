<?php

namespace App\Services\AdminRequests;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\BranchNotice;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Numbered decisions. Two jobs:
 *  1. createDecision()/afterDecision(): the numbering + ledger + notice steps shared with AdministrativeRequestService::decide().
 *  2. issue(): inserts an ALREADY DECIDED workflow-managed request + its decision for processes that keep their own stages
 *     (transfer, status change, study-type change). Everything runs in the caller's transaction (nested = savepoint),
 *     and a source is decided only once (unique source_type + source_id + request_type).
 */
class DecisionIssuer
{
    public function __construct(
        private readonly SerialNumberAllocator $allocator,
        private readonly AuditLedger $ledger,
        private readonly RequestTypeRegistry $registry,
    ) {}

    /**
     * @param  array{type:string,id:int,student?:?Student,summary?:string,branch_id?:?int,payload?:array}  $source
     */
    public function issue(string $type, array $source, string $outcome, User $actor, ?string $notes = null): AdministrativeDecision
    {
        return DB::transaction(function () use ($type, $source, $outcome, $actor, $notes) {
            $existing = AdministrativeRequest::withoutGlobalScopes()
                ->where('source_type', $source['type'])->where('source_id', $source['id'])->where('request_type', $type)->first();
            if ($existing) {
                $decision = AdministrativeDecision::withoutGlobalScopes()->where('request_id', $existing->id)->first();
                if ($decision) {
                    return $decision;
                }
            }

            /** @var Student|null $student */
            $student = $source['student'] ?? null;
            $summary = $source['summary'] ?? '';

            return $this->issueDirect($type, [
                'branch_id' => $source['branch_id'] ?? $student?->branch_id,
                'student' => $student,
                'source_type' => $source['type'],
                'source_id' => $source['id'],
                'workflow_managed' => true,
                'justification' => $summary !== '' ? $summary : 'قرار صادر عن مسار ' . $this->registry->label($type),
                'payload' => ($source['payload'] ?? []) + ['source' => ['type' => $source['type'], 'id' => $source['id']], 'summary' => $summary],
            ], $outcome, $actor, $notes);
        });
    }

    /**
     * Inserts a request that is born decided (no pending phase) together with its numbered decision.
     *
     * @param  array{branch_id?:?int,student?:?Student,source_type?:?string,source_id?:?int,workflow_managed?:bool,justification?:string,payload?:array,reasons?:?array,supersedes_decision_id?:?int}  $attrs
     */
    public function issueDirect(string $type, array $attrs, string $outcome, User $actor, ?string $notes = null): AdministrativeDecision
    {
        return DB::transaction(function () use ($type, $attrs, $outcome, $actor, $notes) {
            $now = Carbon::now();
            /** @var Student|null $student */
            $student = $attrs['student'] ?? null;

            $request = $this->allocator->issue('administrative_requests', 'request_no', 'REQ-' . $now->format('Y') . '-', 6,
                function (string $requestNo) use ($type, $attrs, $outcome, $actor, $notes, $now, $student) {
                    return AdministrativeRequest::withoutGlobalScopes()->create([
                        'request_no' => $requestNo,
                        'request_type' => $type,
                        'status' => $outcome === 'APPROVED' ? AdministrativeRequest::STATUS_APPROVED : AdministrativeRequest::STATUS_REJECTED,
                        'branch_id' => $attrs['branch_id'] ?? $student?->branch_id,
                        'requested_by' => $actor->id,
                        'subject_name' => $student ? (string) $student->full_name : (string) ($attrs['subject_name'] ?? $this->registry->label($type)),
                        'national_id' => $student?->national_id,
                        'passport_number' => $student?->passport_number,
                        'administrative_number' => $student?->administrative_number,
                        'student_id' => $student?->id,
                        'justification' => $attrs['justification'] ?? ('قرار مباشر: ' . $this->registry->label($type)),
                        'reasons' => $attrs['reasons'] ?? null,
                        'payload' => $attrs['payload'] ?? null,
                        'source_type' => $attrs['source_type'] ?? null,
                        'source_id' => $attrs['source_id'] ?? null,
                        'workflow_managed' => (bool) ($attrs['workflow_managed'] ?? false),
                        'decided_by' => $actor->id,
                        'decided_at' => $now,
                        'decision_notes' => $notes,
                    ]);
                });

            $decision = $this->createDecision($request, $outcome, $actor, $notes, $now);
            $this->afterDecision($request, $decision, $actor);

            return $decision;
        });
    }

    /** A request that reached a decision without a number (created by a path predating request numbers) gets one now. */
    public function ensureRequestNo(AdministrativeRequest $request): AdministrativeRequest
    {
        if (! empty($request->request_no)) {
            return $request;
        }

        $this->allocator->issue('administrative_requests', 'request_no', 'REQ-' . Carbon::now()->format('Y') . '-', 6,
            fn (string $no) => AdministrativeRequest::withoutGlobalScopes()->whereKey($request->id)->update(['request_no' => $no]));

        return $request->fresh();
    }

    /** Inserts the decision row with its AD-YYYY-NNNNNN number (unique index + retry, no row locks). */
    public function createDecision(AdministrativeRequest $request, string $outcome, User $actor, ?string $notes, Carbon $now): AdministrativeDecision
    {
        $supersedes = $request->request_type === AdministrativeRequest::TYPE_DECISION_CORRECTION
            ? ($request->payload['supersedes_decision_id'] ?? null)
            : null;

        return $this->allocator->issue('administrative_decisions', 'decision_number', 'AD-' . $now->format('Y') . '-', 6,
            fn (string $number) => AdministrativeDecision::create([
                'decision_number' => $number,
                'request_id' => $request->id,
                'outcome' => $outcome,
                'issued_by' => $actor->id,
                'issued_at' => $now,
                'notes' => $notes,
                'decision_type' => $request->request_type,
                'student_id' => $request->student_id,
                'branch_id' => $request->branch_id,
                'supersedes_decision_id' => $supersedes,
                'reasons' => $request->reasons,
                // R-5: the receiving branch of a transfer, carried on the request payload by the transfer workflow.
                'counterparty_branch_id' => $request->payload['counterparty_branch_id'] ?? null,
            ]));
    }

    /** Ledger entry (fail-loud) and branch notice, in the same transaction as the decision. */
    public function afterDecision(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor): void
    {
        $this->ledger->record(new AuditRecord(
            eventType: 'ADMIN_DECISION_ISSUED',
            entityType: 'administrative_decision',
            entityId: $decision->id,
            old: ['status' => AdministrativeRequest::STATUS_PENDING],
            new: ['outcome' => $decision->outcome, 'decision_number' => $decision->decision_number],
            reason: $decision->notes,
            requestNo: $request->request_no,
            approverId: $actor->id,
            actorId: $actor->id,
            branchId: $request->branch_id,
            description: "قرار {$decision->decision_number} ({$decision->outcome}) على الطلب {$request->request_no}",
            payload: ['request_id' => $request->id, 'request_type' => $request->request_type, 'student_id' => $request->student_id],
        ));

        $number = $request->student_id && $decision->outcome === 'APPROVED'
            ? Student::withoutGlobalScopes()->whereKey($request->student_id)->value('academic_number')
            : null;

        $notice = $this->registry->notice($request->request_type, $decision->outcome, [
            'academic_number_sentence' => $number ? " وصدر رقم القيد {$number}." : '',
            'request_no' => $request->request_no,
            'decision_no' => $decision->decision_number,
            'notes' => (string) $decision->notes,
        ]);
        if ($notice && $request->branch_id) {
            BranchNotice::notify((int) $request->branch_id, $notice[0], $notice[1]);
            AdministrativeRequest::withoutGlobalScopes()->whereKey($request->id)->update(['notified_at' => Carbon::now()]);
        }
    }
}
