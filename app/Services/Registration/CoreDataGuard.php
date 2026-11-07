<?php

namespace App\Services\Registration;

use App\Exceptions\CoreDataLockedException;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;

/**
 * US7 / FR-039..042: the core fields (registration.core_fields) of an APPROVED student change only through HQ.
 *
 *  approved  = status not in NEW_DRAFT / REJECTED_REVISION / PENDING_HQ, or approved_at is set.
 *  branch    -> a change of a core field is refused (CORE_DATA_LOCKED); it uses a core-change request instead.
 *  central   -> allowed with a reason (REASON_REQUIRED otherwise); the caller issues the numbered decision.
 *  Non-core fields (phone, address, ...) are never affected. Before approval nothing changes (today's behaviour).
 */
class CoreDataGuard
{
    /** Statuses that are not an official enrolment yet. */
    public const PRE_APPROVAL_STATUSES = ['NEW_DRAFT', 'REJECTED_REVISION', 'PENDING_HQ'];

    /** Minimum reason length for a direct central change (matches config/audit.php min_reason_length). */
    public const MIN_REASON = 5;

    public function __construct(private RegistrationRequirementsRepository $requirements)
    {
    }

    public function isApproved(Student $student): bool
    {
        if (! in_array((string) $student->academic_status, self::PRE_APPROVAL_STATUSES, true)) {
            return true;
        }

        return $student->approved_at !== null;
    }

    /** @return string[] the configured core keys */
    public function coreFields(): array
    {
        return $this->requirements->coreFields();
    }

    /**
     * The core keys whose incoming value differs from the stored one.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function changedCore(Student $student, array $incoming): array
    {
        $changes = [];
        foreach ($this->coreFields() as $key) {
            if (! array_key_exists($key, $incoming)) {
                continue;
            }
            if (self::normalise($key, $incoming[$key]) === self::normalise($key, $student->getAttribute($key))) {
                continue;
            }
            $changes[$key] = ['old' => self::display($key, $student->getAttribute($key)), 'new' => self::display($key, $incoming[$key])];
        }

        return $changes;
    }

    /**
     * Refuses a core change that the actor may not make directly. Returns the changes (empty = nothing core changed).
     *
     * @return array<string, array{old: mixed, new: mixed}>
     *
     * @throws CoreDataLockedException
     */
    public function assertEditable(Student $student, array $incoming, User $actor, ?string $reason = null): array
    {
        // Before approval nothing is governed (today's behaviour): an empty result means no HQ decision is needed.
        if (! $this->isApproved($student)) {
            return [];
        }

        $changes = $this->changedCore($student, $incoming);
        if ($changes === []) {
            return [];
        }

        $fields = array_keys($changes);

        if (! $actor->hasGlobalAccessScope()) {
            throw new CoreDataLockedException('CORE_DATA_LOCKED', $fields,
                'البيانات الأساسية لطالب معتمد لا تُعدَّل من الفرع مباشرة. أرسل طلب تعديل بيانات إلى الإدارة العامة.');
        }

        if (mb_strlen(trim((string) $reason)) < self::MIN_REASON) {
            throw new CoreDataLockedException('REASON_REQUIRED', $fields,
                'تعديل البيانات الأساسية لطالب معتمد يتطلب سبباً مكتوباً (5 أحرف على الأقل) يُسجَّل مع القرار.');
        }

        return $changes;
    }

    /** Comparison form: equal values normalise to the same string. */
    public static function normalise(string $key, mixed $value): string
    {
        if ($key === 'birth_date') {
            if (blank($value)) {
                return '';
            }

            return $value instanceof \DateTimeInterface
                ? Carbon::instance($value)->format('Y-m-d')
                : (string) Carbon::parse((string) $value)->format('Y-m-d');
        }
        if (is_bool($value) || $key === 'has_disability') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }
        if (in_array($key, ['department_id', 'current_study_year_id'], true)) {
            return blank($value) ? '' : (string) (int) $value;
        }

        return trim((string) ($value ?? ''));
    }

    /** Value as stored in the change payload and the audit trail (dates as Y-m-d, booleans as booleans). */
    public static function display(string $key, mixed $value): mixed
    {
        if ($key === 'birth_date') {
            return blank($value) ? null : self::normalise($key, $value);
        }
        if ($key === 'has_disability') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return $value === null ? null : (is_numeric($value) && in_array($key, ['department_id', 'current_study_year_id'], true) ? (int) $value : (string) $value);
    }
}
