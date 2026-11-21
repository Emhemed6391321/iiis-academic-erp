<?php

namespace App\Services\Registration;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\AdminRequests\RequestTypeRegistry;
use App\Services\AdmissionRulesService;
use Carbon\Carbon;

/**
 * Decides whether a registration needs central approval (FR-015) and why. All applicable reasons are returned in
 * precedence order. NO_RULE (no admission rule configured) is NOT a reason: it stays a validation error.
 */
class RegistrationRoutingService
{
    public const ORDER = ['NON_LIBYAN_REGISTRATION', 'GRADE_LEVEL_ENROLLMENT', 'AGE_EXCEPTION', 'LATE_REGISTRATION'];

    public function __construct(private readonly AdmissionRulesService $rules, private readonly RequestTypeRegistry $registry)
    {
    }

    /**
     * @param  string[]  $waived  reasons already covered by a legacy approved request
     * @return string[] request types in precedence order
     */
    public function reasons(array $input, ?User $user, int $branchId, array $waived = []): array
    {
        return array_map(fn ($r) => $r['type'], $this->describe($input, $user, $branchId, $waived));
    }

    /** @return array<int,array{type:string,label:string,detail:string}> */
    public function describe(array $input, ?User $user, int $branchId, array $waived = []): array
    {
        $found = [];

        if (($input['nationality_category'] ?? null) === 'OTHER') {
            $found['NON_LIBYAN_REGISTRATION'] = 'الطالب غير ليبي ويتطلب تسجيله اعتماد الإدارة العامة.';
        }

        $level = null;
        if (! empty($input['current_study_year_id'])) {
            $level = StudyYear::whereKey($input['current_study_year_id'])->value('level_order');
            if ($level !== null && (int) $level >= 2) {
                $found['GRADE_LEVEL_ENROLLMENT'] = "التسجيل في الصف رقم {$level} يتطلب اعتماد الإدارة العامة.";
            }
        }

        $age = $this->ageResult($input, $branchId);
        if ($age && in_array($age['reason'], ['BELOW_MIN', 'ABOVE_MAX'], true)) {
            $found['AGE_EXCEPTION'] = $age['message'];
        }

        if ($this->windowClosed($user, $branchId)) {
            $found['LATE_REGISTRATION'] = 'انتهت فترة التسجيل أو لم تُفتح لهذا الفرع.';
        }

        $out = [];
        foreach (self::ORDER as $type) {
            if (isset($found[$type]) && ! in_array($type, $waived, true)) {
                $out[] = ['type' => $type, 'label' => $this->registry->label($type), 'detail' => $found[$type]];
            }
        }

        return $out;
    }

    private function ageResult(array $input, int $branchId): ?array
    {
        if (empty($input['birth_date']) || empty($input['study_type'])) {
            return null;
        }
        try {
            $birth = Carbon::parse($input['birth_date'])->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        $city = Branch::whereKey($branchId)->value('city');

        return $this->rules->evaluate((string) $input['study_type'], $input['gender'] ?? null, $city, $birth, $this->rules->referenceDate());
    }

    /** True when the REGISTRATION window is closed, disabled or missing for the branch (super_admin is never routed). */
    public function windowClosed(?User $user, int $branchId): bool
    {
        return $this->windowStatus($user, $branchId) !== null;
    }

    /**
     * Same states as the former CheckOperationalWindow middleware: NOT_CONFIGURED | DISABLED | NOT_STARTED | CLOSED, or null
     * when the window is open for the branch. super_admin is exempt here (the override is audited by the caller).
     */
    public function windowStatus(?User $user, int $branchId): ?string
    {
        if ($user && $user->isSuperAdmin()) {
            return null;
        }

        return $this->rawWindowStatus($branchId);
    }

    /** Window state for the branch regardless of the user (used to audit a super_admin override). */
    public function rawWindowStatus(int $branchId): ?string
    {
        $year = AcademicYear::where('is_current', true)->first();
        $window = $year ? OperationalWindow::where('academic_year_id', $year->id)->where('window_type', 'REGISTRATION')->first() : null;

        if (! $window) {
            return 'NOT_CONFIGURED';
        }
        if (! $window->is_active) {
            return 'DISABLED';
        }
        if ($window->isOpenForBranch($branchId)) {
            return null;
        }

        return \App\Support\InstituteClock::now()->lt($window->start_at) ? 'NOT_STARTED' : 'CLOSED';
    }
}
