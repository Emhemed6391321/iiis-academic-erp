<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\AcademicYear;
use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of teacher_postings, and the one place that ends a teacher's lessons in a branch. Every method works across branches
 * on purpose (the caller has already checked the right to do it) and must run inside the caller's transaction, next to its audit entry.
 */
class TeacherPostingService
{
    public function openPrimary(Teacher $teacher, int $branchId, string $jobTitle, string $contractType, string $startDate, ?int $userId, ?int $movementId = null): TeacherPosting
    {
        return $this->open($teacher, $branchId, true, $jobTitle, $contractType, $startDate, $userId, $movementId);
    }

    /** An additional branch, with the job title and contract type of the primary posting. */
    public function openAdditional(Teacher $teacher, int $branchId, ?int $userId, ?int $movementId = null): TeacherPosting
    {
        $primary = $this->primary($teacher);

        return $this->open($teacher, $branchId, false, $primary->job_title, $primary->contract_type, now()->toDateString(), $userId, $movementId);
    }

    /** Moves the primary posting to another branch from today. An additional posting already open there ends and stays in the history. */
    public function movePrimary(Teacher $teacher, int $toBranchId, User $user, int $movementId): void
    {
        $primary = $this->primary($teacher);
        $fromBranchId = (int) $primary->branch_id;
        $this->close($primary);
        $this->endLessons($teacher, $fromBranchId, 'نقل المعلم إلى فرع آخر', $user);

        // the lessons of the target branch go on under the new primary posting
        if ($existing = $this->openIn($teacher, $toBranchId)) {
            $this->close($existing);
        }
        $this->openPrimary($teacher, $toBranchId, $primary->job_title, $primary->contract_type, now()->toDateString(), (int) $user->id, $movementId);
        $teacher->update(['branch_id' => $toBranchId]);
    }

    public function endAdditional(Teacher $teacher, int $branchId, User $user): void
    {
        $posting = $this->openIn($teacher, $branchId);
        if (! $posting || $posting->is_primary) {
            throw TeachersException::conflict('لا يوجد تكليف إضافي مفتوح للمعلم في هذا الفرع.');
        }
        $this->close($posting);
        $this->endLessons($teacher, $branchId, 'إنهاء التكليف الإضافي', $user);
    }

