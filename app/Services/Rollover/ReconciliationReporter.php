<?php

namespace App\Services\Rollover;

use App\Models\Results\EnrollmentResult;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/**
 * FR-034 / SC-006 / SC-011: the reconciliation of one rollover run. It only reads.
 *
 *   source_total = promoted + repeated + graduated + exceptional + resumed + deferred + blocked + errors + skipped (+ pending while running)
 *
 * and cross-checks the identity against the live ledger and the stored results:
 *   - the number of source enrollments still on the branch's books equals the items (nothing was added or lost since the plan);
 *   - every target (promoted + repeated + exceptional + resumed) exists exactly once in the new year, linked to its source;
 *   - no student holds two live enrollments in the new year;
 *   - every item still points at an unchanged source (immutable fingerprint);
 *   - the item outcome agrees with the stored centrally approved result.
 * Every disagreement is listed in `discrepancies` (never silently dropped) and stops the run from being COMPLETED.
 */
class ReconciliationReporter
{
    /** item outcome => the key of the identity */
    private const KEY = [
        RolloverItem::OUTCOME_PROMOTE => 'promoted', RolloverItem::OUTCOME_REPEAT => 'repeated', RolloverItem::OUTCOME_GRADUATE => 'graduated',
        RolloverItem::OUTCOME_EXCEPTIONAL => 'exceptional', RolloverItem::OUTCOME_RESUME => 'resumed', RolloverItem::OUTCOME_DEFER => 'deferred',
        RolloverItem::OUTCOME_BLOCKED => 'blocked', RolloverItem::OUTCOME_NONE => 'skipped',
    ];

    public const LABELS = [
        'promoted' => 'منقولون إلى المستوى التالي', 'repeated' => 'معيدون', 'graduated' => 'متخرجون', 'exceptional' => 'سنة استثنائية',
        'resumed' => 'مستأنفون', 'deferred' => 'مؤجلون (قيد موقوف)', 'blocked' => 'محجوبون', 'errors' => 'أخطاء', 'skipped' => 'خارج الترحيل',
    ];

