<?php

namespace App\Services\Rollover;

use App\Contracts\Academic\YearCloseGuard;
use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicYear;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Support\Modules\FeatureSwitch;

/**
 * 005's binding of 003's YearCloseGuard (FR-037): while the results_rollover module is open, a year with enrollments cannot be
 * closed until every branch that holds them has a COMPLETED rollover run from that year. YearCloseService is the one caller that
 * may close with a documented central decision (basis CENTRAL_DECISION) - it opens a scoped permit for exactly that call.
 * Inert while the module is closed (the live system closes years exactly as before).
 */
final class YearCloseGuardImpl implements YearCloseGuard
{
    /** @var array<int, true> years with an active, validated permit */
    private static array $permits = [];

    public function assertCanClose(AcademicYear $year): void
    {
        if (! FeatureSwitch::isOpenForEveryone(RolloverGate::MODULE) || isset(self::$permits[(int) $year->id])) {
            return;
        }
        $unfinished = $this->unfinishedBranchIds((int) $year->id);
        if ($unfinished !== []) {
            throw new AcademicYearException('ROLLOVER_INCOMPLETE', 'لا يُغلق العام قبل اكتمال ترحيل كل الفروع، أو قرار مركزي موثق بالاستثناءات. فروع لم يكتمل ترحيلها: ' . count($unfinished) . '.');
        }
    }

    /** Runs $work with the year's close permitted (the caller has already validated the basis). */
    public static function permit(int $yearId, callable $work): mixed
    {
        self::$permits[$yearId] = true;
        try {
            return $work();
        } finally {
            unset(self::$permits[$yearId]);
        }
    }

    /** @return int[] branches that hold live enrollments in the year but have no COMPLETED rollover run from it */
    public function unfinishedBranchIds(int $yearId): array
    {
        $holding = StudentEnrollment::withoutGlobalScopes()->importVisible()->where('academic_year_id', $yearId)->whereNull('voided_at')->distinct()->pluck('branch_id')->map(fn ($i) => (int) $i)->all();
        $done = RolloverRun::withoutGlobalScopes()->where('from_year_id', $yearId)->where('status', RolloverRun::STATUS_COMPLETED)->pluck('branch_id')->map(fn ($i) => (int) $i)->all();
        $unfinished = array_values(array_diff($holding, $done));
        sort($unfinished);

        return $unfinished;
    }
}
