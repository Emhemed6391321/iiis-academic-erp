<?php

namespace App\Services\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Results\TargetYearPolicy;
use App\Support\Database\BusyRetry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Intisab annual renewal (client N-2 / M-20, FR-029). The rollover writes the Intisab follow-up as PROVISIONAL; the branch confirms it
 * (PROVISIONAL -> ENROLLED) within a number of days after the rollover that the head of studies & exams sets per year in the year
 * policy (enrollment_changes.intisab_renewal_days; no default in code), counted (M-23) from the START of the target year's REGISTRATION
 * assessment period, one date for every branch. HQ (enrollment_changes.decide) may confirm for any branch (M-24). After the window an unconfirmed row becomes DISCONTINUED
 * (a dropout of that year). Every status move goes through EnrollmentLedger::changeStatus (audited inside the transaction); nothing is
 * ever deleted; the legacy student columns are not touched (M-19). A year whose policy has no days, or whose REGISTRATION period has no start date, never expires anything.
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

    /**
     * Start of the TARGET year's REGISTRATION assessment period (003 operational_windows, period_key REGISTRATION), or null when the
     * period does not exist or was never set (the empty, disabled range provisioning writes). One base window per year: branch
     * extensions (operational_window_exceptions) are per-branch grants of extra registration time and do not move this date (M-23).
     */
    public function registrationStart(int $yearId): ?Carbon
    {
        $w = OperationalWindow::forPeriod($yearId, 'REGISTRATION');
        if ($w === null || $w->start_at === null || (! $w->is_active && $w->start_at->equalTo($w->end_at))) {
            return null;
        }

        return Carbon::instance($w->start_at);
    }

    /**
     * M-23: last moment the branch may still confirm = end of the day (start of the target year's REGISTRATION period + the policy's
     * days), the same date for every branch. Null (nothing auto-expires) when either part is missing.
     */
    public function deadline(StudentEnrollment $e, ?int $days = null, ?Carbon $registrationStart = null): ?Carbon
    {
        $days ??= $this->windowDays($e);
        $start = $registrationStart ?? $this->registrationStart((int) $e->academic_year_id);

        return ($days === null || $start === null) ? null : $start->copy()->addDays($days)->endOfDay();
    }

    /** True when the actor may confirm renewals of any branch: an HQ (global scope) user holding enrollment_changes.decide, or super_admin (M-24). */
    public function canConfirmAnyBranch(User $actor): bool
    {
        return $actor->isSuperAdmin() || ($actor->hasGlobalAccessScope() && $actor->hasPermission('enrollment_changes.decide'));
    }

    /**
     * Pending renewals visible to the caller (the BranchScope narrows a branch user to their own branch; HQ sees all).
     *
     * @return array{rows: array<int, array<string, mixed>>, unconfigured_years: array<int, string>, warnings: array<int, array{year: string, missing: array<int, string>, message: string}>}
     */
    public function pending(?Carbon $at = null): array
    {
        $now = $at ?? \App\Support\InstituteClock::now();
        $rows = [];
        $unconfigured = [];
        $warnings = [];
        $days = [];
        $starts = [];
        $enrollments = $this->pendingQuery()->with(['student:id,first_name,father_name,grandfather_name,family_name', 'academicYear:id,name'])->orderBy('created_at')->orderBy('id')->get();
        $branches = Branch::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('branch_id')->unique())->pluck('name', 'id');
        $levels = StudyYear::query()->whereIn('id', $enrollments->pluck('study_year_id')->unique())->pluck('name', 'id');

        foreach ($enrollments as $e) {
            $yearId = (int) $e->academic_year_id;
            $days[$yearId] = array_key_exists($yearId, $days) ? $days[$yearId] : $this->windowDays($e);
            $starts[$yearId] = array_key_exists($yearId, $starts) ? $starts[$yearId] : $this->registrationStart($yearId);
            $deadline = $this->deadline($e, $days[$yearId], $starts[$yearId]);
            if ($deadline === null) {
                $name = (string) ($e->academicYear?->name ?? $yearId);
                $unconfigured[$yearId] = $name;
                $missing = array_values(array_filter([
                    $starts[$yearId] === null ? 'تاريخ بداية فترة التسجيل للعام الجديد' : null,
                    $days[$yearId] === null ? 'عدد أيام مهلة تجديد قيد المنتسبين في سياسة العام' : null,
                ]));
                $warnings[$yearId] = [
                    'year' => $name, 'missing' => $missing,
                    'message' => 'لا مهلة محسوبة لتجديد قيد المنتسبين في ' . $name . '؛ الناقص: ' . implode(' و', $missing) . '. لن ينقطع أي قيد تلقائياً حتى يُضبط.',
                ];
            }
            $rows[] = [
                'enrollment_id' => (int) $e->id,
                'student' => (string) ($e->student?->full_name ?? ''),
                'branch' => (string) ($branches[$e->branch_id] ?? ''),
                'level' => (string) ($levels[$e->study_year_id] ?? ''),
                'year' => (string) ($e->academicYear?->name ?? ''),
                'created_at' => Carbon::parse($e->created_at)->format('Y-m-d'),
                'registration_start' => $starts[$yearId]?->format('Y-m-d'),
                'window_days' => $days[$yearId],
                'deadline' => $deadline?->format('Y-m-d'),
                'days_remaining' => $deadline === null ? null : (int) $now->copy()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false),
                'expired' => $deadline !== null && $now->gt($deadline),
            ];
        }

        return ['rows' => $rows, 'unconfigured_years' => array_values($unconfigured), 'warnings' => array_values($warnings)];
    }

    /** Confirms one renewal: PROVISIONAL -> ENROLLED, inside the window, audited by the ledger. */
    public function confirm(User $actor, StudentEnrollment $enrollment, ?Carbon $at = null): StudentEnrollment
    {
        $now = $at ?? \App\Support\InstituteClock::now();

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $enrollment, $now): StudentEnrollment {
            $row = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollment->id);
            // M-24: a branch user owns their branch only (a foreign row does not exist for them); HQ with the decide permission, any branch.
            if (! $this->canConfirmAnyBranch($actor) && (int) $row->branch_id !== (int) $actor->branch_id) {
                throw (new ModelNotFoundException)->setModel(StudentEnrollment::class, [$enrollment->id]);
            }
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
        $now = $at ?? \App\Support\InstituteClock::now();
        $days = [];
        $starts = [];
        $candidates = [];
        $skipped = 0;
        foreach ($this->pendingQuery(scoped: false)->orderBy('id')->get() as $e) {
            $yearId = (int) $e->academic_year_id;
            $days[$yearId] = array_key_exists($yearId, $days) ? $days[$yearId] : $this->windowDays($e);
            $starts[$yearId] = array_key_exists($yearId, $starts) ? $starts[$yearId] : $this->registrationStart($yearId);
            $deadline = $this->deadline($e, $days[$yearId], $starts[$yearId]);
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
        $q = $scoped ? StudentEnrollment::query() : StudentEnrollment::withoutGlobalScopes()->importVisible();

        return $q->where('annual_status', 'PROVISIONAL')->where('enrollment_type', 'INTISAB')->whereNull('voided_at');
    }
}
