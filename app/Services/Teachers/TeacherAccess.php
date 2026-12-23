<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Teachers\Teacher;
use App\Models\User;
use Illuminate\Support\Collection;

/** Which branch and which year a request works on, and who may change a teacher's file. */
class TeacherAccess
{
    /** A branch user always works on their own branch; a central user may pick one, null meaning all branches. */
    public static function branchFilter(User $user, mixed $requested): ?int
    {
        if (! $user->hasGlobalAccessScope()) {
            return (int) ($user->branch_id ?? -1);
        }

        return filled($requested) ? (int) $requested : null;
    }

    /** Same, for the screens that need exactly one branch (timetable, attendance, periods). */
    public static function requireBranch(User $user, mixed $requested): int
    {
        $branchId = self::branchFilter($user, $requested);
        if ($branchId === null || ! Branch::query()->whereKey($branchId)->exists()) {
            throw TeachersException::refuse('اختر الفرع.', 'branch_required');
        }

        return $branchId;
    }

    /** The year asked for, or the current year. */
    public static function year(mixed $requested = null): AcademicYear
    {
        $year = filled($requested) ? AcademicYear::query()->find((int) $requested) : (AcademicYear::query()->where('is_current', true)->first() ?? AcademicYear::query()->orderByDesc('id')->first());

        return $year ?? throw TeachersException::refuse('العام الدراسي غير موجود.', 'year_required');
    }

    /** Timetables, attendance and assignments of a closed year are read only. */
    public static function writableYear(mixed $requested = null): AcademicYear
    {
        $year = self::year($requested);
        if ($year->is_locked) {
            throw TeachersException::refuse('العام الدراسي مغلق ولا يقبل التعديل.', 'year_closed');
        }

        return $year;
    }

    /** An additional branch reads the file; only the primary branch and the general administration change it. */
    public static function canEdit(User $user, Teacher $teacher): bool
    {
        return $user->hasPermission('teachers.manage') && $teacher->isActive()
            && ($user->hasGlobalAccessScope() || (int) $teacher->branch_id === (int) $user->branch_id);
    }

    public static function assertCanEdit(User $user, Teacher $teacher): void
    {
        if (! $teacher->isActive()) {
            throw TeachersException::refuse('خدمة المعلم منتهية؛ أعده إلى العمل قبل تعديل ملفه.', 'service_ended');
        }
        if (! self::canEdit($user, $teacher)) {
            throw TeachersException::forbidden('ملف المعلم يعدّله فرعه الأساسي أو الإدارة العامة.');
        }
    }

    /** The branches a user may choose from (a branch user: their own only). */
    public static function branches(User $user): Collection
    {
        return Branch::query()->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->whereKey($user->branch_id ?? -1))
            ->orderBy('name')->get(['id', 'name', 'code']);
    }
}
