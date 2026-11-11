<?php

namespace App\Services\Attendance;

use App\Models\AttendanceWarningNotice;
use App\Models\Student;
use App\Models\SystemAuditTrail;
use App\Models\User;
use Carbon\Carbon;

/**
 * Protects the absence count behind a warning. The lock covers the attendance STATUS only; departure and
 * device updates never ask this class.
 *  - Days before the latest notice date: no status change and no new record.
 *  - The notice day itself: the first record of the student for that day may still be created (attendance may
 *    not have been taken yet); changing an existing record is locked.
 *  - Days after the notice date: free. A write with an unchanged status is free.
 *  - A user holding attendance.edit_after_warning (of the same branch) may still edit; that is audited.
 * Every status write path asks this class; the rule lives only here.
 */
class WarningLockGuard
{
    public const CODE = 'LOCKED_AFTER_WARNING';
    public const PERMISSION = 'attendance.edit_after_warning';
    public const MESSAGE = 'لا يُعدَّل غياب هذا اليوم بعد صدور الإنذار. التعديل لمدير الفرع.';

    public const FREE = 'free';
    public const OVERRIDE = 'override';
    public const LOCKED = 'locked';

    /** @var array<int, string|null> latest notice date per student, for the life of one request */
    private array $latest = [];

    /** Latest notice date (Y-m-d) of the student, or null when there is no notice. */
    public function lockedThrough(int $studentId): ?string
    {
        if (! array_key_exists($studentId, $this->latest)) {
            $date = AttendanceWarningNotice::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->max('notice_date');
            $this->latest[$studentId] = $date ? Carbon::parse($date)->format('Y-m-d') : null;
        }

        return $this->latest[$studentId];
    }

    /**
     * free: the write may go ahead as usual; override: it may go ahead and must be audited by recordOverride();
     * locked: refuse. $old and $new are the stored and wanted status; $old = null means no record exists yet.
     * Equal statuses change nothing.
     */
    public function decide(?User $user, Student $student, string $date, ?string $old, ?string $new): string
    {
        $through = $this->lockedThrough((int) $student->id);
        if ($through === null || Carbon::parse($date)->format('Y-m-d') > $through) {
            return self::FREE;
        }
        if ($old !== null && $new !== null && strtoupper($old) === strtoupper($new)) {
            return self::FREE;
        }
        if ($old === null && Carbon::parse($date)->format('Y-m-d') === $through) {
            return self::FREE;
        }
        if ($user && $user->hasPermission(self::PERMISSION)
            && ($user->hasGlobalAccessScope() || empty($user->branch_id) || (int) $user->branch_id === (int) $student->branch_id)) {
            return self::OVERRIDE;
        }

        return self::LOCKED;
    }

    /** One entry of the `locked` list returned by batch endpoints. */
    public function lockedEntry(Student $student, string $date): array
    {
        return [
            'student_id'   => $student->id,
            'student_name' => $student->full_name,
            'date'         => Carbon::parse($date)->format('Y-m-d'),
        ];
    }

    public function recordOverride(?User $user, Student $student, string $date, ?string $old, ?string $new): void
    {
        $day = Carbon::parse($date)->format('Y-m-d');
        SystemAuditTrail::log(
            eventType: 'ATTENDANCE_EDITED_AFTER_WARNING',
            description: 'عدّل ' . ($user?->name ?? 'مستخدم') . " حضور الطالب {$student->full_name} ليوم {$day} بعد صدور الإنذار.",
            payload: [
                'student_id' => $student->id,
                'date'       => $day,
                'old_status' => $old,
                'new_status' => $new,
                'user_id'    => $user?->id,
            ],
            userId: $user?->id,
            branchId: $student->branch_id,
            modelType: Student::class,
            modelId: $student->id,
            oldValues: ['status' => $old],
            newValues: ['status' => $new],
            severity: 'WARNING'
        );
    }
}