    /**
     * End of service: every open posting and every lesson, in all branches. $endedOn (Y-m-d) is the last day of service: nothing runs
     * past it, rows already closed with a later date included. Work already recorded after it refuses the whole end of service.
     */
    public function endAll(Teacher $teacher, string $reason, User $user, ?string $endedOn = null): void
    {
        $endedOn ??= now()->toDateString();
        $this->assertNoWorkAfter($teacher, $endedOn);

        $postings = TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)
            ->where(fn ($q) => $q->where('active_slot', 1)->orWhereDate('end_date', '>', $endedOn))->get();
        foreach ($postings as $posting) {
            $this->close($posting, max($posting->start_date->toDateString(), $endedOn));
        }
        // by the lessons themselves, not by the open postings: a branch left earlier may still hold rows that run past the date
        $branches = collect([TimetableEntry::class, TeachingAssignment::class, ReserveDuty::class])
            ->flatMap(fn (string $model) => $model::withoutGlobalScopes()->where('teacher_id', $teacher->id)->pluck('branch_id'))->unique();
        foreach ($branches as $branchId) {
            $this->endLessons($teacher, (int) $branchId, $reason, $user, $endedOn);
        }
    }

    /** How many open weekly lessons an end of posting would stop; shown before the user confirms. */
    public function openLessons(Teacher $teacher, ?int $branchId = null): int
    {
        return TimetableEntry::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)
            ->whereIn('academic_year_id', self::unlockedYears())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count();
    }

    /** Rows of a locked year are history: they are neither counted as open work nor rewritten. */
    public static function unlockedYears(): Builder
    {
        return AcademicYear::query()->where('is_locked', false)->select('id');
    }

    /** The last day a lesson counts when it is stopped today: yesterday, or today when today was already recorded for the teacher in that branch. */
    public function lastLessonDay(int $teacherId, int $branchId): string
    {
        $today = now()->toDateString();
        $recorded = TeacherAttendance::withoutGlobalScopes()->where('teacher_id', $teacherId)->where('branch_id', $branchId)->whereDate('record_date', $today)->exists()
            || TeacherSubstitution::withoutGlobalScopes()->where('branch_id', $branchId)->whereDate('record_date', $today)->where('active_slot', 1)
                ->where(fn ($q) => $q->where('absent_teacher_id', $teacherId)->orWhere('substitute_teacher_id', $teacherId))->exists();

        return $recorded ? $today : now()->subDay()->toDateString();
    }

    /** $endedOn caps the dates at the end of service, and also shortens rows closed earlier that run past it. */
    public function endLessons(Teacher $teacher, int $branchId, string $reason, User $user, ?string $endedOn = null): void
    {
        $lastDay = $this->lastLessonDay((int) $teacher->id, $branchId);
        if ($endedOn !== null) {
            $lastDay = min($lastDay, $endedOn);
        }
        $rows = fn (string $model, string $end) => $model::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('branch_id', $branchId)
            ->whereIn('academic_year_id', self::unlockedYears())
            ->where(fn ($q) => $q->where('active_slot', 1)->when($endedOn, fn ($w) => $w->orWhereDate($end, '>', $endedOn)))->get();
        // an assignment or a reserve duty never ends before it started; a lesson with valid_to before valid_from never counts
        $endOf = fn ($row) => $endedOn === null ? $lastDay : max($row->started_on->toDateString(), $lastDay);

        $rows(TimetableEntry::class, 'valid_to')->each->update(['active_slot' => null, 'valid_to' => $lastDay, 'ended_by' => $user->id]);
        $rows(TeachingAssignment::class, 'ended_on')->each(fn ($row) => $row->update(['active_slot' => null, 'ended_on' => $endOf($row), 'end_reason' => $reason]));
        $rows(ReserveDuty::class, 'ended_on')->each(fn ($row) => $row->update(['active_slot' => null, 'ended_on' => $endOf($row)]));
    }

    public function openIn(Teacher $teacher, int $branchId): ?TeacherPosting
    {
        return $this->openPostings($teacher)->firstWhere('branch_id', $branchId);
    }

    public function primary(Teacher $teacher): TeacherPosting
    {
        return $this->openPostings($teacher)->firstWhere('is_primary', true)
            ?? throw TeachersException::conflict('لا يوجد فرع أساسي مفتوح للمعلم.');
    }

    /** @return Collection<int, TeacherPosting> */
    private function openPostings(Teacher $teacher): Collection
    {
        return TeacherPosting::withoutGlobalScopes()->where('teacher_id', $teacher->id)->where('active_slot', 1)->get();
    }

    private function open(Teacher $teacher, int $branchId, bool $primary, string $jobTitle, string $contractType, string $startDate, ?int $userId, ?int $movementId): TeacherPosting
    {
        if (DB::table('branches')->where('id', $branchId)->doesntExist()) {
            throw TeachersException::refuse('الفرع غير موجود.', 'branch_required');
        }
        if ($this->openIn($teacher, $branchId)) {
            throw TeachersException::conflict('المعلم يعمل في هذا الفرع بالفعل.');
        }

        return TeacherPosting::create([
            'teacher_id' => $teacher->id, 'branch_id' => $branchId, 'is_primary' => $primary, 'primary_slot' => $primary ? 1 : null,
            'job_title' => $jobTitle, 'contract_type' => $contractType, 'start_date' => $startDate, 'active_slot' => 1,
            'movement_id' => $movementId, 'created_by' => $userId,
        ]);
    }

    private function close(TeacherPosting $posting, ?string $endDate = null): void
    {
        $posting->update(['active_slot' => null, 'primary_slot' => null, 'end_date' => $endDate ?? now()->toDateString()]);
    }

    private function assertNoWorkAfter(Teacher $teacher, string $endedOn): void
    {
        $attended = TeacherAttendance::withoutGlobalScopes()->where('teacher_id', $teacher->id)->whereIn('status', ['PRESENT', 'LATE'])
            ->whereDate('record_date', '>', $endedOn)->exists();
        $covered = TeacherSubstitution::withoutGlobalScopes()->where('substitute_teacher_id', $teacher->id)->where('status', 'DONE')
            ->whereDate('record_date', '>', $endedOn)->exists();
        if ($attended || $covered) {
            throw TeachersException::refuse('للمعلم حضور أو حصص احتياط منفذة بعد تاريخ انتهاء الخدمة. صحّح التاريخ أو السجلات أولاً.', 'work_after_end');
        }
    }
}