    /** @return array<string, mixed> */
    public function build(RolloverRun $run): array
    {
        $items = RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->get(['id', 'source_enrollment_id', 'outcome', 'status', 'block_reason', 'target_enrollment_id', 'source_fingerprint']);

        $counts = array_fill_keys(array_values(self::KEY), 0) + ['errors' => 0];
        $pending = 0;
        $blocked = [];
        foreach ($items as $item) {
            if ($item->status === RolloverItem::STATUS_ERROR) {
                $counts['errors']++;
            } elseif ($item->status === RolloverItem::STATUS_PENDING) {
                $pending++;
            } elseif ($item->status !== RolloverItem::STATUS_REVERTED) {
                $counts[self::KEY[$item->outcome]]++;
            }
            if ($item->outcome === RolloverItem::OUTCOME_BLOCKED && $item->status !== RolloverItem::STATUS_REVERTED) {
                $blocked[$item->block_reason] = ($blocked[$item->block_reason] ?? 0) + 1;
            }
        }
        $sum = array_sum($counts) + $pending;
        $total = $items->count();
        $discrepancies = [];

        if ($sum !== $total) {
            $discrepancies[] = $this->discrepancy('IDENTITY', 'مجموع الفئات لا يساوي عدد قيود المصدر.', abs($total - $sum));
        }

        // the books of the branch now versus the plan
        $live = StudentEnrollment::withoutGlobalScopes()->importVisible()->where('branch_id', $run->branch_id)->where('academic_year_id', $run->from_year_id)->whereNull('voided_at')->count();
        if ($live !== $total) {
            $discrepancies[] = $this->discrepancy('SOURCE_COUNT', "عدد قيود الفرع في عام المصدر ({$live}) لا يطابق عدد قيود الترحيل ({$total}).", abs($live - $total));
        }

        // targets
        $expected = $counts['promoted'] + $counts['repeated'] + $counts['exceptional'] + $counts['resumed'];
        $sourceIds = $items->pluck('source_enrollment_id')->all();
        $actual = 0;
        foreach (array_chunk($sourceIds, 500) as $ids) {
            $actual += StudentEnrollment::withoutGlobalScopes()->importVisible()->where('academic_year_id', $run->to_year_id)->whereNull('voided_at')->whereIn('previous_enrollment_id', $ids)->count();
        }
        if ($actual !== $expected) {
            $discrepancies[] = $this->discrepancy('TARGETS', "عدد القيود الجديدة ({$actual}) لا يطابق المتوقع ({$expected}).", abs($actual - $expected));
        }
        $dup = DB::table('student_enrollments')->where('academic_year_id', $run->to_year_id)->where('branch_id', $run->branch_id)->whereNull('voided_at')->whereNull('import_voided_at')
            ->groupBy('student_id')->havingRaw('count(*) > 1')->pluck('student_id');
        if ($dup->isNotEmpty()) {
            $discrepancies[] = $this->discrepancy('DUPLICATE_ENROLLMENT', 'طلبة لهم أكثر من قيد في العام الجديد.', $dup->count(), $dup->take(20)->all());
        }

        // sources unchanged + outcome agrees with the stored result
        $changed = [];
        $mismatch = [];
        foreach (collect($sourceIds)->chunk(300) as $ids) {
            $sources = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
            $results = EnrollmentResult::withoutGlobalScopes()->importVisible()->whereIn('enrollment_id', $ids)->get()->groupBy('enrollment_id');
            foreach ($items->whereIn('source_enrollment_id', $ids->all()) as $item) {
                $src = $sources[$item->source_enrollment_id] ?? null;
                if ($src === null || RolloverPlanner::fingerprint($src) !== $item->source_fingerprint) {
                    $changed[] = (int) $item->source_enrollment_id;
                }
                if (in_array($item->outcome, [RolloverItem::OUTCOME_PROMOTE, RolloverItem::OUTCOME_GRADUATE, RolloverItem::OUTCOME_REPEAT], true)
                    && ! $this->agrees($item->outcome, $results[$item->source_enrollment_id] ?? collect())) {
                    $mismatch[] = (int) $item->source_enrollment_id;
                }
            }
        }
        if ($changed !== []) {
            $discrepancies[] = $this->discrepancy('SOURCE_CHANGED', 'قيود مصدر تغيّر فيها ما لا يجوز تغييره.', count($changed), array_slice($changed, 0, 20));
        }
        if ($mismatch !== []) {
            $discrepancies[] = $this->discrepancy('RESULT_MISMATCH', 'نتيجة الترحيل لا توافق النتيجة المعتمدة المحفوظة.', count($mismatch), array_slice($mismatch, 0, 20));
        }

        $errors = $counts['errors'];

        return [
            'generated_at' => now()->toIso8601String(),
            'source_total' => $total, 'counts' => $counts, 'pending' => $pending, 'sum' => $sum,
            'balanced' => $sum === $total && $pending === 0,
            'errors' => $errors, 'blocked_by_reason' => $blocked,
            'targets_expected' => $expected, 'targets_actual' => $actual,
            'discrepancies' => $discrepancies,
        ];
    }

    /** @param \Illuminate\Support\Collection<int, EnrollmentResult> $results */
    private function agrees(string $outcome, $results): bool
    {
        $byRound = $results->keyBy('round');
        foreach ([EnrollmentResult::ROUND_FINAL, EnrollmentResult::ROUND_SUPPLEMENTARY, EnrollmentResult::ROUND_SPECIAL, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_FIRST] as $round) {
            if ($byRound->has($round)) {
                $stored = $byRound[$round]->outcome;

                return match ($outcome) {
                    RolloverItem::OUTCOME_PROMOTE => $stored === EnrollmentResult::OUTCOME_PROMOTED,
                    RolloverItem::OUTCOME_GRADUATE => $stored === EnrollmentResult::OUTCOME_GRADUATED,
                    default => in_array($stored, [EnrollmentResult::OUTCOME_REPEAT, EnrollmentResult::OUTCOME_FAILED], true),
                };
            }
        }

        return false;
    }

    /** @param int[] $sample */
    private function discrepancy(string $code, string $message, int $count, array $sample = []): array
    {
        return ['code' => $code, 'message' => $message, 'count' => $count, 'sample' => $sample];
    }
}
