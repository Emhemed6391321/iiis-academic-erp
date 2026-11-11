<?php

namespace App\Rules;

use App\Models\Branch;
use App\Services\AdmissionRulesService;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * يطبّق شروط العمر المركزية على تاريخ الميلاد وفق صفة القيد والجنس وفرع القيد.
 */
class AdmissionAgeRule implements ValidationRule
{
    /**
     * @param bool $exempt true when an approved, unused HQ age-exception request covers this student
     */
    public function __construct(
        private readonly ?string $studyType,
        private readonly ?string $gender,
        private readonly ?int $branchId,
        private readonly bool $exempt = false,
        private readonly bool $routeOutOfRange = false,
        private readonly ?int $academicYearId = null,
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->exempt) {
            return;
        }

        try {
            $birthDate = Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            $fail('تاريخ الميلاد المدخل غير صالح.');

            return;
        }

        $service = app(AdmissionRulesService::class);
        $city = $this->branchId ? Branch::whereKey($this->branchId)->value('city') : null;

        $result = $service->evaluate((string) $this->studyType, $this->gender, $city, $birthDate, $service->referenceDate(), $this->academicYearId);

        // 002: out-of-range ages are routed to the exceptional path; only a missing rule is still a validation error.
        if ($this->routeOutOfRange && in_array($result['reason'], ['BELOW_MIN', 'ABOVE_MAX'], true)) {
            return;
        }

        if (!$result['allowed']) {
            $fail($result['message']);
        }
    }
}
