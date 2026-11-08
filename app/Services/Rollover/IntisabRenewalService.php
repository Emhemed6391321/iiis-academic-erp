<?php

namespace App\Services\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\Branch;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Results\TargetYearPolicy;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Intisab annual renewal (client N-2 / M-20, FR-029). The rollover writes the Intisab follow-up as PROVISIONAL; the branch confirms it
 * (PROVISIONAL -> ENROLLED) within a number of days after the rollover that the head of studies & exams sets per year in the year
 * policy (enrollment_changes.intisab_renewal_days; no default in code). After the window an unconfirmed row becomes DISCONTINUED
 * (a dropout of that year). Every status move goes through EnrollmentLedger::changeStatus (audited inside the transaction); nothing is
 * ever deleted; the legacy student columns are not touched (M-19). A year whose policy has no window never expires anything.
 */
class IntisabRenewalService
{
    public const CONFIRM_REASON = 'تأكيد تجديد قيد المنتسب للعام الجديد';
    public const EXPIRE_REASON = 'انقطاع: لم يُؤكَّد تجديد قيد المنتسب خلال المهلة المحددة في سياسة العام';

    public function __construct(
        private readonly EnrollmentLedger $ledger,
        private readonly TargetYearPolicy $policies,
    ) {}

    /** Window length in days for the enrollment's year, or null when the year policy sets none. */
    public function windowDays(StudentEnrollment $e): ?int
    {
        return $this->policies->forYear((int) $e->academic_year_id)?->intisabRenewalDays();
    }

    /** Last moment the branch may still confirm; null when no window is configured. */
    public function deadline(StudentEnrollment $e, ?int $days = null): ?Carbon
    {
        $days ??= $this->windowDays($e);

        return $days === null ? null : Carbon::parse($e->created_at)->addDays($days)->endOfDay();
    }

    /**
     * Pending renewals visible to the caller (the BranchScope narrows a branch user to their own branch; HQ sees all).
     *
     * @return array{rows: array<int, array<string, mixed>>, unconfigured_years: array<int, string>}
     */
    public function pending(?Carbon $at = null): array
    {
        $now = $at ?? now();
        $rows = [];
        $unconfigured = [];
        $days = [];
        $enrollments = $this->pendingQuery()->with(['student:id,first_name,father_name,grandfather_name,family_name', 'academicYear:id,name'])->orderBy('created_at')->orderBy('id')->get();
        $branches = Branch::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('branch_id')->unique())->pluck('name', 'id');
        $levels = StudyYear::query()->whereIn('id', $enrollments->pluck('study_year_id')->unique())->pluck('name', 'id');

        foreach ($enrollments as $e) {
            $yearId = (int) $e->academic_year_id;
            $days[$yearId] = array_key_exists($yearId, $days) ? $days[$yearId] : $this->windowDays($e);
            $deadline = $this->deadline($e, $days[$yearId]);
            if ($deadline === null) {
                $unconfigured[$yearId] = (string) ($e->academicYear?->name ?? $yearId);
            }
            $rows[] = [
                'enrollment_id' => (int) $e->id,
                'student' => (string) ($e->student?->full_name ?? ''),
                'branch' => (string) ($branches[$e->branch_id] ?? ''),
                'level' => (string) ($levels[$e->study_year_id] ?? ''),
                'year' => (string) ($e->academicYear?->name ?? ''),
                'created_at' => Carbon::parse($e->created_at)->format('Y-m-d'),
                'window_days' => $days[$yearId],
                'deadline' => $deadline?->format('Y-m-d'),
                'days_remaining' => $deadline === null ? null : (int) $now->copy()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false),
                'expired' => $deadline !== null && $now->gt($deadline),
            ];
        }

        return ['rows' => $rows, 'unconfigured_years' => array_values($unconfigured)];
    }

    /** Confirms one renewal: PROVISIONAL -> ENROLLED, inside the window, audited by the ledger. */
    public function confirm(User $actor, StudentEnrollment $enrollment, ?Carbon $at = null): StudentEnrollment
    {
        $now = $at ?? now();

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $enrollment, $now): StudentEnrollment {
            $row = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
            if ($row->isVoided() || $row->enrollment_type !== 'INTISAB' || $row->annual_status !== 'PROVISIONAL') {
                throw ResultsException::stateConflict('لا يُؤكَّد إلا قيد منتسب مؤقت بانتظار التجديد.');
            }
            $deadline = $this->deadline($row);
            if ($deadline !== null && $now->gt($deadline)) {
                throw ResultsException::stateConflict('انتهت مهلة تأكيد تجديد القيد؛ يُعالَج الطالب كمنقطع.');
            }

            return $this->ledger->changeStatus($row, 'ENROLLED', self::CONFIRM_REASON, $actor->id);
        }));
    }

    /**
     * Moves every still-PROVISIONAL Intisab follow-up whose year window has passed to DISCONTINUED. Idempotent (a moved row is no
     * longer PROVISIONAL), never deletes, and with $dryRun writes nothing. Years without a configured window are skipped.
     *
     * @return array{candidates: int[], closed: int, skipped_unconfigured: int}
     */
    public function closeExpired(bool $dryRun = false, ?Carbon $at = null): array
    {
        $now = $at ?? now();
        $days = [];
        $candidates = [];
        $skipped = 0;
        foreach ($this->pendingQuery(scoped: false)->orderBy('id')->get() as $e) {
            $yearId = (int) $e->academic_year_id;
            $days[$yearId] = array_key_exists($yearId, $days) ? $days[$yearId] : $this->windowDays($e);
            $deadline = $this->deadline($e, $days[$yearId]);
            if ($deadline === null) {
                $skipped++;

                continue;
            }
            if ($now->gt($deadline)) {
                $candidates[] = (int) $e->id;
            }
        }

        $closed = 0;
        if (! $dryRun) {
            foreach ($candidates as $id) {
                $closed += BusyRetry::run(fn () => DB::transaction(function () use ($id): int {
                    $row = StudentEnrollment::withoutGlobalScopes()->find($id);
                    if ($row === null || $row->isVoided() || $row->annual_status !== 'PROVISIONAL') {
                        return 0; // confirmed (or already closed) since the scan
                    }
                    $this->ledger->changeStatus($row, 'DISCONTINUED', self::EXPIRE_REASON, null);

                    return 1;
                }));
            }
        }

        return ['candidates' => $candidates, 'closed' => $closed, 'skipped_unconfigured' => $skipped];
    }

    /** PROVISIONAL Intisab rows that are not voided. */
    private function pendingQuery(bool $scoped = true)
    {
        $q = $scoped ? StudentEnrollment::query() : StudentEnrollment::withoutGlobalScopes();

        return $q->where('annual_status', 'PROVISIONAL')->where('enrollment_type', 'INTISAB')->whereNull('voided_at');
    }
}
