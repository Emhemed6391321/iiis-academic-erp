<?php

namespace App\Services\Academic;

use App\Contracts\Academic\YearCloseGuard;
use App\Exceptions\Academic\AcademicYearException;
use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The SINGLE writer of academic-year state (feature 003, research R6). `lifecycle` is the source of truth; the legacy
 * flags is_current / is_locked / status are a mirror written here and nowhere else, in the same transaction.
 * Every change is audited through AcademicAudit; an audit failure rolls the change back.
 */
final class AcademicYearLifecycleService
{
    private const MIN_REASON = 5;

    public function __construct(
        private readonly AcademicAudit $audit,
        private readonly YearCloseGuard $closeGuard,
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): AcademicYear
    {
        return DB::transaction(function () use ($attributes): AcademicYear {
            $gregorian = array_key_exists('label_gregorian', $attributes)
                ? $attributes['label_gregorian']
                : YearLifecycleMapper::labelFromCodeOrName($attributes['code'] ?? null, $attributes['name'] ?? null);
            $hijri = array_key_exists('label_hijri', $attributes)
                ? $attributes['label_hijri']
                : ($gregorian !== null ? YearLifecycleMapper::hijriProposal($gregorian) : null);
            $this->assertLabels($gregorian, $hijri, null);

            $year = new AcademicYear();
            $year->forceFill(array_merge([
                'code' => $attributes['code'],
                'name' => $attributes['name'],
                'start_date' => $attributes['start_date'],
                'end_date' => $attributes['end_date'],
                'notes' => $attributes['notes'] ?? null,
                'label_gregorian' => $gregorian,
                'label_hijri' => $hijri,
                'label_hijri_is_proposed' => $attributes['label_hijri_is_proposed'] ?? ($hijri !== null && ! array_key_exists('label_hijri', $attributes)),
                'is_historical' => (bool) ($attributes['is_historical'] ?? false),
                'lifecycle' => YearLifecycleMapper::DRAFT,
            ], YearLifecycleMapper::mirror(YearLifecycleMapper::DRAFT)))->save();

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_CREATED',
                entityType: 'academic_year',
                entityId: $year->id,
                new: $this->snapshot($year),
            ));

            // the ten assessment periods exist from day one, disabled and undated (feature 003 US2, FR-008)
            OperationalWindow::provisionPeriodsForYear($year->id, $this->actorId());

            // legacy-ownership-plan O-1 / decision M-5: a year created after the 004 backfill is owned by the new marks system
            if (Schema::hasTable('academic_year_grade_systems')) {
                DB::table('academic_year_grade_systems')->insertOrIgnore([
                    'academic_year_id' => $year->id, 'system' => 'MARKS', 'decided_at' => now(),
                    'note' => 'عام جديد بنظام رصد الدرجات الجديد', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $year->fresh();
        });
    }

    /**
     * DRAFT -> ACTIVE. The previously active year (and any legacy current flag) is closed in the same transaction.
     *
     * @return array{active: AcademicYear, closed: ?AcademicYear, already_active: bool}
     *
     * @throws AcademicYearException when the year is closed
     */
    public function activate(AcademicYear $year): array
    {
        return DB::transaction(function () use ($year): array {
            $target = $year->fresh();
            if ($target->lifecycle === YearLifecycleMapper::CLOSED) {
                throw new AcademicYearException('YEAR_CLOSED', "لا يمكن تفعيل العام «{$target->name}» لأنه مقفل نهائياً.");
            }
            if ($target->lifecycle === YearLifecycleMapper::ACTIVE) {
                return ['active' => $target, 'closed' => null, 'already_active' => true];
            }

            $closed = null;
            $others = AcademicYear::query()
                ->where('id', '!=', $target->id)
                ->where(fn ($q) => $q->where('lifecycle', YearLifecycleMapper::ACTIVE)->orWhere('is_current', true))
                ->get();
            foreach ($others as $previous) {
                // Same guard as a manual close: a year with unfinished work is never closed silently by activating the next one.
                if ($previous->lifecycle !== YearLifecycleMapper::CLOSED) {
                    $this->closeGuard->assertCanClose($previous);
                }
                $old = $this->snapshot($previous);
                $this->writeLifecycle($previous, YearLifecycleMapper::CLOSED, ['locked_by' => $this->actorId(), 'locked_at' => now()]);
                $this->audit->record(new AcademicAuditEvent(
                    eventType: 'ACADEMIC_YEAR_CLOSED',
                    entityType: 'academic_year',
                    entityId: $previous->id,
                    old: $old,
                    new: $this->snapshot($previous->fresh()),
                    reason: "إغلاق تلقائي عند تفعيل العام «{$target->name}»",
                ));
                $closed = $previous->fresh();
            }

            $old = $this->snapshot($target);
            $this->writeLifecycle($target, YearLifecycleMapper::ACTIVE, ['activated_by' => $this->actorId(), 'activated_at' => now()]);
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_ACTIVATED',
                entityType: 'academic_year',
                entityId: $target->id,
                old: $old,
                new: $this->snapshot($target->fresh()),
            ));

            return ['active' => $target->fresh(), 'closed' => $closed, 'already_active' => false];
        });
    }

    /** ACTIVE or DRAFT -> CLOSED. Requires a reason (FR-069) and passes the YearCloseGuard. */
    public function close(AcademicYear $year, string $reason): AcademicYear
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($year, $reason): AcademicYear {
            $target = $year->fresh();
            if ($target->lifecycle === YearLifecycleMapper::CLOSED) {
                return $target;
            }
            $this->closeGuard->assertCanClose($target);

            $old = $this->snapshot($target);
            $this->writeLifecycle($target, YearLifecycleMapper::CLOSED, ['locked_by' => $this->actorId(), 'locked_at' => now()]);
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_CLOSED',
                entityType: 'academic_year',
                entityId: $target->id,
                old: $old,
                new: $this->snapshot($target->fresh()),
                reason: $reason,
            ));

            return $target->fresh();
        });
    }

    /**
     * CLOSED -> ACTIVE (feature 005 US7 + decision M-15; the caller records the numbered decision). The year is unlocked and becomes
     * the current year again (mirror flags written here). Refused when another year is ACTIVE/current: the one-active-year rule of
     * 003 holds and the current year is never demoted silently. Nothing is deleted or edited.
     */
    public function reopen(AcademicYear $year, string $reason): AcademicYear
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($year, $reason): AcademicYear {
            $target = $year->fresh();
            if ($target->lifecycle !== YearLifecycleMapper::CLOSED) {
                throw new AcademicYearException('YEAR_NOT_CLOSED', "العام «{$target->name}» غير مغلق.");
            }

            $other = AcademicYear::query()->where('id', '!=', $target->id)
                ->where(fn ($q) => $q->where('lifecycle', YearLifecycleMapper::ACTIVE)->orWhere('is_current', true))->first();
            if ($other !== null) {
                throw new AcademicYearException('ANOTHER_YEAR_ACTIVE', "لا يُسمح إلا بعام دراسي نشط واحد؛ العام «{$other->name}» هو العام الحالي. أغلقه أولاً ثم أعد فتح العام «{$target->name}».");
            }

            $old = $this->snapshot($target);
            $this->writeLifecycle($target, YearLifecycleMapper::ACTIVE, ['locked_by' => null, 'locked_at' => null, 'activated_by' => $this->actorId(), 'activated_at' => now()]);
            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_REOPENED',
                entityType: 'academic_year',
                entityId: $target->id,
                old: $old,
                new: $this->snapshot($target->fresh()),
                reason: $reason,
            ));

            return $target->fresh();
        });
    }

    /**
     * Edits the Gregorian and/or Hijri label (C-15). Keys: label_gregorian, label_hijri, label_hijri_is_proposed.
     *
     * @param  array<string, mixed>  $labels
     */
    public function relabel(AcademicYear $year, array $labels, string $reason): AcademicYear
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($year, $labels, $reason): AcademicYear {
            $target = $year->fresh();
            $gregorian = array_key_exists('label_gregorian', $labels) ? $labels['label_gregorian'] : $target->label_gregorian;
            $hijri = array_key_exists('label_hijri', $labels) ? $labels['label_hijri'] : $target->label_hijri;
            $this->assertLabels($gregorian, $hijri, $target->id);

            $old = $this->snapshot($target);
            $proposed = array_key_exists('label_hijri_is_proposed', $labels)
                ? (bool) $labels['label_hijri_is_proposed']
                : $target->label_hijri_is_proposed;
            $target->forceFill([
                'label_gregorian' => $gregorian,
                'label_hijri' => $hijri,
                'label_hijri_is_proposed' => $proposed,
            ])->save();

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_LABEL_CHANGED',
                entityType: 'academic_year',
                entityId: $target->id,
                old: $old,
                new: $this->snapshot($target->fresh()),
                reason: $reason,
            ));

            return $target->fresh();
        });
    }

    /**
     * Code, name, dates and notes, as the legacy edit screen always did. Audited.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateDetails(AcademicYear $year, array $attributes, ?string $reason = null): AcademicYear
    {
        return DB::transaction(function () use ($year, $attributes, $reason): AcademicYear {
            $target = $year->fresh();
            $old = $this->snapshot($target);
            $target->forceFill(array_intersect_key($attributes, array_flip(['code', 'name', 'start_date', 'end_date', 'notes'])))->save();

            $this->audit->record(new AcademicAuditEvent(
                eventType: 'ACADEMIC_YEAR_UPDATED',
                entityType: 'academic_year',
                entityId: $target->id,
                old: $old,
                new: $this->snapshot($target->fresh()),
                reason: $reason,
            ));

            return $target->fresh();
        });
    }

    /** @param  array<string, mixed>  $extra */
    private function writeLifecycle(AcademicYear $year, string $lifecycle, array $extra = []): void
    {
        $year->forceFill(array_merge(['lifecycle' => $lifecycle], YearLifecycleMapper::mirror($lifecycle), $extra))->save();
    }

    private function assertLabels(?string $gregorian, ?string $hijri, ?int $exceptId): void
    {
        if ($gregorian !== null && $gregorian !== '') {
            if (! YearLifecycleMapper::isConsecutiveLabel($gregorian)) {
                throw new AcademicYearException('LABEL_NOT_CONSECUTIVE', 'التسمية الميلادية يجب أن تكون سنتين متتاليتين، مثل 2026-2027.');
            }
            $taken = AcademicYear::query()->where('label_gregorian', trim($gregorian))
                ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
            if ($taken) {
                throw new AcademicYearException('LABEL_DUPLICATE', 'التسمية الميلادية مستخدمة مسبقاً لعام آخر.');
            }
        }
        if ($hijri !== null && $hijri !== '' && ! YearLifecycleMapper::isConsecutiveLabel($hijri)) {
            throw new AcademicYearException('LABEL_NOT_CONSECUTIVE', 'التسمية الهجرية يجب أن تكون سنتين متتاليتين، مثل 1448-1449.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw new AcademicYearException('REASON_REQUIRED', 'يجب إدخال سبب التعديل (5 أحرف على الأقل) لتوثيقه في سجل التدقيق.');
        }

        return $reason;
    }

    /** @return array<string, mixed> */
    private function snapshot(AcademicYear $year): array
    {
        return [
            'code' => $year->code,
            'name' => $year->name,
            'lifecycle' => $year->lifecycle,
            'label_gregorian' => $year->label_gregorian,
            'label_hijri' => $year->label_hijri,
            'label_hijri_is_proposed' => (bool) $year->label_hijri_is_proposed,
            'is_current' => (bool) $year->is_current,
            'is_locked' => (bool) $year->is_locked,
            'status' => $year->status,
        ];
    }

    private function actorId(): ?int
    {
        return Auth::id();
    }
}
