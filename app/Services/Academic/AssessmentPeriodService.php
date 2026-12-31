<?php

namespace App\Services\Academic;

use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Support\InstituteClock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Writes of the ten assessment periods (feature 003 US2, FR-008..013): dates, activation, copy between years and
 * per-branch extensions. A period is an operational_windows row identified by (year, period_key). Every write is
 * audited in the same transaction; window_type is never touched.
 */
final class AssessmentPeriodService
{
    private const MIN_REASON = 5;

    /** The period that may be opened before the year has a published rule set (it precedes the rules). */
    private const RULES_EXEMPT_PERIOD_KEY = 'REGISTRATION';

    public function __construct(
        private readonly AcademicAudit $audit,
        private readonly RuleSetResolver $rules,
    ) {}

    /**
     * Sets dates, activation and/or level scope of one period. Closing before opening is refused; opening a period other
     * than REGISTRATION needs an effective (published or frozen) rule set for the year (US4-5).
     *
     * @param  array<string, mixed>  $attributes  start_at, end_at, is_active, level_scope, title
     */
    public function update(AcademicYear $year, string $periodKey, array $attributes): OperationalWindow
    {
        $this->assertYearOpen($year->id);

        return DB::transaction(function () use ($year, $periodKey, $attributes): OperationalWindow {
            $window = $this->windowOf($year->id, $periodKey);
            $old = $this->snapshot($window);

            $start = array_key_exists('start_at', $attributes) ? InstituteClock::parse((string) $attributes['start_at']) : $window->start_at;
            $end = array_key_exists('end_at', $attributes) ? InstituteClock::parse((string) $attributes['end_at']) : $window->end_at;
            $active = array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : (bool) $window->is_active;
            $scope = $attributes['level_scope'] ?? $window->level_scope;

            if (! in_array($scope, OperationalWindow::LEVEL_SCOPES, true)) {
                throw new AcademicYearException('LEVEL_SCOPE_INVALID', 'نطاق المستوى يجب أن يكون ALL أو L12 أو L3.');
            }
            if ($end->lt($start) || ($active && $end->lte($start))) {
                throw new AcademicYearException('DATES_INVALID', 'تاريخ الإغلاق يجب أن يكون بعد تاريخ الفتح.');
            }
            if ($active && ! $window->is_active && $periodKey !== self::RULES_EXEMPT_PERIOD_KEY && ! $this->rules->hasEffective($year->id)) {
                throw new AcademicYearException('NO_EFFECTIVE_RULES', 'لا يمكن تفعيل هذه الفترة قبل نشر إصدار قواعد منشور للعام الدراسي؛ انشر القواعد أولاً.');
            }

            $window->forceFill([
                'start_at' => $start, 'end_at' => $end, 'is_active' => $active, 'level_scope' => $scope,
                'title' => $attributes['title'] ?? $window->title,
            ])->save();

            $new = $this->snapshot($window->fresh());
            if ($new !== $old) {
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'PERIOD_DATES_CHANGED',
                    entityType: 'operational_window',
                    entityId: $window->id,
                    old: $old,
                    new: $new,
                    payload: ['period_key' => $periodKey, 'academic_year_id' => $year->id],
                ));
            }

            return $window->fresh();
        });
    }

    /**
     * A period that opens outside the year's own dates is saved, with a warning (spec 003 edge case).
     *
     * @return array<int, array{path: string, code: string, message: string}>
     */
    public function boundsWarnings(AcademicYear $year, OperationalWindow $window): array
    {
        if ($year->start_date === null || $year->end_date === null) {
            return [];
        }
        $day = $window->start_at->toDateString();

        return $day >= $year->start_date->toDateString() && $day <= $year->end_date->toDateString() ? [] : [
            ['path' => 'start_at', 'code' => 'START_OUTSIDE_YEAR', 'message' => 'تحذير: بداية الفترة خارج حدود العام الدراسي.'],
        ];
    }

    /**
     * Copies the configured dates of every period of $source into $target, moved by $shiftYears (FR-013). Periods whose
     * dates were never set, are skipped; activation is never copied, so nothing opens by copying.
     *
     * @return int number of periods changed
     */
    public function copyFromYear(AcademicYear $target, AcademicYear $source, int $shiftYears): int
    {
        if ($target->id === $source->id) {
            throw new AcademicYearException('COPY_SAME_YEAR', 'لا يمكن نسخ الفترات من العام نفسه.');
        }

        $this->assertYearOpen($target->id);

        return DB::transaction(function () use ($target, $source, $shiftYears): int {
            OperationalWindow::provisionPeriodsForYear($target->id, Auth::id());
            $changed = 0;

            foreach (OperationalWindow::PERIOD_KEYS as $key) {
                $from = OperationalWindow::forPeriod($source->id, $key);
                if ($from === null || $from->start_at->equalTo($from->end_at)) {
                    continue; // never configured: nothing meaningful to copy
                }
                $to = $this->windowOf($target->id, $key);
                $old = $this->snapshot($to);
                $to->forceFill([
                    'start_at' => $from->start_at->copy()->addYearsNoOverflow($shiftYears),
                    'end_at' => $from->end_at->copy()->addYearsNoOverflow($shiftYears),
                    'level_scope' => $from->level_scope,
                ])->save();

                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'PERIOD_DATES_CHANGED',
                    entityType: 'operational_window',
                    entityId: $to->id,
                    old: $old,
                    new: $this->snapshot($to->fresh()),
                    description: "نسخ تواريخ الفترة {$key} من العام {$source->name} بإزاحة {$shiftYears} سنة",
                    payload: ['period_key' => $key, 'source_year_id' => $source->id, 'shift_years' => $shiftYears],
                ));
                $changed++;
            }

            return $changed;
        });
    }

    /** Extends a closed (or closing) period for ONE branch. The reason is mandatory and audited (FR-010). */
    public function extend(OperationalWindow $window, int $branchId, string $until, string $reason): OperationalWindowException
    {
        $this->assertYearOpen((int) $window->academic_year_id);
        $reason = $this->reason($reason, 'سبب التمديد');
        $extendedUntil = InstituteClock::parse($until);
        if (! Branch::whereKey($branchId)->exists()) {
            throw new AcademicYearException('BRANCH_NOT_FOUND', 'الفرع غير موجود.');
        }
        if ($extendedUntil->lte($window->end_at)) {
            throw new AcademicYearException('EXTENSION_NOT_AFTER_END', 'تاريخ التمديد يجب أن يكون بعد موعد إغلاق الفترة الأصلي.');
        }

        return DB::transaction(function () use ($window, $branchId, $extendedUntil, $reason): OperationalWindowException {
            $extension = OperationalWindowException::create([
                'window_id' => $window->id,
                'branch_id' => $branchId,
                'granted_by' => Auth::id(),
                'extended_until' => $extendedUntil,
                'reason' => $reason,
            ]);

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'PERIOD_EXTENDED_FOR_BRANCH',
                entityType: 'operational_window_exception',
                entityId: $extension->id,
                new: $this->extensionSnapshot($extension, $window),
                reason: $reason,
                branchId: $branchId,
            ));

            return $extension->fresh();
        });
    }

    /** Withdraws an extension. The row is removed; its full content stays in the audit entry (FR-010). */
    public function revokeExtension(OperationalWindowException $extension, string $reason): void
    {
        $reason = $this->reason($reason, 'سبب سحب التمديد');

        DB::transaction(function () use ($extension, $reason): void {
            $window = $extension->window;
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'PERIOD_EXTENSION_REVOKED',
                entityType: 'operational_window_exception',
                entityId: $extension->id,
                old: $this->extensionSnapshot($extension, $window),
                reason: $reason,
                branchId: (int) $extension->branch_id,
            ));
            $extension->delete();
        });
    }

    /** The keyed window of a period, provisioning (and adopting legacy rows) first when the year has none yet. */
    private function assertYearOpen(int $yearId): void
    {
        if (ClosedYearGuard::isClosed($yearId)) {
            throw new AcademicYearException(ClosedYearGuard::CODE, ClosedYearGuard::MESSAGE);
        }
    }

    private function windowOf(int $yearId, string $periodKey): OperationalWindow
    {
        if (! in_array($periodKey, OperationalWindow::PERIOD_KEYS, true)) {
            throw new AcademicYearException('PERIOD_UNKNOWN', 'مفتاح الفترة غير معروف.');
        }
        $window = OperationalWindow::where('academic_year_id', $yearId)->where('period_key', $periodKey)->first();
        if ($window === null) {
            OperationalWindow::provisionPeriodsForYear($yearId, Auth::id());
            $window = OperationalWindow::where('academic_year_id', $yearId)->where('period_key', $periodKey)->firstOrFail();
        }

        return $window;
    }

    /** @return array<string, mixed> */
    private function snapshot(OperationalWindow $window): array
    {
        return [
            'start_at' => $window->start_at?->format('Y-m-d H:i:s'),
            'end_at' => $window->end_at?->format('Y-m-d H:i:s'),
            'is_active' => (bool) $window->is_active,
            'level_scope' => $window->level_scope,
            'title' => $window->title,
        ];
    }

    /** @return array<string, mixed> */
    private function extensionSnapshot(OperationalWindowException $extension, ?OperationalWindow $window): array
    {
        return [
            'window_id' => $extension->window_id,
            'period_key' => $window?->period_key,
            'branch_id' => (int) $extension->branch_id,
            'extended_until' => Carbon::parse($extension->extended_until)->format('Y-m-d H:i:s'),
            'granted_by' => $extension->granted_by,
        ];
    }

    private function reason(string $reason, string $label): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw new AcademicYearException('REASON_REQUIRED', "يجب إدخال {$label} (5 أحرف على الأقل) لتوثيقه في سجل التدقيق.");
        }

        return $reason;
    }
}
