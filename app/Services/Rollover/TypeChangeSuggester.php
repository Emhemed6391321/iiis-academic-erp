<?php

namespace App\Services\Rollover;

use App\Models\Results\EnrollmentChangeRequest as Change;
use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Enrollment\EnrollmentChangeLabels;
use App\Services\Results\ResultHistoryReader;
use App\Services\Safety\SerialNumberAllocator;
use Carbon\Carbon;

/**
 * FR-026 / US6.1: the planner's SuggestTypeChange hook. A REGULAR student whose last two enrollment years were each a fail or a dropout
 * (two fails, two dropouts, or a fail and a dropout) gets a SUGGESTED NEXT_YEAR_TYPE_CHANGE to INTISAB, with NO age check. The proposal is
 * only a row in enrollment_change_requests: nothing is blocked, changed or created until the branch submits it and the central
 * administration approves it (no silent blocking). Idempotent: a student with an open type-change row gets no second proposal.
 */
class TypeChangeSuggester
{
    public const FAIL = 'FAIL';

    public const DROPOUT = 'DROPOUT';

    private const FAIL_OUTCOMES = [EnrollmentResult::OUTCOME_REPEAT, EnrollmentResult::OUTCOME_FAILED];

    public function __construct(
        private readonly ResultHistoryReader $history,
        private readonly SerialNumberAllocator $allocator,
        private readonly AuditLedger $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $decisions  the planner's per-enrollment decisions
     * @return int the number of new proposals
     */
    public function suggest(int $toYearId, array $decisions): int
    {
        $created = 0;
        foreach ($decisions as $d) {
            if (($d['enrollment_type'] ?? null) !== 'REGULAR') {
                continue;
            }
            $enrollment = StudentEnrollment::withoutGlobalScopes()->find($d['source_enrollment_id']);
            if ($enrollment === null || $enrollment->previous_enrollment_id === null) {
                continue;
            }
            $current = $this->kind($enrollment);
            $previous = $this->kind(StudentEnrollment::withoutGlobalScopes()->find($enrollment->previous_enrollment_id));
            if ($current === null || $previous === null) {
                continue;
            }
            if (Change::withoutGlobalScopes()->where('student_id', $enrollment->student_id)->where('type', Change::TYPE_TYPE_CHANGE)->whereIn('status', Change::OPEN_STATUSES)->exists()) {
                continue;
            }
            $this->create($enrollment, $toYearId, $this->pattern($current, $previous));
            $created++;
        }

        return $created;
    }

    /** FAIL, DROPOUT or null (neither) for one enrollment year. */
    private function kind(?StudentEnrollment $e): ?string
    {
        if ($e === null || $e->isVoided()) {
            return null;
        }
        if ($e->annual_status === 'DISCONTINUED') {
            return self::DROPOUT;
        }
        $result = $this->history->ownResult($e);

        return $result !== null && in_array($result->outcome, self::FAIL_OUTCOMES, true) ? self::FAIL : null;
    }

    private function pattern(string $a, string $b): string
    {
        return match (true) {
            $a === self::FAIL && $b === self::FAIL => 'FAIL_FAIL',
            $a === self::DROPOUT && $b === self::DROPOUT => 'DROPOUT_DROPOUT',
            default => 'FAIL_DROPOUT',
        };
    }

    private function create(StudentEnrollment $e, int $toYearId, string $pattern): void
    {
        $label = EnrollmentChangeLabels::suggestion($pattern);
        $change = $this->allocator->issue('enrollment_change_requests', 'request_number', 'EC-' . Carbon::now()->format('Y') . '-', 6,
            fn (string $number) => Change::withoutGlobalScopes()->create([
                'request_number' => $number, 'branch_id' => $e->branch_id, 'student_id' => $e->student_id, 'enrollment_id' => $e->id,
                'type' => Change::TYPE_TYPE_CHANGE, 'origin' => Change::ORIGIN_AUTO_SUGGESTED, 'status' => Change::STATUS_SUGGESTED,
                'payload' => ['target_type' => 'INTISAB', 'target_year_id' => $toYearId, 'suggestion' => $pattern, 'reason' => 'اقتراح تلقائي: ' . $label, 'from_type' => 'REGULAR'],
                'open_key' => $e->student_id . ':' . Change::TYPE_TYPE_CHANGE,
            ]));
        $this->audit->record(new AuditRecord(
            eventType: 'ENROLLMENT_CHANGE_REQUESTED', entityType: 'enrollment_change_request', entityId: $change->id,
            new: ['type' => $change->type, 'status' => $change->status, 'origin' => $change->origin, 'suggestion' => $pattern],
            reason: 'اقتراح تلقائي بتحويل الطالب إلى الانتساب: ' . $label, requestNo: $change->request_number, branchId: (int) $change->branch_id,
            description: "اقتراح تحويل إلى الانتساب ({$label}) رقم {$change->request_number}", payload: ['student_id' => $change->student_id],
        ), allowSystemActor: true);
    }
}
